<?php

namespace Tests\Feature\Api;

use App\Ai\GeneratedQuestion;
use App\Ai\QuestionGenerator;
use App\Enums\AiRequestStatus;
use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Enums\QuestionStatus;
use App\Models\Kari;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use App\Queries\KariInputHash;
use App\Support\AnswerLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsApiExample;
use Tests\TestCase;

/**
 * B4 #23：AI で作る（7-1）・送る（7-4）・取り下げる（7-6）
 */
class QuestionFlowApiTest extends TestCase
{
    use AssertsApiExample;
    use RefreshDatabase;

    // ---- 7-1 AI で作る ----

    #[Test]
    public function ai_をつないでいない間は_503_と_not_configured_で_下書きは作らない(): void
    {
        [$me, $kari] = $this->kariOf();

        $response = $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate");

        $response->assertStatus(503)->assertJsonPath('ai_status', 'not_configured');
        $this->assertMatchesApiExample('questions/generate-failed', $response);
        $this->assertSame(0, $kari->questions()->count());
        $this->assertSame(AiRequestStatus::NotConfigured, $kari->aiRequests()->sole()->status);
    }

    #[Test]
    public function ai_で作れたら下書きを作り_ai_の案と送る文が同じ(): void
    {
        [$me, $kari] = $this->kariOf();
        $this->fakeAi(new GeneratedQuestion(
            AiRequestStatus::Candidate,
            body: '何分刻みにしますか？',
            options: ['15 分', '30 分'],
            warnings: ['既存の予約の扱いは入れていません。'],
            provider: 'fake',
        ));

        $response = $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate");

        $response->assertCreated()
            ->assertJsonPath('data.ai_body', '何分刻みにしますか？')
            ->assertJsonPath('data.body', '何分刻みにしますか？')
            ->assertJsonPath('data.options.1.label', 'B')
            ->assertJsonPath('data.ai_warnings', ['既存の予約の扱いは入れていません。'])
            ->assertJsonPath('data.ai_stale', false);
        $this->assertMatchesApiExample('questions/show-draft', $response);

        $question = $kari->questions()->sole();
        $aiRequest = $kari->aiRequests()->sole();
        $this->assertSame($aiRequest->id, $question->ai_request_id);
        $this->assertSame($question->id, $aiRequest->question_id);
        $this->assertSame(KariInputHash::of($kari), $aiRequest->input_hash);
    }

    #[Test]
    public function 下書きがあれば置き換え_メモは残す(): void
    {
        [$me, $kari] = $this->kariOf();
        $draft = Question::factory()->create([
            'kari_id' => $kari->id, 'created_by' => $me->id, 'status' => QuestionStatus::Draft,
            'body' => '手で書いた文', 'dev_note' => '残すメモ',
        ]);
        $draft->options()->create(['label' => 'A', 'body' => '前の案', 'sort_order' => 0]);
        $this->fakeAi(new GeneratedQuestion(AiRequestStatus::Candidate, body: '新しい案', options: ['X']));

        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate")
            ->assertOk()
            ->assertJsonPath('data.id', $draft->id)
            ->assertJsonPath('data.body', '新しい案')
            ->assertJsonPath('data.dev_note', '残すメモ')
            ->assertJsonPath('data.options', [['id' => $draft->options()->sole()->id, 'label' => 'A', 'body' => 'X']]);
    }

    #[Test]
    public function 失敗したときは下書きも_ai_request_id_も変えない(): void
    {
        [$me, $kari] = $this->kariOf();
        $draft = Question::factory()->create([
            'kari_id' => $kari->id, 'created_by' => $me->id, 'status' => QuestionStatus::Draft, 'body' => '手で書いた文',
        ]);
        $this->fakeAi(new GeneratedQuestion(AiRequestStatus::Timeout));

        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate")
            ->assertStatus(503)->assertJsonPath('ai_status', 'timeout');

        $draft->refresh();
        $this->assertSame(['手で書いた文', null], [$draft->body, $draft->ai_request_id]);
        // 記録は残す（どの質問のために呼んだか）
        $this->assertSame($draft->id, $kari->aiRequests()->sole()->question_id);
    }

    #[Test]
    public function 選択肢が_27_個以上の案は使わず_invalid_output(): void
    {
        [$me, $kari] = $this->kariOf();
        $this->fakeAi(new GeneratedQuestion(AiRequestStatus::Candidate, body: '質問', options: array_fill(0, 27, '案')));

        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate")
            ->assertStatus(503)->assertJsonPath('ai_status', 'invalid_output');
        $this->assertSame(0, $kari->questions()->count());
    }

    #[Test]
    public function 未質問でない仮置きでは_ai_を呼ばずに_409(): void
    {
        [$me, $kari] = $this->kariOf(['status' => KariStatus::Asked]);

        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate")->assertConflict();
        $this->assertSame(0, $kari->aiRequests()->count());
    }

    // ---- 7-4 送る ----

    #[Test]
    public function 送ると質問は_sent_仮置きは_asked_になり_リンクを返す(): void
    {
        [$me, $question] = $this->draftOf();
        $this->travelTo('2026-12-12 10:00:00');

        $response = $this->actingAs($me)->postJson("/api/questions/{$question->id}/send");

        $response->assertOk();
        $this->assertMatchesApiExample('questions/send', $response);
        $url = $response->json('data.answer_url');
        $this->assertStringStartsWith(rtrim((string) config('app.url'), '/').'/answer/', $url);

        $question->refresh();
        $token = substr($url, strrpos($url, '/') + 1);
        // DB にはリンクの元の文字を持たず、ハッシュだけを持つ
        $this->assertSame(AnswerLink::hash($token), $question->answer_token_hash);
        $this->assertSame(QuestionStatus::Sent, $question->status);
        $this->assertSame($me->id, $question->sent_by);
        $this->assertSame('2026-12-26T10:00:00+09:00', $response->json('data.answer_url_expires_at'));

        $kari = $question->kari->refresh();
        $this->assertSame(KariStatus::Asked, $kari->status);
        $history = $kari->statusHistories()->latest('id')->first();
        $this->assertSame([KariStatus::Unasked, KariStatus::Asked, KariStatusCause::QuestionSent, $me->id],
            [$history->from_status, $history->to_status, $history->cause, $history->changed_by]);

        // 詳細には送った人と期限が入り、リンクは出ない
        $detail = $this->actingAs($me)->getJson("/api/questions/{$question->id}")->assertOk();
        $this->assertMatchesApiExample('questions/show-sent', $detail);
        $this->assertStringNotContainsString($token, (string) $detail->getContent());
    }

    #[Test]
    public function 文が空なら送れない_422(): void
    {
        [$me, $question] = $this->draftOf(['body' => null]);

        $this->actingAs($me)->postJson("/api/questions/{$question->id}/send")
            ->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->assertSame(QuestionStatus::Draft, $question->refresh()->status);
    }

    #[Test]
    public function 二度送ると_409_で_履歴は_1_行だけ(): void
    {
        [$me, $question] = $this->draftOf();
        $url = "/api/questions/{$question->id}/send";

        $this->actingAs($me)->postJson($url)->assertOk();
        $hash = $question->refresh()->answer_token_hash;
        $this->actingAs($me)->postJson($url)->assertConflict();

        $this->assertSame($hash, $question->refresh()->answer_token_hash);
        $this->assertSame(1, $question->kari->statusHistories()->where('cause', KariStatusCause::QuestionSent)->count());
    }

    #[Test]
    public function 送るのもメンバーでなければ_403(): void
    {
        [, $question] = $this->draftOf();

        $this->actingAs(User::factory()->create())->postJson("/api/questions/{$question->id}/send")->assertForbidden();
        $this->assertSame(QuestionStatus::Draft, $question->refresh()->status);
    }

    // ---- 7-6 取り下げる ----

    #[Test]
    public function 取り下げると質問は_closed_仮置きは_unasked_に戻る(): void
    {
        [$me, $question] = $this->draftOf();
        $this->actingAs($me)->postJson("/api/questions/{$question->id}/send")->assertOk();

        $response = $this->actingAs($me)->postJson("/api/questions/{$question->id}/close");

        $response->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.kari.status', 'unasked')
            ->assertJsonPath('data.answer', null);
        $this->assertMatchesApiExample('questions/show-sent', $response);
        // 期限は消さずに返す（#74 のレビュー）
        $this->assertNotNull($response->json('data.answer_url_expires_at'));

        $history = $question->kari->statusHistories()->latest('id')->first();
        $this->assertSame([KariStatus::Asked, KariStatus::Unasked, KariStatusCause::QuestionWithdrawn],
            [$history->from_status, $history->to_status, $history->cause]);

        // 取り下げた後は、また質問を作れる
        $this->actingAs($me)->postJson("/api/karis/{$question->kari_id}/questions", ['body' => '聞き直す'])->assertCreated();
    }

    #[Test]
    public function 送った質問でなければ取り下げられない_409(): void
    {
        foreach ([QuestionStatus::Draft, QuestionStatus::Closed] as $status) {
            [$me, $question] = $this->draftOf(['status' => $status]);

            $this->actingAs($me)->postJson("/api/questions/{$question->id}/close")->assertConflict();
        }
    }

    #[Test]
    public function 取り下げもメンバーでなければ_403(): void
    {
        [, $question] = $this->draftOf(['status' => QuestionStatus::Sent]);

        $this->actingAs(User::factory()->create())->postJson("/api/questions/{$question->id}/close")->assertForbidden();
    }

    private function fakeAi(GeneratedQuestion $result): void
    {
        $this->app->instance(QuestionGenerator::class, new class($result) implements QuestionGenerator
        {
            public function __construct(private GeneratedQuestion $result) {}

            public function generate(Kari $kari): GeneratedQuestion
            {
                return $this->result;
            }
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{User, Kari}
     */
    private function kariOf(array $attributes = []): array
    {
        $me = User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($me);
        $kari = Kari::factory()->create(['project_id' => $project->id, 'status' => KariStatus::Unasked, ...$attributes]);
        $kari->statusHistories()->create(['to_status' => $kari->status, 'cause' => KariStatusCause::Import]);

        return [$me, $kari];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{User, Question}
     */
    private function draftOf(array $attributes = []): array
    {
        [$me, $kari] = $this->kariOf();
        $question = Question::factory()->create([
            'kari_id' => $kari->id,
            'status' => QuestionStatus::Draft,
            'created_by' => $me->id,
            'body' => '送る文',
            ...$attributes,
        ]);

        return [$me, $question];
    }
}

<?php

namespace Tests\Feature\Api;

use App\Ai\GeneratedQuestion;
use App\Ai\QuestionGenerationInput;
use App\Ai\QuestionGenerator;
use App\Enums\AiRequestStatus;
use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Enums\QuestionStatus;
use App\Models\AiRequest;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use App\Queries\KariInputHash;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsApiExample;
use Tests\Concerns\SendsQuestion;
use Tests\Concerns\UsesAnswerLink;
use Tests\TestCase;

/**
 * B4 #23：AI で作る（7-1）・送る（7-4）・取り下げる（7-6）
 */
class QuestionFlowApiTest extends TestCase
{
    use AssertsApiExample;
    use RefreshDatabase;
    use SendsQuestion;
    use UsesAnswerLink;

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
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $response->json('data.draft_version'));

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

        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate", ['draft_version' => self::draftVersionOf($draft)])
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

        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate", ['draft_version' => self::draftVersionOf($draft)])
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

    #[Test]
    public function 画面が見ていた下書きと今の下書きが違えば_ai_を呼ばずに_409_draft_changed(): void
    {
        $this->fakeAi(new GeneratedQuestion(AiRequestStatus::Candidate, body: '案'));

        // 下書きがあるのに送らなかった・値が違う
        [$me, $question] = $this->draftOf();
        $url = "/api/karis/{$question->kari_id}/questions/generate";
        foreach ([[], ['draft_version' => str_repeat('0', 64)]] as $payload) {
            $this->actingAs($me)->postJson($url, $payload)->assertConflict()->assertJsonPath('reason', 'draft_changed');
        }

        // 下書きが無いのに送った
        [$other, $kari] = $this->kariOf();
        $this->actingAs($other)->postJson("/api/karis/{$kari->id}/questions/generate", ['draft_version' => self::draftVersionOf($question)])
            ->assertConflict()->assertJsonPath('reason', 'draft_changed');

        $this->assertSame(0, AiRequest::query()->count());
        $this->assertSame('送る文', $question->refresh()->body);
    }

    #[Test]
    public function draft_version_を空で送ると_422(): void
    {
        [$me, $kari] = $this->kariOf();

        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate", ['draft_version' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors(['draft_version']);
    }

    #[Test]
    public function 作っている間に下書きの文が直されたら_案を入れずに_409_で_記録は残す(): void
    {
        [$me, $question] = $this->draftOf();
        $this->fakeAiDuring(
            fn () => $question->update(['body' => 'ほかの人が直した']),
            new GeneratedQuestion(AiRequestStatus::Candidate, body: 'AI の案'),
        );

        $this->actingAs($me)->postJson("/api/karis/{$question->kari_id}/questions/generate", ['draft_version' => self::draftVersionOf($question)])
            ->assertConflict()->assertJsonPath('reason', 'changed_during_generation');

        $question->refresh();
        $this->assertSame(['ほかの人が直した', null], [$question->body, $question->ai_request_id]);
        // AI は呼んだので、記録は残す（上限に数える）
        $this->assertSame(AiRequestStatus::Candidate, $question->kari->aiRequests()->sole()->status);
    }

    #[Test]
    public function 作っている間に仮置きの情報が変わった_下書きが手で作られたときも_409(): void
    {
        // 仮置きの理由を直した（6-3）
        [$me, $kari] = $this->kariOf();
        $this->fakeAiDuring(fn () => $kari->update(['reason' => '直した理由']), new GeneratedQuestion(AiRequestStatus::Candidate, body: '案'));
        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate")
            ->assertConflict()->assertJsonPath('reason', 'changed_during_generation');
        $this->assertSame(0, $kari->questions()->count());

        // 作り始めた時は無かった下書きを、手で作った（7-2）
        [$me, $kari] = $this->kariOf();
        $this->fakeAiDuring(
            fn () => Question::factory()->create([
                'kari_id' => $kari->id, 'created_by' => $me->id, 'status' => QuestionStatus::Draft, 'body' => '手で書いた',
            ]),
            new GeneratedQuestion(AiRequestStatus::Candidate, body: '案'),
        );
        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate")
            ->assertConflict()->assertJsonPath('reason', 'changed_during_generation');
        $this->assertSame('手で書いた', $kari->questions()->sole()->body);
    }

    #[Test]
    public function 作っている間にメモだけ直されたときは_案を入れて_メモは残す(): void
    {
        [$me, $question] = $this->draftOf();
        $this->fakeAiDuring(
            fn () => $question->update(['dev_note' => '足したメモ']),
            new GeneratedQuestion(AiRequestStatus::Candidate, body: 'AI の案'),
        );

        $this->actingAs($me)->postJson("/api/karis/{$question->kari_id}/questions/generate", ['draft_version' => self::draftVersionOf($question)])
            ->assertOk()
            ->assertJsonPath('data.body', 'AI の案')
            ->assertJsonPath('data.dev_note', '足したメモ');
    }

    // ---- 7-3 下書きを直す（draft_version） ----

    #[Test]
    public function 直すときに_draft_version_が今の値と違えば_直さずに_409_draft_changed(): void
    {
        [$me, $question] = $this->draftOf();
        $seen = self::draftVersionOf($question);
        $question->update(['body' => 'ほかの人が直した']);

        $this->actingAs($me)->patchJson("/api/questions/{$question->id}", ['body' => '私の直し', 'draft_version' => $seen])
            ->assertConflict()->assertJsonPath('reason', 'draft_changed');
        $this->assertSame('ほかの人が直した', $question->refresh()->body);
    }

    #[Test]
    public function 直した返事の_draft_version_で送れて_メモだけの直しでは値が変わらない(): void
    {
        [$me, $question] = $this->draftOf();
        $before = self::draftVersionOf($question);
        $url = "/api/questions/{$question->id}";

        $memo = $this->actingAs($me)->patchJson($url, ['dev_note' => 'メモ', 'draft_version' => $before])->assertOk();
        $this->assertSame($before, $memo->json('data.draft_version'));

        $edited = $this->actingAs($me)->patchJson($url, ['body' => '直した文', 'draft_version' => $before])->assertOk();
        $this->assertMatchesApiExample('questions/show-draft', $edited);
        $after = $edited->json('data.draft_version');
        $this->assertNotSame($before, $after);

        $this->actingAs($me)->postJson("{$url}/send", ['draft_version' => $after])->assertOk();
    }

    // ---- 7-4 送る ----

    #[Test]
    public function 送ると質問は_sent_仮置きは_asked_になり_リンクを返す(): void
    {
        [$me, $question] = $this->draftOf();
        $this->travelTo('2026-12-12 10:00:00');

        $response = $this->sendQuestion($me, $question);

        $response->assertOk();
        $this->assertMatchesApiExample('questions/send', $response);
        $url = $response->json('data.answer_url');
        $this->assertStringStartsWith(rtrim((string) config('app.url'), '/').'/answer#', $url);

        $question->refresh();
        $token = self::answerTokenIn($url);
        // 質問ごとのリンクは作らず、プロジェクトのリンクを返す
        $this->assertSame($question->kari->project->answer_token, $token);
        $this->assertNull($question->answer_token_hash);
        $this->assertSame(QuestionStatus::Sent, $question->status);
        $this->assertSame($me->id, $question->sent_by);
        $this->assertSame('2026-12-26T10:00:00+09:00', $response->json('data.answer_url_expires_at'));

        $kari = $question->kari->refresh();
        $this->assertSame(KariStatus::Asked, $kari->status);
        $history = $kari->statusHistories()->latest('id')->first();
        $this->assertSame([KariStatus::Unasked, KariStatus::Asked, KariStatusCause::QuestionSent, $me->id],
            [$history->from_status, $history->to_status, $history->cause, $history->changed_by]);

        // 詳細には送った人と期限が入り、リンクは出ない
        $detail = $this->actingAs($me)->getJson("/api/questions/{$question->id}")->assertOk()->assertJsonPath('data.draft_version', '');
        $this->assertMatchesApiExample('questions/show-sent', $detail);
        $this->assertStringNotContainsString($token, (string) $detail->getContent());
    }

    #[Test]
    public function 文が空なら送れない_422(): void
    {
        [$me, $question] = $this->draftOf(['body' => null]);

        $this->sendQuestion($me, $question)
            ->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->assertSame(QuestionStatus::Draft, $question->refresh()->status);
    }

    #[Test]
    public function 二度送ると_409_で_履歴は_1_行だけ(): void
    {
        [$me, $question] = $this->draftOf();
        $url = "/api/questions/{$question->id}/send";
        // 2 回目も、1 回目に画面が見ていた値で送る（送った後の draft_version は "" で、送ると 422 になるため）
        $payload = ['draft_version' => self::draftVersionOf($question)];

        $this->actingAs($me)->postJson($url, $payload)->assertOk();
        $expiresAt = $question->refresh()->answer_token_expires_at;
        $this->travel(1)->hours();
        $this->actingAs($me)->postJson($url, $payload)->assertConflict()->assertJsonMissingPath('reason');

        $this->assertEquals($expiresAt, $question->refresh()->answer_token_expires_at);
        $this->assertSame(1, $question->kari->statusHistories()->where('cause', KariStatusCause::QuestionSent)->count());
    }

    #[Test]
    public function 送るのもメンバーでなければ_403(): void
    {
        [, $question] = $this->draftOf();

        $this->sendQuestion(User::factory()->create(), $question)->assertForbidden();
        $this->assertSame(QuestionStatus::Draft, $question->refresh()->status);
    }

    #[Test]
    public function draft_version_が無い_accept_stale_が真偽値でないときは_422(): void
    {
        [$me, $question] = $this->draftOf();
        $url = "/api/questions/{$question->id}/send";

        $this->actingAs($me)->postJson($url)->assertUnprocessable()->assertJsonValidationErrors(['draft_version']);
        $this->actingAs($me)->postJson($url, ['draft_version' => self::draftVersionOf($question), 'accept_stale' => 'true'])
            ->assertUnprocessable()->assertJsonValidationErrors(['accept_stale']);
        $this->assertSame(QuestionStatus::Draft, $question->refresh()->status);
    }

    #[Test]
    public function 送る前に下書きが変わっていたら_文が空でも先に_409_draft_changed(): void
    {
        [$me, $question] = $this->draftOf();
        $seen = self::draftVersionOf($question);
        // ほかの人が文を消した（空の文は 422 だが、先に「画面が見ていた中身と違う」で止める。7-4 の 4・5）
        $question->update(['body' => '']);

        $this->actingAs($me)->postJson("/api/questions/{$question->id}/send", ['draft_version' => $seen])
            ->assertConflict()->assertJsonPath('reason', 'draft_changed');
        $this->assertSame(QuestionStatus::Draft, $question->refresh()->status);
    }

    #[Test]
    public function ai_の案が古ければ_accept_stale_が_true_のときだけ送れる(): void
    {
        [$me, $kari] = $this->kariOf();
        $this->fakeAi(new GeneratedQuestion(AiRequestStatus::Candidate, body: 'AI の案'));
        $id = $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate")->assertCreated()->json('data.id');
        $kari->update(['reason' => '後から直した理由']);
        $version = $this->actingAs($me)->getJson("/api/questions/{$id}")
            ->assertJsonPath('data.ai_stale', true)->json('data.draft_version');
        $url = "/api/questions/{$id}/send";

        foreach ([['draft_version' => $version], ['draft_version' => $version, 'accept_stale' => false]] as $payload) {
            $this->actingAs($me)->postJson($url, $payload)->assertConflict()->assertJsonPath('reason', 'ai_stale');
        }
        $this->actingAs($me)->postJson($url, ['draft_version' => $version, 'accept_stale' => true])->assertOk();
    }

    #[Test]
    public function 仮置きの情報が変わると_ai_の案の下書きの_draft_version_も変わり_前の値では送れない(): void
    {
        [$me, $kari] = $this->kariOf();
        $this->fakeAi(new GeneratedQuestion(AiRequestStatus::Candidate, body: 'AI の案'));
        $created = $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate")->assertCreated();
        $id = $created->json('data.id');
        $kari->update(['reason' => '後から直した理由']);

        $this->actingAs($me)->postJson("/api/questions/{$id}/send", ['draft_version' => $created->json('data.draft_version'), 'accept_stale' => true])
            ->assertConflict()->assertJsonPath('reason', 'draft_changed');
    }

    // ---- 7-6 取り下げる ----

    #[Test]
    public function 取り下げると質問は_closed_仮置きは_unasked_に戻る(): void
    {
        [$me, $question] = $this->draftOf();
        $this->sendQuestion($me, $question)->assertOk();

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

            public function generate(QuestionGenerationInput $input, int $projectId): GeneratedQuestion
            {
                return $this->result;
            }
        });
    }

    /**
     * AI の返事を待つ間に、ほかの人が何かをした形（docs/api.md 7-1 の「AI の返事を待つ間に変わったとき」）
     */
    private function fakeAiDuring(Closure $whileWaiting, GeneratedQuestion $result): void
    {
        $this->app->instance(QuestionGenerator::class, new class($whileWaiting, $result) implements QuestionGenerator
        {
            public function __construct(private Closure $whileWaiting, private GeneratedQuestion $result) {}

            public function generate(QuestionGenerationInput $input, int $projectId): GeneratedQuestion
            {
                ($this->whileWaiting)();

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
        $import = Import::factory()->create(['project_id' => $project->id]);
        $kari = Kari::factory()->create([
            'project_id' => $project->id, 'first_import_id' => $import->id, 'status' => KariStatus::Unasked, ...$attributes,
        ]);
        // 場所が 1 つに決まらないと、AI を呼ばずに invalid_input になる（QuestionGenerationInputTest）
        KariLocation::factory()->create(['kari_id' => $kari->id, 'import_id' => $import->id]);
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

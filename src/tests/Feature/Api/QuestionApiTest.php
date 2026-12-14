<?php

namespace Tests\Feature\Api;

use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Enums\QuestionStatus;
use App\Models\Kari;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsApiExample;
use Tests\TestCase;

/**
 * B4 #23：質問を手で書く（7-2）・下書きを直す（7-3）・質問の詳細（7-5）
 */
class QuestionApiTest extends TestCase
{
    use AssertsApiExample;
    use RefreshDatabase;

    // ---- 7-2 手で書く ----

    #[Test]
    public function 手で書くと下書きができ_選択肢に_a_b_c_を振る(): void
    {
        [$me, $kari] = $this->kariOf();

        $response = $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions", [
            'body' => 'キャンセル料はいくらにしますか？',
            'dev_note' => '計算を直す',
            'options' => [['body' => '50％'], ['body' => '100％'], ['body' => '取らない']],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.ai_body', '')
            ->assertJsonPath('data.ai_warnings', [])
            ->assertJsonPath('data.ai_stale', false)
            ->assertJsonPath('data.created_by.id', $me->id);
        $this->assertSame(
            [['A', '50％'], ['B', '100％'], ['C', '取らない']],
            array_map(fn (array $o) => [$o['label'], $o['body']], $response->json('data.options')),
        );
        $this->assertMatchesApiExample('questions/show-draft', $response);
        // 下書きを作っても、仮置きは未質問のまま
        $this->assertSame(KariStatus::Unasked, $kari->refresh()->status);
    }

    #[Test]
    public function 選択肢とメモは省いてよい(): void
    {
        [$me, $kari] = $this->kariOf();

        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions", ['body' => '質問'])
            ->assertCreated()
            ->assertJsonPath('data.dev_note', '')
            ->assertJsonPath('data.options', []);
    }

    #[Test]
    public function 文が無い_選択肢が_27_個以上_選択肢の文が空なら_422(): void
    {
        [$me, $kari] = $this->kariOf();
        $url = "/api/karis/{$kari->id}/questions";

        $this->actingAs($me)->postJson($url, ['body' => '  '])
            ->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->actingAs($me)->postJson($url, ['body' => '質問', 'options' => array_fill(0, 27, ['body' => '案'])])
            ->assertUnprocessable()->assertJsonValidationErrors(['options']);
        $this->actingAs($me)->postJson($url, ['body' => '質問', 'options' => [['body' => '']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['options.0.body']);

        // 26 個までは作れる（Z まで）
        $this->actingAs($me)->postJson($url, ['body' => '質問', 'options' => array_fill(0, 26, ['body' => '案'])])
            ->assertCreated()->assertJsonPath('data.options.25.label', 'Z');
    }

    #[Test]
    public function 下書きか回答待ちの質問がもうあれば_409(): void
    {
        [$me, $kari] = $this->kariOf();
        $url = "/api/karis/{$kari->id}/questions";

        $this->actingAs($me)->postJson($url, ['body' => '1 つめ'])->assertCreated();
        $this->actingAs($me)->postJson($url, ['body' => '2 つめ'])->assertConflict();

        $this->assertSame(1, $kari->questions()->count());
    }

    #[Test]
    public function 未質問でない仮置きには作れない_409(): void
    {
        foreach ([KariStatus::Asked, KariStatus::Answered, KariStatus::Fixed] as $status) {
            [$me, $kari] = $this->kariOf(['status' => $status]);

            $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions", ['body' => '質問'])
                ->assertConflict();
        }
    }

    #[Test]
    public function 取り下げた質問だけなら_また作れる(): void
    {
        [$me, $kari] = $this->kariOf();
        Question::factory()->create(['kari_id' => $kari->id, 'status' => QuestionStatus::Closed, 'created_by' => $me->id]);

        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions", ['body' => '聞き直す'])
            ->assertCreated();
    }

    #[Test]
    public function メンバーでない人は_中身が正しくなくても_403(): void
    {
        [, $kari] = $this->kariOf();

        $this->actingAs(User::factory()->create())->postJson("/api/karis/{$kari->id}/questions", [])
            ->assertForbidden();
    }

    // ---- 7-3 下書きを直す ----

    #[Test]
    public function 送った項目だけ直し_ai_body_は変えない(): void
    {
        [$me, $question] = $this->draftOf(['ai_body' => 'AI の案', 'body' => '前の文', 'dev_note' => '前のメモ']);

        $response = $this->actingAs($me)->patchJson("/api/questions/{$question->id}", [
            'body' => '新しい文',
            'ai_body' => '書き換え',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.body', '新しい文')
            ->assertJsonPath('data.dev_note', '前のメモ')
            ->assertJsonPath('data.ai_body', 'AI の案');
        $this->assertMatchesApiExample('questions/show-draft', $response);
    }

    #[Test]
    public function 選択肢を送ると丸ごと入れ替わり_送らなければそのまま(): void
    {
        [$me, $question] = $this->draftOf();
        $url = "/api/questions/{$question->id}";

        $this->actingAs($me)->patchJson($url, ['options' => [['body' => '前の 1'], ['body' => '前の 2']]])->assertOk();
        $this->actingAs($me)->patchJson($url, ['dev_note' => 'メモだけ'])
            ->assertOk()->assertJsonCount(2, 'data.options');

        $this->actingAs($me)->patchJson($url, ['options' => [['id' => 999, 'label' => 'X', 'body' => '新しい 1']]])
            ->assertOk()
            ->assertJsonPath('data.options.0.label', 'A')
            ->assertJsonPath('data.options.0.body', '新しい 1')
            ->assertJsonCount(1, 'data.options');
        $this->assertSame(1, $question->options()->count());

        $this->actingAs($me)->patchJson($url, ['options' => []])
            ->assertOk()->assertJsonPath('data.options', []);
    }

    #[Test]
    public function 下書きの間は文を空にできる(): void
    {
        [$me, $question] = $this->draftOf(['body' => '前の文']);

        $this->actingAs($me)->patchJson("/api/questions/{$question->id}", ['body' => ''])
            ->assertOk()->assertJsonPath('data.body', '');
    }

    #[Test]
    public function 送った後と取り下げた後は直せない_409(): void
    {
        foreach ([QuestionStatus::Sent, QuestionStatus::Closed] as $status) {
            [$me, $question] = $this->draftOf(['status' => $status, 'body' => '送った文']);

            $this->actingAs($me)->patchJson("/api/questions/{$question->id}", ['body' => '書き換え'])
                ->assertConflict();
            $this->assertSame('送った文', $question->refresh()->body);
        }
    }

    #[Test]
    public function 直すときもメンバーでなければ_403(): void
    {
        [, $question] = $this->draftOf();

        $this->actingAs(User::factory()->create())->patchJson("/api/questions/{$question->id}", ['body' => 1])
            ->assertForbidden();
    }

    // ---- 7-5 詳細 ----

    #[Test]
    public function ダミーデータの詳細は例と同じ形(): void
    {
        $this->seed();
        $taro = User::where('github_login', 'taro-dev')->firstOrFail();
        // Q-001 回答待ち／Q-002 回答の後／Q-004 AI の案の下書き
        $cases = ['Q-001' => 'questions/show-sent', 'Q-002' => 'questions/show', 'Q-004' => 'questions/show-draft'];

        foreach ($cases as $code => $example) {
            $question = Kari::where('code', $code)->firstOrFail()->questions()->firstOrFail();
            $response = $this->actingAs($taro)->getJson("/api/questions/{$question->id}");

            $response->assertOk();
            $this->assertMatchesApiExample($example, $response);
        }
    }

    #[Test]
    public function ai_の案の注意を返し_仮置きの情報が変わると古いと返す(): void
    {
        $this->seed();
        $taro = User::where('github_login', 'taro-dev')->firstOrFail();
        $kari = Kari::where('code', 'Q-004')->firstOrFail();
        $question = $kari->questions()->firstOrFail();

        $this->actingAs($taro)->getJson("/api/questions/{$question->id}")
            ->assertOk()
            ->assertJsonPath('data.ai_stale', false)
            ->assertJsonCount(1, 'data.ai_warnings');

        // 理由を直す（6-3）と、AI に渡すものが変わるので古くなる
        $this->actingAs($taro)->patchJson("/api/karis/{$kari->id}", ['reason' => '別の理由'])->assertOk();
        $this->actingAs($taro)->getJson("/api/questions/{$question->id}")->assertJsonPath('data.ai_stale', true);
    }

    #[Test]
    public function 回答の後は選んだ選択肢と自由記述を返す(): void
    {
        $this->seed();
        $taro = User::where('github_login', 'taro-dev')->firstOrFail();
        $question = Kari::where('code', 'Q-002')->firstOrFail()->questions()->firstOrFail();

        $answer = $this->actingAs($taro)->getJson("/api/questions/{$question->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->json('data.answer');

        $this->assertNotSame('', $answer['option_label']);
        $this->assertSame('エミシス 担当者', $answer['respondent_name']);
    }

    #[Test]
    public function 詳細もメンバーでなければ_403_無ければ_404(): void
    {
        [, $question] = $this->draftOf();

        $this->actingAs(User::factory()->create())->getJson("/api/questions/{$question->id}")->assertForbidden();
        $this->actingAs(User::factory()->create())->getJson('/api/questions/999999')->assertNotFound();
    }

    /**
     * メンバーの人と、そのプロジェクトの未質問の仮置き
     *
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
            ...$attributes,
        ]);

        return [$me, $question];
    }
}

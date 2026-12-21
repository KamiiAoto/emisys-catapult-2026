<?php

namespace Tests\Feature\Api;

use App\Enums\KariStatus;
use App\Enums\QuestionStatus;
use App\Models\Answer;
use App\Models\Kari;
use App\Models\Project;
use App\Models\Question;
use App\Support\AnswerLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsApiExample;
use Tests\Concerns\SendsQuestion;
use Tests\TestCase;

/**
 * B6 #25：お客様が回答リンクで質問を見る（8-1）。使えないリンクは開けない
 */
class AnswerLinkApiTest extends TestCase
{
    use AssertsApiExample;
    use RefreshDatabase;
    use SendsQuestion;

    #[Test]
    public function ログインしなくても_リンクの質問だけが見られる(): void
    {
        [$question, $token] = $this->sentQuestion(['body' => '何分刻みにしますか？']);
        $question->options()->create(['label' => 'B', 'body' => '30 分', 'sort_order' => 1]);
        $question->options()->create(['label' => 'A', 'body' => '15 分', 'sort_order' => 0]);
        [$other, $otherToken] = $this->sentQuestion(['body' => '別の質問']);

        $this->assertGuest();
        $response = $this->getJson("/api/answer/{$token}");

        $response->assertOk()
            ->assertJsonPath('data.project_name', $question->kari->project->name)
            ->assertJsonPath('data.question.body', '何分刻みにしますか？')
            ->assertJsonPath('data.question.options.0.label', 'A')
            ->assertJsonPath('data.question.options.1.label', 'B')
            ->assertJsonPath('data.expires_at', $question->answer_token_expires_at?->toIso8601String());
        $this->assertMatchesApiExample('answer/show', $response);

        $this->getJson("/api/answer/{$otherToken}")->assertOk()->assertJsonPath('data.question.body', $other->body);
    }

    #[Test]
    public function 開発者向けの情報は返さない(): void
    {
        [$question, $token] = $this->sentQuestion(['ai_body' => '秘密のAI案', 'dev_note' => '秘密のメモ']);
        $question->kari->update([
            'description' => '秘密の説明', 'reason' => '秘密の理由', 'alternatives' => '秘密の候補',
        ]);

        $content = $this->getJson("/api/answer/{$token}")->assertOk()->json();

        $this->assertStringNotContainsString('秘密', json_encode($content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function 無いリンクは_404(): void
    {
        [$question] = $this->sentQuestion();
        Question::factory()->create(['status' => QuestionStatus::Draft]);

        $this->getJson('/api/answer/'.str_repeat('0', 64))
            ->assertNotFound()->assertJsonPath('message', 'このリンクは見つかりません。');
        // DB の中のハッシュや質問の ID を入れても開けない
        $this->getJson("/api/answer/{$question->answer_token_hash}")->assertNotFound();
        $this->getJson("/api/answer/{$question->id}")->assertNotFound();
    }

    #[Test]
    public function 期限の_14_日が来るまで開けて_来たら_410(): void
    {
        $this->travelTo('2026-12-12 10:00:00');
        [, $token] = $this->sentQuestion();

        $this->travelTo('2026-12-26 09:59:59');
        $this->getJson("/api/answer/{$token}")->assertOk();

        $this->travelTo('2026-12-26 10:00:00');
        $this->assertGone($token, 'expired');
    }

    #[Test]
    public function 回答済みは_410_で_期限が切れた後も_answered(): void
    {
        [$question, $token] = $this->sentQuestion();
        Answer::factory()->create(['question_id' => $question->id]);
        $question->update(['status' => QuestionStatus::Closed]);

        $this->assertGone($token, 'answered');
        $this->travel(AnswerLink::EXPIRES_IN_DAYS + 1)->days();
        $this->assertGone($token, 'answered');
    }

    #[Test]
    public function 取り下げた質問は_410_で_期限が切れた後も_closed(): void
    {
        [$question, $token] = $this->sentQuestion();
        $question->update(['status' => QuestionStatus::Closed]);

        $this->assertGone($token, 'closed');
        $this->travel(AnswerLink::EXPIRES_IN_DAYS + 1)->days();
        $this->assertGone($token, 'closed');
    }

    #[Test]
    public function 送る_api_が返したリンクで_そのまま開ける(): void
    {
        $project = Project::factory()->create();
        $project->members()->attach($project->created_by);
        $kari = Kari::factory()->create(['project_id' => $project->id, 'status' => KariStatus::Unasked]);
        $question = Question::factory()->create(['kari_id' => $kari->id, 'created_by' => $project->created_by]);

        $url = $this->sendQuestion($project->creator, $question)
            ->assertOk()->json('data.answer_url');
        $this->app['auth']->forgetGuards();

        $this->assertGuest();
        $this->getJson('/api/answer/'.basename($url))->assertOk()->assertJsonPath('data.question.body', $question->body);
    }

    private function assertGone(string $token, string $reason): void
    {
        $this->getJson("/api/answer/{$token}")
            ->assertStatus(410)
            ->assertJsonPath('reason', $reason)
            ->assertJsonStructure(['message', 'reason'])
            ->assertJsonMissingPath('data');
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{Question, string}
     */
    private function sentQuestion(array $attributes = []): array
    {
        $link = AnswerLink::issue();
        $question = Question::factory()->create([
            'kari_id' => Kari::factory()->state(['status' => KariStatus::Asked]),
            'status' => QuestionStatus::Sent,
            'sent_at' => now(),
            'answer_token_hash' => $link->hash,
            'answer_token_expires_at' => $link->expiresAt,
            ...$attributes,
        ]);

        return [$question, $link->token];
    }
}

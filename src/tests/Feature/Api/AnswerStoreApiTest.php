<?php

namespace Tests\Feature\Api;

use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Enums\QuestionStatus;
use App\Models\Answer;
use App\Models\Kari;
use App\Models\Project;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\User;
use App\Support\AnswerLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsApiExample;
use Tests\Concerns\SendsQuestion;
use Tests\TestCase;

/**
 * B5 #24：お客様が回答する（8-2）
 */
class AnswerStoreApiTest extends TestCase
{
    use AssertsApiExample;
    use RefreshDatabase;
    use SendsQuestion;

    #[Test]
    public function 選択肢と自由記述で答えると_質問は閉じ_仮置きは回答済みになる(): void
    {
        [$question, $token, $options] = $this->sentQuestion();

        $this->assertGuest();
        $response = $this->postJson("/api/answer/{$token}/questions/{$question->id}", [
            'question_option_id' => $options[1]->id,
            'body' => '土日も同じです。',
            'respondent_name' => '山田',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.option_label', 'B')
            ->assertJsonPath('data.option_body', '30 分')
            ->assertJsonPath('data.body', '土日も同じです。')
            ->assertJsonPath('data.respondent_name', '山田');
        $this->assertMatchesApiExample('answer/store', $response);

        $this->assertSame(QuestionStatus::Closed, $question->refresh()->status);
        $kari = $question->kari->refresh();
        $this->assertSame(KariStatus::Answered, $kari->status);
        $history = $kari->statusHistories()->latest('id')->first();
        // お客様の操作なので、変えた人は空
        $this->assertSame([KariStatus::Asked, KariStatus::Answered, KariStatusCause::Answered, null],
            [$history->from_status, $history->to_status, $history->cause, $history->changed_by]);
    }

    #[Test]
    public function 選択肢だけ_自由記述だけでも答えられ_空の項目は空文字で返す(): void
    {
        [$question, $token, $options] = $this->sentQuestion();
        $this->postJson("/api/answer/{$token}/questions/{$question->id}", ['question_option_id' => $options[0]->id])
            ->assertCreated()
            ->assertJsonPath('data.body', '')
            ->assertJsonPath('data.respondent_name', '');

        [$question2, $token2] = $this->sentQuestion();
        $this->postJson("/api/answer/{$token2}/questions/{$question2->id}", ['body' => '決めていません。'])
            ->assertCreated()
            ->assertJsonPath('data.option_label', '')
            ->assertJsonPath('data.option_body', '');
    }

    #[Test]
    public function 選択肢も自由記述も空なら_422_で_両方の項目に付ける(): void
    {
        [$question, $token] = $this->sentQuestion();

        $this->postJson("/api/answer/{$token}/questions/{$question->id}", ['question_option_id' => null, 'body' => '  ', 'respondent_name' => '山田'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['question_option_id', 'body']);

        $this->assertSame(QuestionStatus::Sent, $question->refresh()->status);
        $this->assertSame(0, Answer::count());
    }

    #[Test]
    public function ほかの質問の選択肢は_422(): void
    {
        [$question, $token] = $this->sentQuestion();
        [, , $otherOptions] = $this->sentQuestion();

        $this->postJson("/api/answer/{$token}/questions/{$question->id}", ['question_option_id' => $otherOptions[0]->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['question_option_id']);
        $this->postJson("/api/answer/{$token}/questions/{$question->id}", ['question_option_id' => 999999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['question_option_id']);

        $this->assertSame(QuestionStatus::Sent, $question->refresh()->status);
    }

    #[Test]
    public function 二回目の回答は_410_answered_で_回答も履歴も増えない(): void
    {
        [$question, $token, $options] = $this->sentQuestion();

        $this->postJson("/api/answer/{$token}/questions/{$question->id}", ['question_option_id' => $options[0]->id])->assertCreated();
        $this->postJson("/api/answer/{$token}/questions/{$question->id}", ['body' => 'やっぱり B'])
            ->assertStatus(410)
            ->assertJsonPath('reason', 'answered');

        $this->assertSame(1, Answer::count());
        $this->assertSame(1, $question->kari->statusHistories()->where('cause', KariStatusCause::Answered)->count());
        // 回答した質問は 8-1 に出ない。リンクは使える
        $this->getJson("/api/answer/{$token}")->assertOk()->assertJsonPath('data.questions', []);
    }

    /**
     * 最初の確かめとロックのあいだに、別の回答が入ったとき（同時に 2 回送られたとき）。
     * ロックした後の ensureUsable() を消すと、このテストが落ちる。
     * 割り込ませた回答も 8-2 のトランザクションの中で書くので、410 で一緒に消える。件数ではなく 410 の理由で確かめる
     */
    #[Test]
    public function ロックの前に別の回答が入っていたら_410_answered(): void
    {
        [$question, $token, $options] = $this->sentQuestion();
        $this->beforeLock(function () use ($question, $options) {
            Answer::create(['question_id' => $question->id, 'question_option_id' => $options[0]->id]);
            Question::whereKey($question->id)->update(['status' => QuestionStatus::Closed]);
        });

        $this->postJson("/api/answer/{$token}/questions/{$question->id}", ['body' => 'やっぱり B'])
            ->assertStatus(410)
            ->assertJsonPath('reason', 'answered');
    }

    /**
     * 最初の確かめとロックのあいだに、質問が取り下げられたとき（7-6 と同時）
     */
    #[Test]
    public function ロックの前に取り下げられていたら_410_closed_で_回答は残らない(): void
    {
        [$question, $token] = $this->sentQuestion();
        $this->beforeLock(fn () => Question::whereKey($question->id)->update(['status' => QuestionStatus::Closed]));

        $this->postJson("/api/answer/{$token}/questions/{$question->id}", ['body' => '答え'])
            ->assertStatus(410)
            ->assertJsonPath('reason', 'closed');

        $this->assertSame(0, Answer::count());
        $this->assertSame(KariStatus::Asked, $question->kari->fresh()->status);
    }

    #[Test]
    public function 取り下げた質問は_410_closed(): void
    {
        [$question, $token] = $this->sentQuestion();
        $question->update(['status' => QuestionStatus::Closed]);

        $this->postJson("/api/answer/{$token}/questions/{$question->id}", ['body' => '答え'])
            ->assertStatus(410)->assertJsonPath('reason', 'closed');
        $this->assertSame(0, Answer::count());
    }

    #[Test]
    public function 期限が切れたら_中身が空でも_422_より先に_410_expired(): void
    {
        [$question, $token] = $this->sentQuestion();
        $this->travel(AnswerLink::EXPIRES_IN_DAYS + 1)->days();

        $this->postJson("/api/answer/{$token}/questions/{$question->id}", [])
            ->assertStatus(410)->assertJsonPath('reason', 'expired');
        $this->assertSame(0, Answer::count());
    }

    #[Test]
    public function 無いリンクは_404(): void
    {
        [$question] = $this->sentQuestion();

        $this->postJson('/api/answer/'.str_repeat('a', 64)."/questions/{$question->id}", ['body' => '答え'])->assertNotFound();
        $this->assertSame(0, Answer::count());
    }

    /**
     * リンクで答えられるのは、そのプロジェクトの送った質問だけ。中身が空でも、422 より先に 404
     */
    #[Test]
    public function ほかのプロジェクトの質問と下書きと無い質問は_404(): void
    {
        [$question, $token] = $this->sentQuestion();
        [$other] = $this->sentQuestion();
        $draft = Question::factory()->create([
            'kari_id' => Kari::factory()->state(['project_id' => $question->kari->project_id]),
            'status' => QuestionStatus::Draft,
        ]);

        foreach ([$other->id, $draft->id, 999999] as $id) {
            $this->postJson("/api/answer/{$token}/questions/{$id}", ['body' => '答え'])
                ->assertNotFound()->assertJsonPath('message', 'この質問は見つかりません。');
            $this->postJson("/api/answer/{$token}/questions/{$id}", [])->assertNotFound();
        }
        // 整数に入らない番号でも 500 にしない
        $this->postJson("/api/answer/{$token}/questions/99999999999999999999", ['body' => '答え'])->assertNotFound();
        $this->assertSame(0, Answer::count());
        $this->assertSame(QuestionStatus::Sent, $other->refresh()->status);
    }

    #[Test]
    public function 一つに答えた後も_同じリンクで残りに答えられる(): void
    {
        [$first, $token] = $this->sentQuestion();
        [$second] = $this->sentQuestion($first->kari->project);

        $this->postJson("/api/answer/{$token}/questions/{$first->id}", ['body' => '1 つ目'])->assertCreated();
        $this->assertSame([$second->id], $this->getJson("/api/answer/{$token}")->assertOk()->json('data.questions.*.id'));
        $this->postJson("/api/answer/{$token}/questions/{$second->id}", ['body' => '2 つ目'])->assertCreated();

        $this->assertSame([$first->id => '1 つ目', $second->id => '2 つ目'], Answer::pluck('body', 'question_id')->all());
    }

    #[Test]
    public function 質問を送ってから回答するまで_api_でつながる(): void
    {
        // 7-4 で送った返事のリンクで答え、7-5 に回答が出る
        $me = User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($me);
        $kari = Kari::factory()->create(['project_id' => $project->id, 'status' => KariStatus::Unasked]);
        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions", [
            'body' => '何分刻みにしますか？',
            'options' => [['body' => '15 分'], ['body' => '30 分']],
        ])->assertCreated();
        $question = $kari->questions()->sole();
        $url = $this->sendQuestion($me, $question)->assertOk()->json('data.answer_url');
        $token = substr($url, strrpos($url, '/') + 1);

        $this->app['auth']->forgetGuards();
        $this->postJson("/api/answer/{$token}/questions/{$question->id}", ['question_option_id' => $question->options()->where('label', 'A')->value('id')])
            ->assertCreated();

        $this->actingAs($me)->getJson("/api/questions/{$question->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.kari.status', 'answered')
            ->assertJsonPath('data.answer.option_label', 'A');
        // API が足した履歴：送った（unasked → asked）・回答が来た（asked → answered）
        $this->assertSame([['unasked', 'asked', 'question_sent'], ['asked', 'answered', 'answered']], $kari->statusHistories()->orderBy('id')->get()
            ->map(fn ($h) => [$h->from_status?->value, $h->to_status->value, $h->cause->value])->all());
    }

    /**
     * 8-2 が仮置きを読んだ直後（質問を読み直す前）に、1 回だけ $race を動かす（先に通った別のリクエストの代わり）。
     * 8-2 は最初の確かめのあとで、はじめて仮置きを読む
     */
    private function beforeLock(callable $race): void
    {
        $done = false;
        Kari::retrieved(function () use (&$done, $race) {
            if (! $done) {
                $done = true;
                $race();
            }
        });
    }

    /**
     * 送った質問（選択肢 A・B）と、そのプロジェクトのリンクの文字
     *
     * @return array{Question, string, list<QuestionOption>}
     */
    private function sentQuestion(?Project $project = null): array
    {
        $project ??= Project::factory()->create();
        $kari = Kari::factory()->create(['project_id' => $project->id, 'status' => KariStatus::Asked]);
        $kari->statusHistories()->create(['to_status' => KariStatus::Asked, 'cause' => KariStatusCause::QuestionSent]);
        $question = Question::factory()->create([
            'kari_id' => $kari->id,
            'status' => QuestionStatus::Sent,
            'sent_at' => now(),
            'answer_token_expires_at' => AnswerLink::expiresAt(),
        ]);
        $options = [
            $question->options()->create(['label' => 'A', 'body' => '15 分', 'sort_order' => 0]),
            $question->options()->create(['label' => 'B', 'body' => '30 分', 'sort_order' => 1]),
        ];

        return [$question, (string) $project->answer_token, $options];
    }
}

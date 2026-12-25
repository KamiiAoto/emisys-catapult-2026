<?php

namespace Tests\Feature\Api;

use App\Enums\KariStatus;
use App\Enums\QuestionStatus;
use App\Models\Answer;
use App\Models\Kari;
use App\Models\Project;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\User;
use App\Support\AnswerLink;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsApiExample;
use Tests\Concerns\SendsQuestion;
use Tests\Concerns\UsesAnswerLink;
use Tests\TestCase;

/**
 * B6 #25：お客様が回答リンクで質問を見る（8-1）。#231：リンクはプロジェクトに 1 つで、作り直せる（5-8）
 */
class AnswerLinkApiTest extends TestCase
{
    use AssertsApiExample;
    use RefreshDatabase;
    use SendsQuestion;
    use UsesAnswerLink;

    #[Test]
    public function ログインしなくても_プロジェクトの質問が全部見られる(): void
    {
        [$question, $token] = $this->sentQuestion(['body' => '何分刻みにしますか？', 'sent_at' => now()->subHour()]);
        $question->options()->create(['label' => 'B', 'body' => '30 分', 'sort_order' => 1]);
        $question->options()->create(['label' => 'A', 'body' => '15 分', 'sort_order' => 0]);
        [$earlier] = $this->sentQuestion(['body' => '先に送った質問', 'sent_at' => now()->subHours(2)], $question->kari->project);
        [$other, $otherToken] = $this->sentQuestion(['body' => '別のプロジェクトの質問']);

        $this->assertGuest();
        $response = $this->getAnswerForm($token);

        // 送った順
        $response->assertOk()
            ->assertJsonCount(2, 'data.questions')
            ->assertJsonPath('data.project_name', $question->kari->project->name)
            ->assertJsonPath('data.questions.0.id', $earlier->id)
            ->assertJsonPath('data.questions.0.options', [])
            ->assertJsonPath('data.questions.1.body', '何分刻みにしますか？')
            ->assertJsonPath('data.questions.1.options.0.label', 'A')
            ->assertJsonPath('data.questions.1.options.1.label', 'B')
            ->assertJsonPath('data.questions.1.expires_at', $question->answer_token_expires_at?->toIso8601String());
        $this->assertMatchesApiExample('answer/show', $response);

        $this->assertSame([$other->id], $this->getAnswerForm($otherToken)->assertOk()->json('data.questions.*.id'));
    }

    #[Test]
    public function 開発者向けの情報は返さない(): void
    {
        [$question, $token] = $this->sentQuestion(['ai_body' => '秘密のAI案', 'dev_note' => '秘密のメモ']);
        $question->kari->update([
            'description' => '秘密の説明', 'reason' => '秘密の理由', 'alternatives' => '秘密の候補',
        ]);

        $content = $this->getAnswerForm($token)->assertOk()->assertJsonCount(1, 'data.questions')->json();

        $this->assertStringNotContainsString('秘密', json_encode($content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function 答えられなくなった質問の理由を_gone_questions_に入れる(): void
    {
        $project = Project::factory()->create();
        [$answered, $token] = $this->sentQuestion(project: $project);
        [$withdrawn] = $this->sentQuestion(['status' => QuestionStatus::Closed], $project);
        [$expired] = $this->sentQuestion(['answer_token_expires_at' => now()->subSecond()], $project);
        $this->sentQuestion(project: $project);
        $this->sentQuestion(['status' => QuestionStatus::Draft, 'sent_at' => null, 'answer_token_expires_at' => null], $project);
        [$other, $otherToken] = $this->sentQuestion();
        $this->postAnswer($token, $answered->id, ['body' => 'はい'])->assertCreated();
        $this->postAnswer($otherToken, $other->id, ['body' => 'はい'])->assertCreated();

        $response = $this->getAnswerForm($token)->assertOk()
            ->assertJsonCount(1, 'data.questions')
            ->assertJsonPath('data.gone_questions', [
                ['id' => $answered->id, 'reason' => 'answered'],
                ['id' => $withdrawn->id, 'reason' => 'closed'],
                ['id' => $expired->id, 'reason' => 'expired'],
            ]);
        $this->assertMatchesApiExample('answer/show', $response);
    }

    #[Test]
    public function 何も答えていないときの文は_画面の欄の名前に合わせる(): void
    {
        $project = Project::factory()->create();
        [$withOptions, $token] = $this->sentQuestion(project: $project);
        QuestionOption::factory()->create(['question_id' => $withOptions->id]);
        [$withoutOptions] = $this->sentQuestion(project: $project);

        $this->postAnswer($token, $withOptions->id)
            ->assertJsonValidationErrors(['body' => '選択肢を選ぶか、「その他・補足」に入力してください。']);
        $this->postAnswer($token, $withoutOptions->id)
            ->assertJsonValidationErrors(['body' => '「ご回答」に入力してください。']);
    }

    #[Test]
    public function 下書き_回答済み_取り下げの質問は出ず_1_つも無くても_200(): void
    {
        [$answered, $token] = $this->sentQuestion();
        $project = $answered->kari->project;
        Answer::factory()->create(['question_id' => $answered->id]);
        $answered->update(['status' => QuestionStatus::Closed]);
        $this->sentQuestion(['status' => QuestionStatus::Closed], $project);
        $this->sentQuestion(['status' => QuestionStatus::Draft, 'sent_at' => null, 'answer_token_expires_at' => null], $project);

        $this->getAnswerForm($token)->assertOk()
            ->assertJsonPath('data.project_name', $project->name)
            ->assertJsonPath('data.questions', []);
    }

    #[Test]
    public function 質問は期限の_14_日が来るまで出て_来たら出ない(): void
    {
        $this->travelTo('2026-12-12 10:00:00');
        [$question, $token] = $this->sentQuestion();

        $this->travelTo('2026-12-26 09:59:59');
        $this->assertSame([$question->id], $this->getAnswerForm($token)->assertOk()->json('data.questions.*.id'));

        $this->travelTo('2026-12-26 10:00:00');
        $this->getAnswerForm($token)->assertOk()->assertJsonPath('data.questions', []);
    }

    #[Test]
    public function 無いリンクは_404(): void
    {
        [$question] = $this->sentQuestion();
        $project = $question->kari->project;

        $this->getAnswerForm(str_repeat('0', 64))
            ->assertNotFound()->assertJsonPath('message', 'このリンクは見つかりません。');
        // DB の中のハッシュや ID を入れても開けない
        $this->getAnswerForm($project->answer_token_hash)->assertNotFound();
        $this->getAnswerForm((string) $project->id)->assertNotFound();
        // 文字が無い（/answer だけを開いた）
        $this->getAnswerForm('')->assertNotFound();
        $this->getJson('/api/answer')->assertNotFound();
    }

    #[Test]
    public function 質問を_2_つ送っても同じリンクで_2_つとも見られる(): void
    {
        [$me, $project] = $this->projectWithMember();
        $urls = [];
        foreach (['1 つ目', '2 つ目'] as $body) {
            $kari = Kari::factory()->create(['project_id' => $project->id, 'status' => KariStatus::Unasked]);
            $question = Question::factory()->create(['kari_id' => $kari->id, 'created_by' => $me->id, 'body' => $body]);
            $urls[] = $this->sendQuestion($me, $question)->assertOk()->json('data.answer_url');
        }
        $this->assertSame($urls[0], $urls[1]);
        $this->assertSame($project->refresh()->answerUrl(), $urls[0]);
        $this->app['auth']->forgetGuards();

        $this->assertGuest();
        $this->assertSame(['1 つ目', '2 つ目'], $this->getAnswerForm(self::answerTokenIn($urls[0]))->assertOk()->json('data.questions.*.body'));
    }

    #[Test]
    public function リンクの文字は推測されにくい_毎回違う_64_文字(): void
    {
        $tokens = [AnswerLink::issue()->token, AnswerLink::issue()->token];

        $this->assertNotSame($tokens[0], $tokens[1]);
        foreach ($tokens as $token) {
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $token);
        }
    }

    // ---- 5-8 作り直す ----

    #[Test]
    public function 作り直すと新しいリンクで開け_古いリンクは_404(): void
    {
        [$question, $old] = $this->sentQuestion();
        $project = $question->kari->project;
        $me = User::factory()->create();
        $project->members()->attach($me);

        $response = $this->actingAs($me)->postJson("/api/projects/{$project->id}/answer-link")->assertOk();

        $this->assertMatchesApiExample('projects/answer-link', $response);
        $new = self::answerTokenIn($response->json('data.answer_url'));
        $this->assertNotSame($old, $new);
        $this->getJson("/api/projects/{$project->id}")->assertJsonPath('data.answer_url', $response->json('data.answer_url'));
        $this->getAnswerForm($old)->assertNotFound();
        $this->postAnswer($old, $question->id, ['body' => '答え'])->assertNotFound();
        $this->assertSame([$question->id], $this->getAnswerForm($new)->assertOk()->json('data.questions.*.id'));
    }

    #[Test]
    public function 作り直すのはログインした_メンバーだけ(): void
    {
        [$question, $token] = $this->sentQuestion();
        $url = "/api/projects/{$question->kari->project_id}/answer-link";

        $this->postJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->postJson($url)->assertForbidden();

        $this->getAnswerForm($token)->assertOk();
    }

    #[Test]
    public function リンクの文字は暗号化して持ち_読めなくなっても詳細は開け_作り直せる(): void
    {
        [$me, $project] = $this->projectWithMember();
        $raw = (string) DB::table('projects')->where('id', $project->id)->value('answer_token');
        $this->assertStringNotContainsString((string) $project->answer_token, $raw);

        // APP_KEY が変わったときと同じ、復号できない値
        DB::table('projects')->where('id', $project->id)->update(['answer_token' => 'broken']);
        $this->actingAs($me)->getJson("/api/projects/{$project->id}")->assertOk()->assertJsonPath('data.answer_url', '');
        $url = $this->postJson("/api/projects/{$project->id}/answer-link")->assertOk()->json('data.answer_url');
        $this->getJson("/api/projects/{$project->id}")->assertJsonPath('data.answer_url', $url);
    }

    #[Test]
    public function マイグレーションは今あるプロジェクトのリンクも作る(): void
    {
        [$me, $project] = $this->projectWithMember();
        $migration = require database_path('migrations/2026_12_24_000001_add_answer_link_to_projects_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('projects', 'answer_token'));

        $migration->up();

        $url = $this->actingAs($me)->getJson("/api/projects/{$project->id}")->assertOk()->json('data.answer_url');
        $this->getAnswerForm(self::answerTokenIn($url))->assertOk()->assertJsonPath('data.project_name', $project->name);
    }

    /**
     * MySQL は ALTER を取り消せないので、行を埋める所で落ちると列だけが残る。その状態から打ち直せること
     */
    #[Test]
    public function マイグレーションは途中で落ちた後に打ち直せ_前にできたリンクは変えない(): void
    {
        [, $done] = $this->projectWithMember();
        [$me, $project] = $this->projectWithMember();
        DB::table('projects')->where('id', $project->id)->update(['answer_token' => null, 'answer_token_hash' => null]);
        $migration = require database_path('migrations/2026_12_24_000001_add_answer_link_to_projects_table.php');

        $migration->up();
        $this->assertTrue(Schema::hasIndex('projects', ['answer_token_hash'], 'unique'));
        $this->assertSame($done->answerUrl(), $done->fresh()?->answerUrl());
        $this->assertNotSame('', $project->fresh()?->answerUrl());

        // 列が 1 つだけ足された所で落ちたとき
        $migration->down();
        Schema::table('projects', fn (Blueprint $table) => $table->text('answer_token')->nullable());
        $migration->up();
        $url = $this->actingAs($me)->getJson("/api/projects/{$project->id}")->assertOk()->json('data.answer_url');
        $this->getAnswerForm(self::answerTokenIn($url))->assertOk();
    }

    /**
     * 本番の切り替え中に、前の版のコードが作ったプロジェクト（リンクが空）
     */
    #[Test]
    public function リンクが無いプロジェクトは_詳細を開くか質問を送ると作られ_その後は変わらない(): void
    {
        [$me, $project] = $this->projectWithMember();
        $none = ['answer_token' => null, 'answer_token_hash' => null];
        DB::table('projects')->where('id', $project->id)->update($none);
        $kari = Kari::factory()->create(['project_id' => $project->id, 'status' => KariStatus::Unasked]);
        $question = Question::factory()->create(['kari_id' => $kari->id, 'created_by' => $me->id]);

        $sent = $this->sendQuestion($me, $question)->assertOk()->json('data.answer_url');
        $this->assertSame([$question->id], $this->getAnswerForm(self::answerTokenIn($sent))->assertOk()->json('data.questions.*.id'));
        $this->getJson("/api/projects/{$project->id}")->assertJsonPath('data.answer_url', $sent);

        DB::table('projects')->where('id', $project->id)->update($none);
        $shown = $this->getJson("/api/projects/{$project->id}")->assertOk()->json('data.answer_url');
        $this->getAnswerForm(self::answerTokenIn($shown))->assertOk();
        $this->getJson("/api/projects/{$project->id}")->assertJsonPath('data.answer_url', $shown);
    }

    #[Test]
    public function 送るのを待つ間に作り直されたら_新しいリンクを返す(): void
    {
        [$me, $project] = $this->projectWithMember();
        $kari = Kari::factory()->create(['project_id' => $project->id, 'status' => KariStatus::Unasked]);
        $question = Question::factory()->create(['kari_id' => $kari->id, 'created_by' => $me->id]);
        // 質問を送った状態にする時に、別のリクエストが作り直した代わり
        Question::updated(fn () => Project::findOrFail($project->id)->renewAnswerLink());

        $url = $this->sendQuestion($me, $question)->assertOk()->json('data.answer_url');

        $this->assertSame($project->fresh()?->answerUrl(), $url);
        $this->assertNotSame($project->answerUrl(), $url);
    }

    /**
     * セッションは「前に開いた URL」を覚えるので、回答ページと 8-1 で使うと、リンクの文字が sessions の表に平文で残る
     */
    #[Test]
    public function 回答ページを開いても_リンクの文字はセッションに残らない(): void
    {
        $this->withoutVite();
        config(['session.driver' => 'database']);
        [, $token] = $this->sentQuestion();

        $this->get('/answer')->assertOk()->assertViewIs('app');
        $this->getJson('/api/answer', ['X-Answer-Token' => $token, 'Referer' => 'http://localhost:8080/'])->assertOk();
        // 前の形の URL と、「#」が %23 に変わった URL。文字は今も使えるので、開かれても残さない
        foreach (["/answer/{$token}", "/answer/{$token}/x", "/answer%23{$token}"] as $url) {
            $this->get($url)->assertNotFound()->assertViewIs('app');
        }
        foreach (["/api/answer/{$token}", "/api/answer/{$token}/questions/1"] as $url) {
            $this->getJson($url, ['Referer' => 'http://localhost:8080/'])->assertNotFound();
        }

        $this->assertSame(0, DB::table('sessions')->count());
    }

    /**
     * O3 #36：ログインなしで呼べるので、見る・答えるを合わせて、同じ IP から 1 分に 300 回まで
     */
    #[Test]
    public function 同じ_ip_から_1_分に_300_回を超えると_429_で_回答は残らない(): void
    {
        $this->freezeTime();
        [$question, $token] = $this->sentQuestion();
        // 無いリンクも数える（リンクの文字を当てようとする人を止めるため）
        foreach (range(1, 299) as $ignored) {
            $this->getAnswerForm('no-such-link')->assertNotFound();
        }

        $this->getAnswerForm($token)->assertOk();
        $this->getAnswerForm($token)->assertTooManyRequests()->assertHeader('Retry-After', '60');
        $this->postAnswer($token, $question->id, ['body' => '答え'])->assertTooManyRequests();
        $this->assertSame(0, Answer::count());

        // ほかの IP のお客様は止めない
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->getAnswerForm($token)->assertOk();

        // 1 分たてば、また答えられる
        $this->withServerVariables([]);
        $this->travel(61)->seconds();
        $this->postAnswer($token, $question->id, ['body' => '答え'])->assertCreated();
    }

    /**
     * 切り替えの前から開いていた画面が送ったとき。405 だと「通信環境を確認して」と出るので、404 にする
     */
    #[Test]
    public function 前の形の_api_に回答を送ると_404_で_回答は残らない(): void
    {
        [$question, $token] = $this->sentQuestion();

        $this->postJson("/api/answer/{$token}/questions/{$question->id}", ['body' => '答え'])->assertNotFound();

        $this->assertSame(0, Answer::count());
    }

    /**
     * @return array{User, Project}
     */
    private function projectWithMember(): array
    {
        $me = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $me->id]);
        $project->members()->attach($me);

        return [$me, $project];
    }

    /**
     * 送った質問と、そのプロジェクトのリンクの文字
     *
     * @param  array<string, mixed>  $attributes
     * @return array{Question, string}
     */
    private function sentQuestion(array $attributes = [], ?Project $project = null): array
    {
        $project ??= Project::factory()->create();
        $question = Question::factory()->create([
            'kari_id' => Kari::factory()->state(['project_id' => $project->id, 'status' => KariStatus::Asked]),
            'status' => QuestionStatus::Sent,
            'sent_at' => now(),
            'answer_token_expires_at' => AnswerLink::expiresAt(),
            ...$attributes,
        ]);

        return [$question, (string) $project->answer_token];
    }
}

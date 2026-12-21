<?php

namespace Tests\Feature\Api;

use App\Ai\GeneratedQuestion;
use App\Ai\QuestionGenerationInput;
use App\Ai\QuestionGenerator;
use App\Enums\AiRequestStatus;
use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Enums\QuestionStatus;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * QuestionController のロックの決まり（クラスの説明の「ロックは行の ID でかける」。PR #115 のコメントの 5・6）。
 * MySQL では、kari_id・question_id の条件でロックして読む・消す SQL が 1 行も当たらないと、行と行の間がロックされ（ギャップロック）、
 * 違う仮置き・違う下書きの頼みを同時に動かすと、どちらも INSERT で相手を待ってデッドロックになった（片方が 500）。
 * 選択肢を id in (…) でまとめて消すと、表の行が少ないときに MySQL が表を全部読み、ほかの質問の選択肢の行までロックして、
 * 送った質問への回答（8-2）とデッドロックになった（PR #138 のレビュー）。
 * テストの SQLite には行のロックが無く、FOR UPDATE も出さないので、ロックして読む SQL に印を付けて、出した SQL の形と順番で確かめる
 */
class QuestionLockTest extends TestCase
{
    use RefreshDatabase;

    /** ロックして読む SQL（lockForUpdate・sharedLock）に付ける印。SQLite はコメントを読み飛ばす */
    public const LOCK_MARK = '/* lock */';

    /** @var list<QueryExecuted> */
    private array $queries = [];

    /** @var list<int> 頼みの中でトランザクションを始めたときに、それまでに出した SQL の数（＝トランザクションの最初の SQL の位置） */
    private array $begins = [];

    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
        {
            protected function compileLock(Builder $query, $value)
            {
                return QuestionLockTest::LOCK_MARK;
            }
        });
        DB::listen(function (QueryExecuted $query) {
            $this->queries[] = $query;
        });
        Event::listen(TransactionBeginning::class, function () {
            $this->begins[] = count($this->queries);
        });
    }

    #[Test]
    public function まだ質問の無い仮置きに作るときは_質問をロックして読まず_選択肢を消す_sql_も出さない(): void
    {
        [$me, $kari] = $this->kariOf();
        $other = $this->kariOf($me)[1];
        $this->fakeAi();

        $generate = $this->queriesOf(fn () => $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate")
            ->assertCreated());
        $store = $this->queriesOf(fn () => $this->actingAs($me)->postJson("/api/karis/{$other->id}/questions", [
            'body' => '手で書いた質問',
            'options' => [['body' => '1'], ['body' => '2']],
        ])->assertCreated());

        foreach (['7-1' => $generate, '7-2' => $store] as $api => $queries) {
            // 印が付くことの確かめ（仮置きの行は ID でロックする）。これが無いと、下の 2 つは何も見ずに通ってしまう
            $this->assertNotSame([], $this->lockedReads($queries, 'karis'), "{$api} で仮置きの行をロックしていない");
            $this->assertSame([], $this->lockedReads($queries, 'questions'), "{$api} で questions をロックして読んだ");
            $this->assertSame([], $this->deletes($queries, 'question_options'), "{$api} で選択肢を消す SQL を出した");
        }
    }

    #[Test]
    public function 下書きがある仮置きでは_その質問の行だけを_id_でロックする(): void
    {
        [$me, $question] = $this->draftOf();

        $queries = $this->queriesOf(fn () => $this->actingAs($me)->postJson("/api/karis/{$question->kari_id}/questions", ['body' => 'もう 1 つ'])
            ->assertStatus(409));

        $locked = $this->lockedReads($queries, 'questions');
        $this->assertCount(1, $locked, implode("\n", $locked));
        $this->assertStringContainsString('"questions"."id" = ?', $locked[0]);
        $this->assertStringNotContainsString('kari_id', $locked[0]);
    }

    #[Test]
    public function 選択肢は_今あるものだけを_主キーで_1_行ずつ消し_無いときは消す_sql_を出さない(): void
    {
        [$me, $question] = $this->draftOf();
        $url = "/api/questions/{$question->id}";

        // 選択肢の無い下書きに入れる
        $first = $this->queriesOf(fn () => $this->actingAs($me)->patchJson($url, ['options' => [['body' => '1'], ['body' => '2']]])
            ->assertOk());
        $this->assertSame([], $this->deletes($first, 'question_options'));

        // 今ある 2 つを、主キーで 1 行ずつ消してから入れる（id in (…) でまとめて消さない。PR #138 のレビュー）
        $ids = $question->options()->pluck('id')->all();
        $second = $this->queriesOf(fn () => $this->actingAs($me)->patchJson($url, ['options' => [['body' => '新しい 1']]])
            ->assertOk()->assertJsonCount(1, 'data.options'));
        $this->assertSame(
            array_map(fn (int $id) => ['delete from "question_options" where "question_options"."id" = ?', [$id]], $ids),
            $this->deletesWithBindings($second, 'question_options'),
        );
        $this->assertSame(1, $question->options()->count());
    }

    #[Test]
    public function トランザクションの中では_最初に仮置きの行をロックする(): void
    {
        // ロックの前にロックせずに読むと、MySQL ではその時点の中身が見え続け、ロックを待つ間に前の頼みが入れた質問・選択肢を
        // 見落とす（下書きが 2 つ・選択肢が 4 つになる）。同時に動かさないと起きないので、ここでは SQL の順番で確かめる
        $this->fakeAi();
        [$me, $kari] = $this->kariOf();
        $other = $this->kariOf($me)[1];
        [$writer, $draft] = $this->draftOf();
        $url = "/api/questions/{$draft->id}";

        $this->assertKariLockedFirst('7-1', fn () => $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate")
            ->assertCreated());
        $this->assertKariLockedFirst('7-2', fn () => $this->actingAs($me)->postJson("/api/karis/{$other->id}/questions", ['body' => '手で書いた質問'])
            ->assertCreated());
        $this->assertKariLockedFirst('7-3', fn () => $this->actingAs($writer)->patchJson($url, ['options' => [['body' => '1']]])
            ->assertOk());
        $version = $this->actingAs($writer)->getJson($url)->json('data.draft_version');
        $this->assertKariLockedFirst('7-4', fn () => $this->actingAs($writer)->postJson("{$url}/send", ['draft_version' => $version])
            ->assertOk());
        $this->assertKariLockedFirst('7-6', fn () => $this->actingAs($writer)->postJson("{$url}/close")
            ->assertOk());
    }

    /**
     * 頼みの間に出した SQL
     *
     * @return list<QueryExecuted>
     */
    private function queriesOf(callable $request): array
    {
        $this->queries = [];
        $this->begins = [];
        $request();

        return $this->queries;
    }

    /**
     * 頼みの中のトランザクションごとに、最初の SQL が仮置きの行のロックか
     */
    private function assertKariLockedFirst(string $api, callable $request): void
    {
        $queries = $this->queriesOf($request);
        $this->assertNotSame([], $this->begins, "{$api} でトランザクションを始めていない");
        foreach ($this->begins as $at) {
            $first = isset($queries[$at]) ? $queries[$at]->sql : '（SQL なし）';
            $this->assertTrue(
                str_contains($first, ' from "karis" ') && str_contains($first, self::LOCK_MARK),
                "{$api} のトランザクションの最初の SQL が、仮置きの行のロックでない：{$first}",
            );
        }
    }

    /**
     * すぐに案を返す AI
     */
    private function fakeAi(): void
    {
        $this->app->instance(QuestionGenerator::class, new class implements QuestionGenerator
        {
            public function generate(QuestionGenerationInput $input, int $projectId): GeneratedQuestion
            {
                return new GeneratedQuestion(AiRequestStatus::Candidate, body: 'AI の案', options: ['はい', 'いいえ'], provider: 'fake');
            }
        });
    }

    /**
     * その表をロックして読んだ SQL
     *
     * @param  list<QueryExecuted>  $queries
     * @return list<string>
     */
    private function lockedReads(array $queries, string $table): array
    {
        return $this->sqlOf($queries, fn (string $sql) => str_contains($sql, " from \"{$table}\" ") && str_contains($sql, self::LOCK_MARK));
    }

    /**
     * その表を消す SQL
     *
     * @param  list<QueryExecuted>  $queries
     * @return list<string>
     */
    private function deletes(array $queries, string $table): array
    {
        return $this->sqlOf($queries, fn (string $sql) => str_starts_with($sql, "delete from \"{$table}\""));
    }

    /**
     * その表を消す SQL と、その値（SQL 1 つずつ）
     *
     * @param  list<QueryExecuted>  $queries
     * @return list<array{string, array<mixed>}>
     */
    private function deletesWithBindings(array $queries, string $table): array
    {
        $deletes = array_filter($queries, fn (QueryExecuted $q) => str_starts_with($q->sql, "delete from \"{$table}\""));

        return array_values(array_map(fn (QueryExecuted $q) => [$q->sql, $q->bindings], $deletes));
    }

    /**
     * @param  list<QueryExecuted>  $queries
     * @param  callable(string): bool  $match
     * @return list<string>
     */
    private function sqlOf(array $queries, callable $match): array
    {
        return array_values(array_filter(array_map(fn (QueryExecuted $q) => $q->sql, $queries), $match));
    }

    /**
     * メンバーの人と、そのプロジェクトの未質問の仮置き
     *
     * @return array{User, Kari}
     */
    private function kariOf(?User $me = null): array
    {
        $me ??= User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($me);
        $import = Import::factory()->create(['project_id' => $project->id]);
        $kari = Kari::factory()->create(['project_id' => $project->id, 'first_import_id' => $import->id, 'status' => KariStatus::Unasked]);
        // 場所が 1 つに決まらないと、AI を呼ばずに invalid_input になる（QuestionGenerationInputTest）
        KariLocation::factory()->create(['kari_id' => $kari->id, 'import_id' => $import->id]);
        $kari->statusHistories()->create(['to_status' => $kari->status, 'cause' => KariStatusCause::Import]);

        return [$me, $kari];
    }

    /**
     * 選択肢の無い下書き
     *
     * @return array{User, Question}
     */
    private function draftOf(): array
    {
        [$me, $kari] = $this->kariOf();
        $question = Question::factory()->create([
            'kari_id' => $kari->id,
            'status' => QuestionStatus::Draft,
            'created_by' => $me->id,
            'body' => '送る文',
        ]);

        return [$me, $question];
    }
}

<?php

namespace Tests\Feature\Api;

use App\Ai\DailyAiLimit;
use App\Ai\QuestionDraftReply;
use App\Ai\QuestionDraftTransport;
use App\Ai\QuestionGenerator;
use App\Ai\ValidatedQuestionGenerator;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use JsonException;
use Tests\TestCase;

/**
 * AI の 1 日の上限（O3 #36）。1 人がプロジェクトを増やしても、全員の分を使い切れないこと
 */
class AiDailyLimitTest extends TestCase
{
    use RefreshDatabase;

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai' => [
            'provider' => 'groq', 'model' => 'openai/gpt-oss-120b', 'api_key' => 'test-key', 'timeout_seconds' => 30,
            'monthly_limit' => 100, 'daily_limit_per_user' => 2, 'daily_limit' => 3,
        ]]);
        Http::preventStrayRequests();
        Http::fake(function () {
            $this->sent++;

            return Http::response(['choices' => [['message' => [
                'content' => '{"draft_question":"何分刻みにしますか？","suggested_options":[],"warnings":[]}',
            ]]]]);
        });
    }

    public function test_プロジェクトを分けても_利用者ごとの上限で止まり_ほかの人は使える(): void
    {
        [$alice, $bob] = User::factory()->count(2)->create()->all();

        $this->ask($bob)->assertCreated();
        $this->ask($bob)->assertCreated();
        $this->ask($bob)->assertStatus(503)->assertJsonPath('ai_status', 'budget_exceeded');
        self::assertSame(2, $this->sent);

        $this->ask($alice)->assertCreated();
        self::assertSame(3, $this->sent);
    }

    public function test_利用者を分けても_全体の上限で止まる(): void
    {
        [$alice, $bob, $carol] = User::factory()->count(3)->create()->all();
        $this->ask($alice)->assertCreated();
        $this->ask($alice)->assertCreated();
        $this->ask($bob)->assertCreated();

        $this->ask($carol)->assertStatus(503)->assertJsonPath('ai_status', 'budget_exceeded');
        self::assertSame(3, $this->sent);
    }

    public function test_日本時間の_0_時を過ぎると_また使える(): void
    {
        $bob = User::factory()->create();
        $this->travelTo(now('Asia/Tokyo')->setDate(2026, 12, 25)->setTime(23, 59));
        $this->ask($bob)->assertCreated();
        $this->ask($bob)->assertCreated();
        $this->ask($bob)->assertStatus(503);

        $this->travelTo(now('Asia/Tokyo')->setDate(2026, 12, 26)->setTime(0, 0));
        $this->ask($bob)->assertCreated();
    }

    public function test_返事を待っている間に来た頼みも_1_日の上限に数える(): void
    {
        config(['ai.daily_limit_per_user' => 1]);
        $bob = User::factory()->create();
        $second = null;
        $this->bindTransport($bob, function () use (&$second, $bob): void {
            $second ??= $this->ask($bob);
        });

        $this->ask($bob)->assertCreated();
        $second?->assertStatus(503)->assertJsonPath('ai_status', 'budget_exceeded');
        self::assertNotNull($second);
    }

    public function test_送らずに終わった分は_1_日の上限に数えない(): void
    {
        config(['ai.daily_limit_per_user' => 1, 'ai.daily_limit' => 1]);
        $bob = User::factory()->create();
        $this->bindTransport($bob, function (): void {
            if ($this->sent++ === 0) {
                throw new JsonException('送る前に止まった');
            }
        });

        $this->ask($bob)->assertStatus(503)->assertJsonPath('ai_status', 'invalid_input');
        $this->ask($bob)->assertCreated();
        $this->ask($bob)->assertStatus(503)->assertJsonPath('ai_status', 'budget_exceeded');
    }

    public function test_1_日の上限で断った分は_月の回数を減らさない(): void
    {
        config(['ai.monthly_limit' => 2, 'ai.daily_limit_per_user' => 1]);
        $bob = User::factory()->create();
        $project = Project::factory()->create();
        $this->ask($bob, $project)->assertCreated();
        $this->ask($bob, $project)->assertStatus(503);
        $this->ask($bob, $project)->assertStatus(503);

        $this->ask(User::factory()->create(), $project)->assertCreated();
    }

    public function test_全体の上限で断った分は_利用者の回数を減らさない(): void
    {
        self::assertTrue((new DailyAiLimit(1, 1, 1))->reserve());
        self::assertFalse((new DailyAiLimit(2, 1, 1))->reserve());
        self::assertTrue((new DailyAiLimit(2, 1, 2))->reserve());
        self::assertFalse((new DailyAiLimit(3, 0, 9))->reserve());
    }

    /** 質問がまだ無い、新しい仮置きで 1 回頼む。プロジェクトを渡さなければ、新しく作る */
    private function ask(User $user, ?Project $project = null): TestResponse
    {
        $project ??= Project::factory()->create();
        $project->members()->syncWithoutDetaching([$user->id]);
        $import = Import::factory()->create(['project_id' => $project->id]);
        $kari = Kari::factory()->create(['project_id' => $project->id, 'first_import_id' => $import->id, 'description' => '予約間隔を確かめる']);
        KariLocation::factory()->create(['kari_id' => $kari->id, 'import_id' => $import->id, 'snippet' => '$minutes = 15;']);

        return $this->actingAs($user)->postJson("/api/karis/{$kari->id}/questions/generate");
    }

    /** @param  callable(): void  $onRequest  AI に送るときに動かす処理 */
    private function bindTransport(User $user, callable $onRequest): void
    {
        $transport = new class($onRequest) implements QuestionDraftTransport
        {
            /** @param  callable(): void  $onRequest */
            public function __construct(private $onRequest) {}

            public function request(array $input): QuestionDraftReply
            {
                ($this->onRequest)();

                return new QuestionDraftReply('{"draft_question":"質問","suggested_options":[],"warnings":[]}');
            }
        };
        $this->instance(QuestionGenerator::class, new ValidatedQuestionGenerator(
            $transport, 100, 'fake', 'test-model', 'v1',
            dailyLimit: new DailyAiLimit($user->id, (int) config('ai.daily_limit_per_user'), (int) config('ai.daily_limit')),
        ));
    }
}

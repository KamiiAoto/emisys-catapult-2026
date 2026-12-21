<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Ai\GroqQuestionDraftTransport;
use App\Ai\NotConfiguredQuestionGenerator;
use App\Ai\QuestionDraftReply;
use App\Ai\QuestionDraftTransport;
use App\Ai\QuestionGenerator;
use App\Ai\QuestionPromptBuilder;
use App\Ai\ValidatedQuestionGenerator;
use App\Enums\AiRequestStatus;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A1 #178：Groq につなぐ部分と、AI の返事の検証。本物の API は呼ばない（Http::fake）
 */
final class A1GroqQuestionGeneratorTest extends TestCase
{
    use RefreshDatabase;

    private const VALID = '{"draft_question":"何分刻みにしますか？","suggested_options":[{"label":"15分刻み","value":"15","kind":"suggested"}],"warnings":[]}';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_ai_の設定が足りなければ外へ送らず_not_configured(): void
    {
        foreach ([
            ['provider' => '', 'model' => 'openai/gpt-oss-120b', 'api_key' => 'test-key'],
            ['provider' => 'groq', 'model' => '', 'api_key' => 'test-key'],
            ['provider' => 'groq', 'model' => 'openai/gpt-oss-120b', 'api_key' => ' '],
            ['provider' => 'gemini', 'model' => 'gemini', 'api_key' => 'test-key'],
        ] as $config) {
            config(['ai' => [...$config, 'timeout_seconds' => 30, 'monthly_limit' => 100]]);
            self::assertInstanceOf(NotConfiguredQuestionGenerator::class, app(QuestionGenerator::class));
        }

        [$user, $kari] = $this->fixture();
        $this->actingAs($user)->postJson($this->url($kari))
            ->assertStatus(503)->assertJsonPath('ai_status', 'not_configured');
        Http::assertNothingSent();
    }

    public function test_groq_に説明と_1_行だけを送り_案とトークン数を残す(): void
    {
        $this->configureGroq();
        Http::fake([GroqQuestionDraftTransport::ENDPOINT => Http::response($this->groqBody(self::VALID, 120, 45))]);
        [$user, $kari] = $this->fixture();

        $this->actingAs($user)->postJson($this->url($kari))->assertCreated()
            ->assertJsonPath('data.body', '何分刻みにしますか？')
            ->assertJsonPath('data.options.0.body', '15分刻み');

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            $user = json_decode((string) $request['messages'][1]['content'], true);

            return $request->url() === GroqQuestionDraftTransport::ENDPOINT
                && $request->hasHeader('Authorization', 'Bearer test-key')
                && $request['model'] === 'openai/gpt-oss-120b'
                && $request['response_format']['type'] === 'json_schema'
                && $request['response_format']['json_schema']['strict'] === true
                && array_keys($user) === ['description', 'snippet']
                && $user === ['description' => '予約間隔を確かめる', 'snippet' => '$minutes = 15;']
                && ! str_contains($request->body(), 'internal reason')
                && ! str_contains($request->body(), 'InternalOnly.php');
        });

        $record = $kari->aiRequests()->sole();
        self::assertSame(AiRequestStatus::Candidate, $record->status);
        self::assertSame('groq', $record->provider);
        self::assertSame('openai/gpt-oss-120b', $record->model);
        self::assertSame(QuestionPromptBuilder::PROMPT_VERSION, $record->prompt_version);
        self::assertSame(120, $record->input_tokens);
        self::assertSame(45, $record->output_tokens);
        self::assertStringNotContainsString('test-key', (string) json_encode($record->response));
    }

    public function test_groq_が失敗や時間切れなら下書きを作らない(): void
    {
        $this->configureGroq();
        [$user, $kari] = $this->fixture();

        Http::fake([GroqQuestionDraftTransport::ENDPOINT => Http::sequence()
            ->push(['error' => ['message' => 'rate limited']], 429)
            ->push(['error' => ['message' => 'boom']], 500)
            ->push(['choices' => []])
            ->pushFailedConnection('cURL error 28: Operation timed out after 30000 milliseconds')
            ->pushFailedConnection()]);

        foreach (['provider_error', 'provider_error', 'provider_error', 'timeout', 'provider_error'] as $status) {
            $this->actingAs($user)->postJson($this->url($kari))
                ->assertStatus(503)->assertJsonPath('ai_status', $status);
        }

        self::assertSame(0, $kari->questions()->count());
        self::assertSame(5, $kari->aiRequests()->count());
        self::assertSame(0, $kari->aiRequests()->whereNotNull('response')->count());
    }

    /**
     * 担当D の構造拒否ケース（tests/Fixtures/ai/u_cases_regression.json の STRUCT-01〜07）
     *
     * @return iterable<string, array{string}>
     */
    public static function structuralRejections(): iterable
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/ai/u_cases_regression.json'), true);
        foreach ($fixture['structural_rejection_cases'] as $case) {
            yield $case['id'] => [self::materialize($case)];
        }
    }

    #[DataProvider('structuralRejections')]
    public function test_構造の崩れた返事は_invalid_output_にして前の下書きを変えない(string $raw): void
    {
        [$user, $kari] = $this->fixture();
        $fake = $this->bindFake(self::VALID);
        $first = $this->actingAs($user)->postJson($this->url($kari))->assertCreated();
        $question = $kari->questions()->sole();
        $options = $question->options()->get()->toArray();

        $fake->replies = [new QuestionDraftReply($raw, 300, 900)];
        $this->postJson($this->url($kari), ['draft_version' => $first->json('data.draft_version')])
            ->assertStatus(503)->assertJsonPath('ai_status', 'invalid_output');

        $fresh = $question->fresh();
        self::assertSame($question->body, $fresh->body);
        self::assertSame($question->ai_request_id, $fresh->ai_request_id);
        self::assertSame($options, $question->options()->get()->toArray());
        // 使えなかった返事でも、トークン数は残す
        $record = $kari->aiRequests()->latest('id')->first();
        self::assertSame(AiRequestStatus::InvalidOutput, $record?->status);
        self::assertSame(900, $record->output_tokens);
        self::assertNull($record->response);
    }

    public function test_上限ちょうどの返事は使え_1_mib_を超える返事は読まずに捨てる(): void
    {
        [$user, $kari] = $this->fixture();
        $edge = json_encode([
            'draft_question' => str_repeat('あ', 10000),
            'suggested_options' => array_map(
                fn (int $i) => ['label' => str_repeat('い', 1000), 'value' => 'v'.$i, 'kind' => 'suggested'],
                range(1, 26),
            ),
            'warnings' => [],
        ], JSON_THROW_ON_ERROR);
        $fake = $this->bindFake($edge);
        $first = $this->actingAs($user)->postJson($this->url($kari))->assertCreated()
            ->assertJsonCount(26, 'data.options');

        $tooLarge = '{"draft_question":"質問","suggested_options":[],"warnings":["'.str_repeat('a', ValidatedQuestionGenerator::MAX_RAW_BYTES).'"]}';
        $fake->replies = [new QuestionDraftReply($tooLarge)];
        $this->postJson($this->url($kari), ['draft_version' => $first->json('data.draft_version')])
            ->assertStatus(503)->assertJsonPath('ai_status', 'invalid_output');
    }

    /** @param  array<string, mixed>  $case */
    private static function materialize(array $case): string
    {
        $payload = match ($case['id']) {
            'STRUCT-01' => null,
            'STRUCT-03' => [
                'draft_question' => '質問',
                'suggested_options' => array_map(
                    fn (int $i) => ['label' => '案'.$i, 'value' => 'v'.$i, 'kind' => 'suggested'],
                    range(1, (int) $case['options_count']),
                ),
                'warnings' => [],
            ],
            'STRUCT-06' => ['draft_question' => str_repeat('あ', (int) $case['question_length']), 'suggested_options' => [], 'warnings' => []],
            'STRUCT-07' => [
                'draft_question' => '質問',
                'suggested_options' => [['label' => str_repeat('あ', (int) $case['option_length']), 'value' => 'v1', 'kind' => 'suggested']],
                'warnings' => [],
            ],
            default => $case['payload'],
        };

        return $payload === null ? (string) $case['raw_inner'] : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function configureGroq(): void
    {
        config(['ai' => [
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
            'api_key' => 'test-key',
            'timeout_seconds' => 30,
            'monthly_limit' => 100,
        ]]);
    }

    /** @return array<string, mixed> */
    private function groqBody(string $content, int $promptTokens, int $completionTokens): array
    {
        return [
            'id' => 'chatcmpl-test',
            'object' => 'chat.completion',
            'model' => 'openai/gpt-oss-120b',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => $promptTokens, 'completion_tokens' => $completionTokens, 'total_tokens' => $promptTokens + $completionTokens],
        ];
    }

    /** @return array{User, Kari} */
    private function fixture(): array
    {
        $user = User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($user);
        $import = Import::factory()->create(['project_id' => $project->id]);
        $kari = Kari::factory()->create([
            'project_id' => $project->id,
            'first_import_id' => $import->id,
            'description' => '予約間隔を確かめる',
            'reason' => 'internal reason',
        ]);
        KariLocation::factory()->create([
            'kari_id' => $kari->id,
            'import_id' => $import->id,
            'file_path' => 'app/InternalOnly.php',
            'snippet' => '$minutes = 15;',
        ]);

        return [$user, $kari];
    }

    private function bindFake(string $first): QueuedDraftTransport
    {
        $fake = new QueuedDraftTransport([new QuestionDraftReply($first)]);
        $this->instance(QuestionGenerator::class, new ValidatedQuestionGenerator($fake, 100, 'fake', 'test-model', 'fixture-v1'));

        return $fake;
    }

    private function url(Kari $kari): string
    {
        return "/api/karis/{$kari->id}/questions/generate";
    }
}

final class QueuedDraftTransport implements QuestionDraftTransport
{
    /** @param  list<QuestionDraftReply>  $replies */
    public function __construct(public array $replies) {}

    public function request(array $input): QuestionDraftReply
    {
        return array_shift($this->replies) ?? throw new \RuntimeException('no more fake replies');
    }
}

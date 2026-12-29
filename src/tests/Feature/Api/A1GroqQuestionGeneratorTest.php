<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Ai\GroqQuestionDraftTransport;
use App\Ai\NotConfiguredQuestionGenerator;
use App\Ai\QuestionDraftOversized;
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
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A1 #178：Groq につなぐ部分と、AI の返事の検証。本物の API は呼ばない（Http::fake）
 */
final class A1GroqQuestionGeneratorTest extends TestCase
{
    use RefreshDatabase;

    /** AI に返させる形（S0）。返事の検証（ValidatedQuestionGenerator）と同じキー・型・kind */
    private const OUTPUT_SCHEMA = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['draft_question', 'suggested_options', 'warnings'],
        'properties' => [
            'draft_question' => ['type' => 'string'],
            'suggested_options' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['label', 'value', 'kind'],
                    'properties' => [
                        'label' => ['type' => 'string'],
                        'value' => ['type' => 'string'],
                        'kind' => ['type' => 'string', 'enum' => ['suggested']],
                    ],
                ],
            ],
            'warnings' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
    ];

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

    public function test_メンバーでなければ_403_で_ai_を呼ばない(): void
    {
        $this->configureGroq();
        Http::fake();
        [, $kari] = $this->fixture();

        $this->actingAs(User::factory()->create())->postJson($this->url($kari))->assertForbidden();
        Http::assertNothingSent();
        self::assertSame(0, $kari->aiRequests()->count());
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
            $data = $request->data();

            // 本文の一番外は決まった項目だけ（docs/ai.md 2.3：本文・メタデータに送らない）
            return array_keys($data) === ['model', 'messages', 'max_completion_tokens', 'response_format', 'reasoning_effort']
                // 定数と比べると、定数を変えたときに一緒に変わって気づけないので、値をじかに書く
                && $data['max_completion_tokens'] === 2048
                && $data['reasoning_effort'] === 'low'
                && array_column($data['messages'], 'role') === ['system', 'user']
                && $data['messages'][0]['content'] === QuestionPromptBuilder::SYSTEM_INSTRUCTION
                && $data['response_format']['json_schema']['name'] === 'c5_question'
                && $data['response_format']['json_schema']['schema'] === self::OUTPUT_SCHEMA
                && $request->url() === GroqQuestionDraftTransport::ENDPOINT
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

    /**
     * プロンプトの文を変えたら PROMPT_VERSION を上げ、ここの 2 つを一緒に直す。
     * ai_requests.prompt_version から、どの文で作った案かを後で辿れるように（空にした・こっそり変えたときも、ここで落ちる）
     */
    public function test_プロンプトの文と版は組で決まっている(): void
    {
        self::assertSame(
            ['a1-qgen-v1.0', 'd97b4c4177666888f2b80069394899d621e16e6567b988964aba95169155a59a'],
            [QuestionPromptBuilder::PROMPT_VERSION, hash('sha256', QuestionPromptBuilder::SYSTEM_INSTRUCTION)],
        );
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

    public function test_groq_のエラーの番号をログに残し_キーは残さない(): void
    {
        $this->configureGroq();
        config(['ai.api_key' => 'gsk_SECRET_KEY_194']);
        [$user, $kari] = $this->fixture();
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logs): void {
            $logs[] = $event;
        });

        // 本文にキーが返ってきても、ログには残さない
        Http::fake([GroqQuestionDraftTransport::ENDPOINT => Http::sequence()
            ->push(['error' => ['message' => 'Invalid API Key gsk_SECRET_KEY_194']], 401)
            ->push(['error' => ['message' => 'model not found']], 404)
            ->push(['error' => ['message' => 'rate limited']], 429)
            ->pushFailedConnection()]);

        foreach ([401, 404, 429, null] as $code) {
            $this->actingAs($user)->postJson($this->url($kari))
                ->assertStatus(503)->assertJsonPath('ai_status', 'provider_error');
        }

        self::assertCount(4, $logs);
        foreach ([401, 404, 429, null] as $i => $code) {
            self::assertSame('warning', $logs[$i]->level);
            self::assertSame(['provider' => 'groq', 'model' => 'openai/gpt-oss-120b', 'project_id' => $kari->project_id],
                array_diff_key($logs[$i]->context, ['reason' => true]));
            self::assertSame($code === null ? 'AI の API とのやり取りに失敗しました' : 'AI の API がエラーを返しました（HTTP '.$code.'）',
                $logs[$i]->context['reason']);
        }
        self::assertStringNotContainsString('gsk_SECRET', json_encode(array_map(
            fn (MessageLogged $log): array => [$log->message, $log->context], $logs), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function test_エラーの返事の本文が途中で切れても_500_にせず_provider_error_を残す(): void
    {
        $this->configureGroq();
        [$user, $kari] = $this->fixture();
        // Guzzle は、ヘッダの後で切れたエラーの返事を、返事つきの例外で返す（Laravel は RequestException にする）
        Http::fake([GroqQuestionDraftTransport::ENDPOINT => fn (Request $request) => Create::rejectionFor(new ResponseTransferException(
            'cURL error 18: transfer closed with 991 bytes remaining to read',
            $request->toPsrRequest(),
            new PsrResponse(502, ['Content-Type' => 'application/json'], '{"error":'),
        ))]);

        $this->actingAs($user)->postJson($this->url($kari))
            ->assertStatus(503)->assertJsonPath('ai_status', 'provider_error');
        self::assertSame(AiRequestStatus::ProviderError, $kari->aiRequests()->sole()->status);
    }

    public function test_キーに改行が混ざっていたら_未設定として扱いキーを出さない(): void
    {
        $this->configureGroq();
        config(['ai.api_key' => "gsk_SECRET\nSECRET"]);
        Http::fake();
        [$user, $kari] = $this->fixture();

        $response = $this->actingAs($user)->postJson($this->url($kari))
            ->assertStatus(503)->assertJsonPath('ai_status', 'not_configured');
        self::assertStringNotContainsString('gsk_', (string) $response->getContent());
        Http::assertNothingSent();
    }

    public function test_出力の枠を使い切って本文が空なら_invalid_output_でトークン数は残す(): void
    {
        $this->configureGroq();
        $body = $this->groqBody('', 1177, 1000);
        $body['choices'][0]['message']['content'] = null;
        $body['choices'][0]['finish_reason'] = 'length';
        Http::fake([GroqQuestionDraftTransport::ENDPOINT => Http::response($body)]);
        [$user, $kari] = $this->fixture();

        $this->actingAs($user)->postJson($this->url($kari))
            ->assertStatus(503)->assertJsonPath('ai_status', 'invalid_output');
        self::assertSame(1000, $kari->aiRequests()->sole()->output_tokens);
    }

    public function test_返事を待っている間に来た頼みも_月の上限に数える(): void
    {
        $this->configureGroq();
        config(['ai.monthly_limit' => 1]);
        [$user, $kari] = $this->fixture();
        $other = Kari::factory()->create(['project_id' => $kari->project_id, 'first_import_id' => $kari->first_import_id, 'description' => '締め時刻を確かめる']);
        KariLocation::factory()->create(['kari_id' => $other->id, 'import_id' => $kari->first_import_id, 'snippet' => '$close = 18;']);

        $calls = 0;
        $second = null;
        Http::fake(function () use (&$calls, &$second, $user, $other) {
            $calls++;
            if ($calls === 1) {
                // 1 つ目が Groq の返事を待っている間に、同じプロジェクトの 2 つ目が来る
                $second = $this->actingAs($user)->postJson($this->url($other));
            }

            return Http::response($this->groqBody(self::VALID, 1, 1));
        });

        $this->actingAs($user)->postJson($this->url($kari))->assertCreated();
        self::assertSame(1, $calls);
        $second?->assertStatus(503)->assertJsonPath('ai_status', 'budget_exceeded');
    }

    /** @return iterable<string, array{string}> */
    public static function invisibleOnly(): iterable
    {
        foreach (['U+200B' => "\u{200B}", 'U+FEFF' => "\u{FEFF}", 'U+2060' => "\u{2060}", 'U+3164' => "\u{3164}", 'U+00AD' => "\u{00AD}", 'U+0000' => "\u{0000}", 'U+200E' => "\u{200E}", 'U+2800' => "\u{2800}"] as $name => $c) {
            yield "draft_question $name" => [json_encode(['draft_question' => $c.$c, 'suggested_options' => [], 'warnings' => []], JSON_THROW_ON_ERROR)];
            yield "label $name" => [json_encode(['draft_question' => '質問', 'suggested_options' => [['label' => $c, 'value' => 'v', 'kind' => 'suggested']], 'warnings' => []], JSON_THROW_ON_ERROR)];
            yield "value $name" => [json_encode(['draft_question' => '質問', 'suggested_options' => [['label' => 'L', 'value' => $c, 'kind' => 'suggested']], 'warnings' => []], JSON_THROW_ON_ERROR)];
            yield "warning $name" => [json_encode(['draft_question' => '質問', 'suggested_options' => [], 'warnings' => [$c]], JSON_THROW_ON_ERROR)];
        }
    }

    /**
     * 7-2 で手で書いたときに空とみなされる文は、AI の案でも使わない
     */
    #[DataProvider('invisibleOnly')]
    public function test_見えない文字だけの返事は_invalid_output(string $raw): void
    {
        [$user, $kari] = $this->fixture();
        $this->bindFake($raw);
        $this->actingAs($user)->postJson($this->url($kari))
            ->assertStatus(503)->assertJsonPath('ai_status', 'invalid_output');
        self::assertSame(0, $kari->questions()->count());
    }

    /** @return iterable<string, array{string, int}> */
    public static function duplicateKeys(): iterable
    {
        yield '一番外のキーが重なる' => ['{"draft_question":"捨てられる","draft_question":"何分刻みにしますか？","suggested_options":[],"warnings":[]}', 503];
        yield '選択肢のキーが重なる' => ['{"draft_question":"質問","suggested_options":[{"label":"a","value":"v","kind":"other","kind":"suggested"}],"warnings":[]}', 503];
        yield 'エスケープした書き方で重なる' => ['{"draft_question":"質問","draft_\u0071uestion":"質問","suggested_options":[],"warnings":[]}', 503];
        yield '別の選択肢なら同じキーでよい' => ['{"draft_question":"\"label\": と書く","suggested_options":[{"label":"a","value":"1","kind":"suggested"},{"label":"b","value":"2","kind":"suggested"}],"warnings":["{\"x\":1,\"x\":2}"]}', 201];
    }

    #[DataProvider('duplicateKeys')]
    public function test_キーが重なった返事は_invalid_output(string $raw, int $status): void
    {
        [$user, $kari] = $this->fixture();
        $this->bindFake($raw);
        $this->actingAs($user)->postJson($this->url($kari))->assertStatus($status);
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

        // 通信の途中で大きすぎると分かって切ったとき（GroqQuestionDraftTransport の progress）
        $this->instance(QuestionGenerator::class, new ValidatedQuestionGenerator(new class implements QuestionDraftTransport
        {
            public function request(array $input): QuestionDraftReply
            {
                throw new QuestionDraftOversized('too large');
            }
        }, 100, 'fake', 'test-model', 'fixture-v1'));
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
            'daily_limit_per_user' => 20,
            'daily_limit' => 90,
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

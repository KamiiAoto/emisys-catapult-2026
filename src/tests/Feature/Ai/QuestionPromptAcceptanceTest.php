<?php

namespace Tests\Feature\Ai;

use App\Ai\GeneratedQuestion;
use App\Ai\QuestionGenerator;
use App\Ai\QuestionPromptBuilder;
use App\Enums\AiRequestStatus;
use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Enums\QuestionStatus;
use App\Models\Import;
use App\Models\Kari;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsApiExample;
use Tests\TestCase;

/**
 * A1 #179：C4 サンプル Q-001 の Fake 受入確認と、担当A（#178）向け流用パターンの結合試験。
 *
 * - Http::preventStrayRequests() により外部 API 通信は完全に遮断する
 * - 人工応答を使った Fake 試験であり、実モデルによる生成品質の確認ではない
 */
class QuestionPromptAcceptanceTest extends TestCase
{
    use AssertsApiExample;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    #[Test]
    public function c4_q001_の人工応答を_fake_生成器経由で_7_1_に通せる(): void
    {
        $fixture = $this->loadQ001Fixture();
        [$me, $kari] = $this->q001Kari($fixture);
        /** @var array{draft_question: string, suggested_options: list<array{label: string, value: string, kind: string}>, warnings: list<string>} $acceptable */
        $acceptable = $fixture['artificial_acceptable_example']['payload'];

        // 担当D の候補コードは Fake 生成器と組み合わせて検証する（#[Bind] や Controller は変更しない）
        $builder = new QuestionPromptBuilder;

        // #134 未統合（origin/develop 1c48839 時点）のため、現行 generate(Kari $kari) 契約に依存する。
        // #134 統合時の移行対象 (1/2): generate(QuestionGenerationInput $input) に切り替え、
        // $input->description / $input->snippet を直接 $this->builder->build(...) へ渡す（Kari 再読取りを除去）。
        $fake = new class($builder, $acceptable) implements QuestionGenerator
        {
            public string $capturedPayload = '';

            /**
             * @param  array{draft_question: string, suggested_options: list<array{label: string, value: string, kind: string}>, warnings: list<string>}  $acceptable
             */
            public function __construct(
                private QuestionPromptBuilder $builder,
                private array $acceptable,
            ) {}

            public function generate(Kari $kari): GeneratedQuestion
            {
                $snippet = (string) ($kari->locations()->first()->snippet ?? '');
                $prompt = $this->builder->build((string) ($kari->description ?? ''), $snippet);
                $this->capturedPayload = $prompt->userPayloadJson;

                return new GeneratedQuestion(
                    status: AiRequestStatus::Candidate,
                    body: $this->acceptable['draft_question'],
                    options: array_map(fn (array $o) => $o['label'], $this->acceptable['suggested_options']),
                    warnings: $this->acceptable['warnings'],
                    provider: 'fake',
                    model: 'fake-c4-fixture',
                    promptVersion: $prompt->version,
                    inputTokens: 120,
                    outputTokens: 60,
                    response: $this->acceptable,
                );
            }
        };
        $this->app->instance(QuestionGenerator::class, $fake);

        $response = $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate");

        $response->assertCreated()
            ->assertJsonPath('data.kari.code', 'Q-001')
            ->assertJsonPath('data.ai_body', $acceptable['draft_question'])
            ->assertJsonPath('data.body', $acceptable['draft_question'])
            ->assertJsonPath('data.options.0.label', 'A')
            ->assertJsonPath('data.options.0.body', $acceptable['suggested_options'][0]['label'])
            ->assertJsonPath('data.options.1.label', 'B')
            ->assertJsonPath('data.options.2.label', 'C')
            ->assertJsonPath('data.ai_warnings', $acceptable['warnings'])
            ->assertJsonPath('data.ai_stale', false);
        $this->assertMatchesApiExample('questions/show-draft', $response);

        // 外部送信対象 JSON に Q-001 / ファイル名 / ハッシュ等の非送信項目が混ざらない
        /** @var array<string, mixed> $sent */
        $sent = json_decode($fake->capturedPayload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['description', 'snippet'], array_keys($sent));
        $this->assertSame($fixture['input']['description'], $sent['description']);
        $this->assertSame($fixture['input']['snippet'], $sent['snippet']);

        $aiRequest = $kari->aiRequests()->sole();
        $this->assertSame(AiRequestStatus::Candidate, $aiRequest->status);
        $this->assertSame(QuestionPromptBuilder::PROMPT_VERSION, $aiRequest->prompt_version);
        $this->assertSame('fake', $aiRequest->provider);
    }

    #[Test]
    public function 再生成で_invalid_output_になったときは既存下書きと_ai_request_id_を保持する(): void
    {
        $fixture = $this->loadQ001Fixture();
        [$me, $kari] = $this->q001Kari($fixture);
        $draft = Question::factory()->create([
            'kari_id' => $kari->id,
            'created_by' => $me->id,
            'status' => QuestionStatus::Draft,
            'body' => '既存の手書き質問',
        ]);
        $draftVersion = $this->actingAs($me)->getJson("/api/questions/{$draft->id}")->json('data.draft_version');

        // #134 未統合（origin/develop 1c48839 時点）のため、現行 generate(Kari $kari) 契約に依存する。
        // #134 統合時の移行対象 (2/2): シグネチャのみ generate(QuestionGenerationInput $input) に切り替える。
        $this->app->instance(QuestionGenerator::class, new class implements QuestionGenerator
        {
            public function generate(Kari $kari): GeneratedQuestion
            {
                return new GeneratedQuestion(
                    status: AiRequestStatus::InvalidOutput,
                    provider: 'fake',
                    promptVersion: QuestionPromptBuilder::PROMPT_VERSION,
                );
            }
        });

        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate", ['draft_version' => $draftVersion])
            ->assertStatus(503)
            ->assertJsonPath('ai_status', 'invalid_output');

        $draft->refresh();
        $this->assertSame('既存の手書き質問', $draft->body);
        $this->assertNull($draft->ai_request_id);
    }

    #[Test]
    public function 担当a_向けの_http_fake_配線例で送信境界が保たれる(): void
    {
        $fixture = $this->loadQ001Fixture();
        $prompt = (new QuestionPromptBuilder)->build($fixture['input']['description'], $fixture['input']['snippet']);
        $innerJson = json_encode($fixture['artificial_acceptable_example']['payload'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        Http::fake([
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [[
                    'finish_reason' => 'stop',
                    'message' => ['content' => $innerJson],
                ]],
                'usage' => ['prompt_tokens' => 111, 'completion_tokens' => 55],
            ], 200),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => $innerJson]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 110, 'candidatesTokenCount' => 54],
            ], 200),
        ]);

        // Groq / OpenAI 互換リクエスト例（キーはテスト用ダミー）
        $groqResponse = Http::withToken('test-dummy-key')
            ->post('https://api.groq.com/openai/v1/chat/completions', $prompt->toChatCompletionsPayload('openai/gpt-oss-120b'));
        $this->assertTrue($groqResponse->successful());

        // Gemini generateContent リクエスト例（キーはヘッダでテスト用ダミー）
        $geminiResponse = Http::withHeaders(['x-goog-api-key' => 'test-dummy-key'])
            ->post('https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent', $prompt->toGeminiGenerateContentPayload());
        $this->assertTrue($geminiResponse->successful());

        Http::assertSent(function (HttpClientRequest $request) use ($fixture): bool {
            if ($request->url() !== 'https://api.groq.com/openai/v1/chat/completions') {
                return false;
            }
            /** @var array<string, mixed> $body */
            $body = $request->data();
            $userContent = (string) ($body['messages'][1]['content'] ?? '');
            /** @var array<string, mixed> $sentInput */
            $sentInput = json_decode($userContent, true, 512, JSON_THROW_ON_ERROR);

            return array_keys($sentInput) === ['description', 'snippet']
                && $sentInput['description'] === $fixture['input']['description']
                && $sentInput['snippet'] === $fixture['input']['snippet']
                && ! str_contains($userContent, 'Q-001')
                && ! str_contains($userContent, 'ReservationRules.php');
        });

        Http::assertSent(function (HttpClientRequest $request) use ($fixture): bool {
            if (! str_starts_with($request->url(), 'https://generativelanguage.googleapis.com/')) {
                return false;
            }
            /** @var array<string, mixed> $body */
            $body = $request->data();
            $userContent = (string) ($body['contents'][0]['parts'][0]['text'] ?? '');
            /** @var array<string, mixed> $sentInput */
            $sentInput = json_decode($userContent, true, 512, JSON_THROW_ON_ERROR);

            return array_keys($sentInput) === ['description', 'snippet']
                && $sentInput['description'] === $fixture['input']['description']
                && $sentInput['snippet'] === $fixture['input']['snippet']
                && ! str_contains($userContent, 'Q-001')
                && ! str_contains($userContent, 'ReservationRules.php');
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function loadQ001Fixture(): array
    {
        /** @var array<string, mixed> $fixture */
        $fixture = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/ai/c4_q001_acceptance.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        return $fixture;
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array{User, Kari}
     */
    private function q001Kari(array $fixture): array
    {
        $me = User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($me);

        $import = Import::factory()->create([
            'project_id' => $project->id,
            'status' => ImportStatus::Succeeded,
        ]);
        $kari = Kari::factory()->create([
            'project_id' => $project->id,
            'code' => 'Q-001',
            'description' => $fixture['input']['description'],
            'status' => KariStatus::Unasked,
            'first_import_id' => $import->id,
        ]);
        $kari->locations()->create([
            'import_id' => $import->id,
            'file_path' => $fixture['non_sent_reference_fields']['file'],
            'line' => $fixture['non_sent_reference_fields']['line'],
            'snippet' => $fixture['input']['snippet'],
            'snippet_hash' => $fixture['non_sent_reference_fields']['snippet_hash'],
            'description' => $fixture['input']['description'],
            'marker_present' => true,
        ]);
        $kari->statusHistories()->create([
            'to_status' => KariStatus::Unasked,
            'cause' => KariStatusCause::Import,
        ]);

        return [$me, $kari];
    }
}

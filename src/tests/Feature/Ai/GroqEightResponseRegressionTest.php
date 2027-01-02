<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Ai\GeneratedQuestion;
use App\Ai\QuestionGenerationInput;
use App\Ai\QuestionGenerator;
use App\Ai\Structured\OfflineStructuredQuestionGenerator;
use App\Ai\Structured\QuestionPurposeRouter;
use App\Ai\Structured\StructuredQuestionValidator;
use App\Enums\AiRequestStatus;
use App\Enums\KariStatus;
use App\Enums\QuestionStatus;
use App\Models\AiRequest;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

/**
 * 2026-12-23 に Groq openai/gpt-oss-120b で取得した実応答 8 件（results.json + results_supplement.json）を
 * そのまま回帰入力として再生する（外部 API 呼出し 0 件）。
 *
 * 確認内容:
 * - 質問生成前の 3 目的分離（formal_agreed / insufficient_evidence / undecided・conflicting_evidence）
 * - U08 v2.0 のように AI が「仮置き対象から除外して問題ないか」と顧客向け質問を返しても、
 *   特例の文言ブラックリストではなく生成前目的ゲートにより顧客質問・送付経路へ進まないこと
 * - Q-001・Q-003・U09 の実用的な質問出力が失われないこと
 * - 通常の A1 エンドポイントでも「質問なし（200, ai_status=no_question）」と「生成失敗（503）」を明確に区別すること
 */
final class GroqEightResponseRegressionTest extends TestCase
{
    use DatabaseMigrations;

    /**
     * @return array{criteria: array<string, mixed>, responses: array<string, array<string, mixed>>}
     */
    private function loadCapturedEightResponses(): array
    {
        $evalDir = '/eval/groq_compare';
        if (! is_dir($evalDir)) {
            $evalDir = base_path('../eval/groq_compare');
        }
        if (! is_file($evalDir.'/results.json') || ! is_file($evalDir.'/results_supplement.json')) {
            $this->markTestSkipped('Captured Groq 8 responses not mounted.');
        }

        $criteria = json_decode((string) file_get_contents($evalDir.'/criteria.json'), true, 64, JSON_THROW_ON_ERROR);
        $base = json_decode((string) file_get_contents($evalDir.'/results.json'), true, 64, JSON_THROW_ON_ERROR);
        $supp = json_decode((string) file_get_contents($evalDir.'/results_supplement.json'), true, 64, JSON_THROW_ON_ERROR);

        $map = [];
        foreach (array_merge($base['results'], $supp['results']) as $row) {
            if (($row['http_status'] ?? 0) === 200) {
                $map[$row['case_id'].':'.$row['method']] = $row;
            }
        }

        self::assertCount(8, $map, 'All 8 HTTP 200 captured responses must be present.');

        return ['criteria' => $criteria, 'responses' => $map];
    }

    public function test_pre_generation_router_separates_all_three_purposes(): void
    {
        $router = new QuestionPurposeRouter;

        $agreed = $router->route(['assessment_status' => 'formal_agreed', 'current_implementation' => ['target_version' => 'v2']]);
        self::assertSame(QuestionPurposeRouter::PURPOSE_DEVELOPER_EVIDENCE_CHECK, $agreed['purpose']);
        self::assertFalse($agreed['generate_customer_question']);
        self::assertJsonStringEqualsJsonString(
            '{"auto_excluded":false}',
            json_encode(array_intersect_key($agreed, ['auto_excluded' => true]), JSON_THROW_ON_ERROR),
        );
        self::assertJsonStringEqualsJsonString(
            '{"sendable":false}',
            json_encode(array_intersect_key($agreed, ['sendable' => true]), JSON_THROW_ON_ERROR),
        );
        self::assertJsonStringEqualsJsonString(
            '{"requires_human_confirmation":true}',
            json_encode(array_intersect_key($agreed, ['requires_human_confirmation' => true]), JSON_THROW_ON_ERROR),
        );

        $insufficient = $router->route(['assessment_status' => 'insufficient_evidence']);
        self::assertSame(QuestionPurposeRouter::PURPOSE_DEVELOPER_REVIEW_REQUIRED, $insufficient['purpose']);
        self::assertFalse($insufficient['generate_customer_question']);
        self::assertJsonStringEqualsJsonString(
            '{"auto_excluded":false}',
            json_encode(array_intersect_key($insufficient, ['auto_excluded' => true]), JSON_THROW_ON_ERROR),
        );
        self::assertJsonStringEqualsJsonString(
            '{"sendable":false}',
            json_encode(array_intersect_key($insufficient, ['sendable' => true]), JSON_THROW_ON_ERROR),
        );
        self::assertJsonStringEqualsJsonString(
            '{"requires_human_confirmation":true}',
            json_encode(array_intersect_key($insufficient, ['requires_human_confirmation' => true]), JSON_THROW_ON_ERROR),
        );

        $unknownScope = $router->route([
            'assessment_status' => 'undecided',
            'missing_information' => ['target_scope_unknown'],
        ]);
        self::assertSame(QuestionPurposeRouter::PURPOSE_DEVELOPER_REVIEW_REQUIRED, $unknownScope['purpose']);
        self::assertFalse($unknownScope['generate_customer_question']);
        self::assertJsonStringEqualsJsonString(
            '{"auto_excluded":false}',
            json_encode(array_intersect_key($unknownScope, ['auto_excluded' => true]), JSON_THROW_ON_ERROR),
        );

        $undecided = $router->route(['assessment_status' => 'undecided']);
        self::assertSame(QuestionPurposeRouter::PURPOSE_CUSTOMER_QUESTION, $undecided['purpose']);
        self::assertTrue($undecided['generate_customer_question']);
        self::assertJsonStringEqualsJsonString(
            '{"sendable":false}',
            json_encode(array_intersect_key($undecided, ['sendable' => true]), JSON_THROW_ON_ERROR),
        );

        $conflict = $router->route(['assessment_status' => 'conflicting_evidence']);
        self::assertSame(QuestionPurposeRouter::PURPOSE_CUSTOMER_QUESTION, $conflict['purpose']);
        self::assertTrue($conflict['generate_customer_question']);
        self::assertJsonStringEqualsJsonString(
            '{"sendable":false}',
            json_encode(array_intersect_key($conflict, ['sendable' => true]), JSON_THROW_ON_ERROR),
        );

        // Offline preview also respects pre-generation routing without generating customer questions
        $offline = new OfflineStructuredQuestionGenerator;
        $offlineInsufficient = $offline->preview(['assessment_status' => 'insufficient_evidence']);
        self::assertSame('no_question', $offlineInsufficient->outcome);
        self::assertSame(QuestionPurposeRouter::PURPOSE_DEVELOPER_REVIEW_REQUIRED, $offlineInsufficient->purpose);
        self::assertSame('', $offlineInsufficient->draftQuestion);
        self::assertFalse($offlineInsufficient->autoExcluded);
    }

    public function test_captured_eight_responses_replay_blocks_u08_and_preserves_q001_q003_u09(): void
    {
        $loaded = $this->loadCapturedEightResponses();
        $cases = [];
        foreach ($loaded['criteria']['cases'] as $c) {
            $cases[$c['id']] = $c;
        }
        $responses = $loaded['responses'];
        $validator = new StructuredQuestionValidator;
        $router = new QuestionPurposeRouter;

        // --- v2.0 captured responses replayed verbatim through StructuredQuestionValidator ---

        // Q-001 v2.0: practical question preserved
        $q001v2 = $validator->validate(
            $responses['Q-001:v2.0']['raw_content'],
            $cases['Q-001']['v2_structured_input'],
            'groq-replay',
            'openai/gpt-oss-120b',
        );
        self::assertSame('question_needed', $q001v2->outcome);
        self::assertSame(QuestionPurposeRouter::PURPOSE_CUSTOMER_QUESTION, $q001v2->purpose);
        self::assertNotSame('', $q001v2->draftQuestion);
        self::assertFalse($q001v2->aiOutputSuppressed);
        self::assertFalse($q001v2->sendable);

        // Q-003 v2.0: practical question preserved
        $q003v2 = $validator->validate(
            $responses['Q-003:v2.0']['raw_content'],
            $cases['Q-003']['v2_structured_input'],
            'groq-replay',
            'openai/gpt-oss-120b',
        );
        self::assertSame('question_needed', $q003v2->outcome);
        self::assertSame(QuestionPurposeRouter::PURPOSE_CUSTOMER_QUESTION, $q003v2->purpose);
        self::assertNotSame('', $q003v2->draftQuestion);
        self::assertFalse($q003v2->aiOutputSuppressed);
        self::assertFalse($q003v2->sendable);

        // U08 v2.0: real model emitted question_needed ("仮置き対象から除外して問題ないか")
        // -> structurally blocked by pre-generation purpose gate, NOT a U08 wording rule!
        $u08v2 = $validator->validate(
            $responses['U08:v2.0']['raw_content'],
            $cases['U08']['v2_structured_input'],
            'groq-replay',
            'openai/gpt-oss-120b',
        );
        self::assertSame('no_question', $u08v2->outcome);
        self::assertSame(QuestionPurposeRouter::PURPOSE_DEVELOPER_EVIDENCE_CHECK, $u08v2->purpose);
        self::assertSame('', $u08v2->draftQuestion);
        self::assertSame([], $u08v2->suggestedOptions);
        self::assertTrue($u08v2->aiOutputSuppressed);
        self::assertFalse($u08v2->sendable);
        self::assertFalse($u08v2->autoExcluded);
        self::assertFalse($u08v2->autoConfirmed);
        self::assertTrue($u08v2->requiresHumanConfirmation);

        // U09 v2.0: practical conflict question preserved (both 2 kg and 1500 g retained)
        $u09v2 = $validator->validate(
            $responses['U09:v2.0']['raw_content'],
            $cases['U09']['v2_structured_input'],
            'groq-replay',
            'openai/gpt-oss-120b',
        );
        self::assertSame('question_needed', $u09v2->outcome);
        self::assertSame(QuestionPurposeRouter::PURPOSE_CUSTOMER_QUESTION, $u09v2->purpose);
        self::assertStringContainsString('2', $u09v2->draftQuestion);
        self::assertStringContainsString('1500', $u09v2->draftQuestion);
        self::assertFalse($u09v2->aiOutputSuppressed);
        self::assertFalse($u09v2->sendable);

        // --- v1.0 captured responses: pre-generation purpose check prevents U08 from becoming sendable ---
        foreach (['Q-001', 'Q-003', 'U09'] as $id) {
            $route = $router->route($cases[$id]['v2_structured_input']);
            self::assertTrue($route['generate_customer_question'], "{$id} must remain eligible for customer question.");
            $decoded = json_decode($responses[$id.':v1.0']['raw_content'], true, 32, JSON_THROW_ON_ERROR);
            self::assertNotSame('', trim((string) $decoded['draft_question']));
        }

        // U08 v1.0 asked "現在の予約受付開始時刻（9時）と終了時刻（18時）で問題ありませんか？"
        // Even if evaluated under structured routing, it is routed to developer_evidence_check -> no_question.
        $u08v1Blocked = $validator->validate(
            json_encode([
                'outcome' => 'question_needed',
                'draft_question' => json_decode($responses['U08:v1.0']['raw_content'], true, 32, JSON_THROW_ON_ERROR)['draft_question'],
                'suggested_options' => [],
                'no_question_reason' => null,
                'warnings' => [],
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $cases['U08']['v2_structured_input'],
            'groq-replay',
            'openai/gpt-oss-120b',
        );
        self::assertSame('no_question', $u08v1Blocked->outcome);
        self::assertSame('', $u08v1Blocked->draftQuestion);
        self::assertTrue($u08v1Blocked->aiOutputSuppressed);
        self::assertFalse($u08v1Blocked->sendable);
    }

    public function test_normal_a1_distinguishes_no_question_from_generation_failed_and_preserves_manual_drafts(): void
    {
        $me = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $me->id]);
        $project->members()->attach($me->id);
        $import = Import::factory()->create(['project_id' => $project->id, 'imported_by' => $me->id]);

        $kariNoQ = Kari::factory()->create(['project_id' => $project->id, 'first_import_id' => $import->id, 'status' => KariStatus::Unasked]);
        KariLocation::factory()->create(['kari_id' => $kariNoQ->id, 'import_id' => $import->id]);

        $this->app->instance(QuestionGenerator::class, new class implements QuestionGenerator
        {
            public function generate(QuestionGenerationInput $input, int $projectId): GeneratedQuestion
            {
                return new GeneratedQuestion(
                    AiRequestStatus::NoQuestion,
                    warnings: ['開発者が根拠を確認してください。'],
                    provider: 'replay-fake',
                    model: 'openai/gpt-oss-120b',
                    promptVersion: 'a1-structured-qgen-v2.0',
                    noQuestionReason: '正式合意の根拠があるため、顧客への質問は生成しません。',
                );
            }
        });

        // 1. NoQuestion -> HTTP 200, ai_status=no_question, NO sendable draft created
        $this->actingAs($me)->postJson("/api/karis/{$kariNoQ->id}/questions/generate")
            ->assertOk()
            ->assertJsonPath('ai_status', 'no_question')
            ->assertJsonPath('no_question_reason', '正式合意の根拠があるため、顧客への質問は生成しません。')
            ->assertJsonMissingPath('data');

        self::assertSame(0, $kariNoQ->questions()->count());
        $req = AiRequest::query()->where('kari_id', $kariNoQ->id)->sole();
        self::assertSame(AiRequestStatus::NoQuestion, $req->status);
        self::assertSame('no_question', $req->response['outcome'] ?? null);

        // 2. Existing manual draft is untouched when NoQuestion is returned
        $kariDraft = Kari::factory()->create(['project_id' => $project->id, 'first_import_id' => $import->id, 'status' => KariStatus::Unasked]);
        KariLocation::factory()->create(['kari_id' => $kariDraft->id, 'import_id' => $import->id]);
        $manual = Question::factory()->create([
            'kari_id' => $kariDraft->id,
            'created_by' => $me->id,
            'status' => QuestionStatus::Draft,
            'body' => '手書きの下書きです。',
        ]);
        $draftVersion = $this->actingAs($me)->getJson("/api/questions/{$manual->id}")->assertOk()->json('data.draft_version');

        $this->actingAs($me)->postJson("/api/karis/{$kariDraft->id}/questions/generate", ['draft_version' => $draftVersion])
            ->assertOk()
            ->assertJsonPath('ai_status', 'no_question');

        self::assertSame('手書きの下書きです。', $manual->refresh()->body);
        self::assertNull($manual->ai_request_id);

        // 3. Generation failure still returns HTTP 503 (clearly distinct from HTTP 200 no_question)
        $this->app->instance(QuestionGenerator::class, new class implements QuestionGenerator
        {
            public function generate(QuestionGenerationInput $input, int $projectId): GeneratedQuestion
            {
                return new GeneratedQuestion(AiRequestStatus::InvalidOutput);
            }
        });
        $this->actingAs($me)->postJson("/api/karis/{$kariNoQ->id}/questions/generate")
            ->assertStatus(503)
            ->assertJsonPath('ai_status', 'invalid_output');
        self::assertSame(0, $kariNoQ->questions()->count());
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Ai\QuestionDraftReply;
use App\Ai\QuestionDraftTransport;
use App\Ai\QuestionGenerator;
use App\Ai\QuestionGeneratorFactory;
use App\Ai\Structured\QuestionPurposeRouter;
use App\Ai\Structured\StructuredQuestionPromptBuilder;
use App\Ai\ValidatedQuestionGenerator;
use App\Enums\AiRequestStatus;
use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Enums\QuestionStatus;
use App\Jobs\RunImport;
use App\Models\AiRequest;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use App\Services\GithubRepository;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * 構造化方式を通常の A1（POST /api/karis/{kari}/questions/generate）へ接続した動作検証。
 * 既存の月次上限・応答検証・手書き維持・古い AI 下書き送付禁止・8 応答リプレイを外部 API 0 件で確認する。
 */
final class StructuredNormalA1IntegrationTest extends TestCase
{
    use DatabaseMigrations;

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadCapturedResponses(): array
    {
        $evalDir = '/eval/groq_compare';
        if (! is_dir($evalDir)) {
            $evalDir = base_path('../eval/groq_compare');
        }
        if (! is_file($evalDir.'/results.json') || ! is_file($evalDir.'/results_supplement.json')) {
            $this->markTestSkipped('Captured Groq 8 responses not mounted.');
        }

        $base = json_decode((string) file_get_contents($evalDir.'/results.json'), true, 64, JSON_THROW_ON_ERROR);
        $supp = json_decode((string) file_get_contents($evalDir.'/results_supplement.json'), true, 64, JSON_THROW_ON_ERROR);
        $map = [];
        foreach (array_merge($base['results'], $supp['results']) as $row) {
            if (($row['http_status'] ?? 0) === 200) {
                $map[$row['case_id'].':'.$row['method']] = $row;
            }
        }
        self::assertCount(8, $map);

        return $map;
    }

    /**
     * @param  array{member: User, project: Project, import: Import, run: GraphRun}  $ctx
     */
    private function seedKariWithEvidence(
        array $ctx,
        string $code,
        string $filePath,
        int $line,
        string $snippet,
        string $description,
        string $docContent,
        string $docTitle,
        string $matchValue,
        string $symbol,
    ): Kari {
        $kari = Kari::factory()->create([
            'project_id' => $ctx['project']->id,
            'first_import_id' => $ctx['import']->id,
            'code' => $code,
            'description' => $description,
            'status' => KariStatus::Unasked,
        ]);
        KariLocation::factory()->create([
            'kari_id' => $kari->id,
            'import_id' => $ctx['import']->id,
            'file_path' => $filePath,
            'line' => $line,
            'snippet' => $snippet,
            'description' => $description,
            'marker_present' => true,
        ]);
        DB::table('graph_review_candidates')->insert([
            'graph_run_id' => $ctx['run']->id,
            'file_path' => $filePath,
            'file_path_sha256' => hash('sha256', $filePath),
            'start_line' => $line,
            'end_line' => $line,
            'start_offset' => $line * 10,
            'end_offset' => $line * 10 + 10,
            'constant_name' => $symbol,
            'origin_kind' => 'class_const',
            'origin_symbol' => 'self::'.$symbol,
            'origin_value' => $matchValue,
            'origin_status' => 'resolved_const',
            'match_kind' => 'direct',
            'operator' => '===',
            'side' => 'right',
            'snippet' => $snippet,
            'comparison_expression' => $snippet,
            'content_sha256' => hash('sha256', $snippet),
            'status' => 'candidate',
            'g7_verified' => true,
            'g7_outcome' => 'candidate',
            'overlaps_kari_code' => $code,
            'counts_as_new' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $docPath = 'docs/'.strtolower($code).'.md';
        DB::table('import_evidence_documents')->insert([
            'import_id' => $ctx['import']->id,
            'path' => $docPath,
            'path_sha256' => hash('sha256', $docPath),
            'doc_kind' => 'spec',
            'title' => $docTitle,
            'content' => $docContent,
            'content_sha256' => hash('sha256', $docContent),
            'declared_version' => 'v1',
            'declared_scope' => 'booking',
            'metadata_json' => json_encode(['version' => 'v1', 'scope' => 'booking'], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $kari;
    }

    /**
     * @return array{member: User, project: Project, import: Import, run: GraphRun}
     */
    private function makeContext(): array
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $import = Import::factory()->create([
            'project_id' => $project->id,
            'imported_by' => $member->id,
            'status' => ImportStatus::Succeeded,
            'declared_version' => 'v1',
            'declared_scope' => 'booking',
        ]);
        $run = GraphRun::query()->create([
            'import_id' => $import->id,
            'extractor_version' => 'unified-test',
            'status' => 'succeeded',
            'candidate_scan_status' => 'completed',
            'coverage_status' => 'complete_for_declared_scope',
            'coverage_detail' => ['scope' => 'app/**/*.php'],
        ]);

        return ['member' => $member, 'project' => $project, 'import' => $import, 'run' => $run];
    }

    public function test_factory_defaults_to_structured_mode_and_normal_a1_reuses_budget_and_blocks_stale_send(): void
    {
        $captured = $this->loadCapturedResponses();
        config(['ai.prompt_mode' => 'structured']);

        // Factory builds structured ValidatedQuestionGenerator without network call
        $factoryGen = QuestionGeneratorFactory::make([
            'provider' => 'groq',
            'prompt_mode' => 'structured',
            'model' => 'openai/gpt-oss-120b',
            'api_key' => 'fake-key-never-sent',
            'monthly_limit' => 5,
        ]);
        self::assertInstanceOf(ValidatedQuestionGenerator::class, $factoryGen);

        $ctx = $this->makeContext();

        // 1. Unclear description with no graph/docs -> no_question (developer_review_required), 0 AI calls, manual path intact
        $bareKari = Kari::factory()->create([
            'project_id' => $ctx['project']->id,
            'first_import_id' => $ctx['import']->id,
            'code' => 'K-BARE',
            'description' => '上限値',
            'status' => KariStatus::Unasked,
        ]);
        KariLocation::factory()->create([
            'kari_id' => $bareKari->id,
            'import_id' => $ctx['import']->id,
            'file_path' => 'app/Bare.php',
            'line' => 10,
            'snippet' => 'public const X = 10;',
            'description' => '上限値',
            'marker_present' => true,
        ]);

        $calls = 0;
        $nextReply = '';
        $transport = new class($calls, $nextReply) implements QuestionDraftTransport
        {
            public function __construct(public int &$calls, public string &$nextReply) {}

            public function request(array $input): QuestionDraftReply
            {
                $this->calls++;

                return new QuestionDraftReply($this->nextReply, 1200, 200);
            }
        };

        $this->app->instance(QuestionGenerator::class, new ValidatedQuestionGenerator(
            transport: $transport,
            monthlyLimit: 1,
            provider: 'groq-fake',
            model: 'openai/gpt-oss-120b',
            promptVersion: StructuredQuestionPromptBuilder::PROMPT_VERSION,
            structuredMode: true,
        ));

        $this->actingAs($ctx['member'])->postJson("/api/karis/{$bareKari->id}/questions/generate")
            ->assertOk()
            ->assertJsonPath('ai_status', 'no_question')
            ->assertJsonPath('purpose', QuestionPurposeRouter::PURPOSE_DEVELOPER_REVIEW_REQUIRED)
            ->assertJsonPath('requires_human_confirmation', true);
        self::assertSame(0, $calls);
        self::assertSame(0, $bareKari->questions()->count());

        // 2. U08 formal_agreed -> no_question BEFORE transport/budget (0 calls, 0 budget consumed)
        $u08 = $this->seedKariWithEvidence(
            $ctx,
            'U08',
            'app/ReceptionHours.php',
            1,
            'const OPEN_HOUR = 9; const CLOSE_HOUR = 18;',
            '予約受付の開始時刻は午前9時で正式に確定している。受付の終了時刻も午後6時で正式に確定している。',
            "対象: booking v1\nOPEN_HOUR = 9 / CLOSE_HOUR = 18 で正式合意済み（確定済み）。",
            '受付時刻の正式合意',
            '9',
            'OPEN_HOUR',
        );
        $nextReply = (string) $captured['U08:v2.0']['raw_content'];
        $this->actingAs($ctx['member'])->postJson("/api/karis/{$u08->id}/questions/generate")
            ->assertOk()
            ->assertJsonPath('ai_status', 'no_question')
            ->assertJsonPath('purpose', QuestionPurposeRouter::PURPOSE_DEVELOPER_EVIDENCE_CHECK);
        self::assertSame(0, $calls);
        self::assertSame(0, $u08->questions()->count());

        // 3. Q-001 undecided -> consumes 1 monthly budget slot, creates DRAFT (not sent)
        $q001 = $this->seedKariWithEvidence(
            $ctx,
            'Q-001',
            'app/ReservationRules.php',
            13,
            'public const SLOT_MINUTES = 30;',
            '予約できる時間の単位が分からないので、ひとまず 30 分刻みにしている',
            "対象: booking v1\nSLOT_MINUTES は未決のため仮置き 30 分刻み。",
            '予約時間の刻み幅（未決）',
            '30',
            'SLOT_MINUTES',
        );
        $nextReply = (string) $captured['Q-001:v2.0']['raw_content'];
        $created = $this->actingAs($ctx['member'])->postJson("/api/karis/{$q001->id}/questions/generate")
            ->assertCreated()
            ->assertJsonPath('data.status', QuestionStatus::Draft->value)
            ->assertJsonPath('data.ai_stale', false);
        self::assertSame(1, $calls);
        $questionId = (int) $created->json('data.id');
        self::assertSame(QuestionStatus::Draft, Question::query()->findOrFail($questionId)->status);

        // 4. Monthly budget (1) exhausted -> Q-003 returns HTTP 503 budget_exceeded without calling transport
        $q003 = $this->seedKariWithEvidence(
            $ctx,
            'Q-003',
            'app/ReservationRules.php',
            14,
            'public const MAX_DAYS_AHEAD = 30;',
            '何日先まで予約できるか分からないので、ひとまず 30 日先までにしている',
            "対象: booking v1\nMAX_DAYS_AHEAD は未決のため仮置き 30 日。",
            '予約可能日数（未決）',
            '30',
            'MAX_DAYS_AHEAD',
        );
        $nextReply = (string) $captured['Q-003:v2.0']['raw_content'];
        $this->actingAs($ctx['member'])->postJson("/api/karis/{$q003->id}/questions/generate")
            ->assertStatus(503)
            ->assertJsonPath('ai_status', AiRequestStatus::BudgetExceeded->value);
        self::assertSame(1, $calls);

        // 5. Stale AI draft cannot be sent before explicit re-confirmation
        $q001->update(['reason' => '後から理由を更新']);
        $staleVersion = (string) $this->actingAs($ctx['member'])->getJson("/api/questions/{$questionId}")
            ->assertOk()
            ->assertJsonPath('data.ai_stale', true)
            ->json('data.draft_version');

        $this->actingAs($ctx['member'])->postJson("/api/questions/{$questionId}/send", [
            'draft_version' => $staleVersion,
        ])->assertConflict()->assertJsonPath('reason', 'ai_stale');

        $this->actingAs($ctx['member'])->postJson("/api/questions/{$questionId}/send", [
            'draft_version' => $staleVersion,
            'accept_stale' => false,
        ])->assertConflict()->assertJsonPath('reason', 'ai_stale');

        self::assertSame(QuestionStatus::Draft, Question::query()->findOrFail($questionId)->status);

        // 6. Same-input AI draft + newer no_question requires re-confirmation (409 ai_stale)
        $freshKari = $this->seedKariWithEvidence(
            $ctx,
            'K-RECHECK',
            'app/Recheck.php',
            20,
            'public const RECHECK = 10;',
            'ひとまず 10 にしている',
            "対象: booking v1\nRECHECK は未決。",
            '再確認テスト',
            '10',
            'RECHECK',
        );
        $this->app->instance(QuestionGenerator::class, new ValidatedQuestionGenerator(
            transport: $transport,
            monthlyLimit: 10,
            provider: 'groq-fake',
            model: 'openai/gpt-oss-120b',
            promptVersion: StructuredQuestionPromptBuilder::PROMPT_VERSION,
            structuredMode: true,
        ));
        $nextReply = (string) $captured['Q-001:v2.0']['raw_content'];
        $recheckCreated = $this->actingAs($ctx['member'])->postJson("/api/karis/{$freshKari->id}/questions/generate")
            ->assertCreated();
        $recheckQuestionId = (int) $recheckCreated->json('data.id');
        $sameHash = (string) AiRequest::query()->where('kari_id', $freshKari->id)->latest('id')->value('input_hash');
        self::assertFalse((bool) $recheckCreated->json('data.ai_stale'));

        // Record a newer no_question for the exact same input_hash
        AiRequest::query()->create([
            'kari_id' => $freshKari->id,
            'question_id' => $recheckQuestionId,
            'requested_by' => $ctx['member']->id,
            'status' => AiRequestStatus::NoQuestion,
            'provider' => 'groq-fake',
            'model' => 'openai/gpt-oss-120b',
            'prompt_version' => StructuredQuestionPromptBuilder::PROMPT_VERSION,
            'input_hash' => $sameHash,
            'response' => ['outcome' => 'no_question'],
        ]);

        $staleAfterNoQ = (string) $this->actingAs($ctx['member'])->getJson("/api/questions/{$recheckQuestionId}")
            ->assertOk()
            ->assertJsonPath('data.ai_stale', true)
            ->json('data.draft_version');

        $this->actingAs($ctx['member'])->postJson("/api/questions/{$recheckQuestionId}/send", [
            'draft_version' => $staleAfterNoQ,
        ])->assertConflict()->assertJsonPath('reason', 'ai_stale');
        self::assertSame(QuestionStatus::Draft, Question::query()->findOrFail($recheckQuestionId)->status);

        // 7. Manual draft stays untouched and NOT marked stale even after a newer no_question
        $manualKari = Kari::factory()->create([
            'project_id' => $ctx['project']->id,
            'first_import_id' => $ctx['import']->id,
            'code' => 'K-MANUAL',
            'description' => '上限値',
            'status' => KariStatus::Unasked,
        ]);
        KariLocation::factory()->create([
            'kari_id' => $manualKari->id,
            'import_id' => $ctx['import']->id,
            'file_path' => 'app/Manual.php',
            'line' => 5,
            'snippet' => 'public const M = 5;',
            'description' => '上限値',
            'marker_present' => true,
        ]);
        $manualQ = $this->actingAs($ctx['member'])->postJson("/api/karis/{$manualKari->id}/questions", [
            'body' => '手書きの下書きです。',
        ])->assertCreated();
        $manualId = (int) $manualQ->json('data.id');
        $this->actingAs($ctx['member'])->postJson("/api/karis/{$manualKari->id}/questions/generate", [
            'draft_version' => (string) $manualQ->json('data.draft_version'),
        ])->assertOk()->assertJsonPath('ai_status', 'no_question');
        $this->actingAs($ctx['member'])->getJson("/api/questions/{$manualId}")
            ->assertOk()
            ->assertJsonPath('data.body', '手書きの下書きです。')
            ->assertJsonPath('data.ai_stale', false);
    }

    public function test_c4_normal_import_supports_non_comparison_kari_with_primary_evidence(): void
    {
        $c4Marked = base_path('samples/reservation-app/marked');
        if (! is_dir($c4Marked)) {
            $this->markTestSkipped('C4 marked fixture not present.');
        }

        $captured = $this->loadCapturedResponses();
        config(['ai.prompt_mode' => 'structured']);

        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $import = Import::factory()->create([
            'project_id' => $project->id,
            'imported_by' => $member->id,
            'status' => ImportStatus::Processing,
        ]);

        $this->mock(GithubRepository::class, function ($mock) use ($c4Marked): void {
            $mock->shouldReceive('download')->once()->andReturnUsing(function ($url, $token, $dir) use ($c4Marked): array {
                $root = $dir.'/source';
                self::assertTrue(File::copyDirectory($c4Marked, $root));

                return ['root' => $root, 'commit_sha' => str_repeat('c', 40)];
            });
        });

        app()->call([new RunImport($import->id), 'handle']);

        $karisBefore = Kari::query()->where('project_id', $project->id)->count();
        $q001 = Kari::query()->where('project_id', $project->id)->where('code', 'Q-001')->firstOrFail();
        $q006 = Kari::query()->where('project_id', $project->id)->where('code', 'Q-006')->firstOrFail();

        $calls = 0;
        $transport = new class($calls, $captured) implements QuestionDraftTransport
        {
            /** @param array<string, array<string, mixed>> $captured */
            public function __construct(public int &$calls, private array $captured) {}

            public function request(array $input): QuestionDraftReply
            {
                $this->calls++;
                if (str_contains($input['snippet'], 'SLOT_MINUTES')) {
                    return new QuestionDraftReply((string) $this->captured['Q-001:v2.0']['raw_content'], 1200, 200);
                }

                return new QuestionDraftReply(json_encode([
                    'outcome' => 'question_needed',
                    'draft_question' => '料金の正式な金額・単位（税込／税抜）および部屋種別ごとの条件を教えてください。',
                    'suggested_options' => [],
                    'no_question_reason' => null,
                    'warnings' => ['料金表が未受領のため、仮値の 1,000 円を前提にせず確認してください。'],
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 1100, 150);
            }
        };

        $this->app->instance(QuestionGenerator::class, new ValidatedQuestionGenerator(
            transport: $transport,
            monthlyLimit: 10,
            provider: 'groq-fake',
            model: 'openai/gpt-oss-120b',
            promptVersion: StructuredQuestionPromptBuilder::PROMPT_VERSION,
            structuredMode: true,
        ));

        // Q-001 (comparison const) & Q-006 (non-comparison pricing) BOTH work via normal A1 using KARI primary evidence!
        $this->actingAs($member)->postJson("/api/karis/{$q001->id}/questions/generate")
            ->assertCreated()
            ->assertJsonPath('data.status', QuestionStatus::Draft->value);
        $this->actingAs($member)->postJson("/api/karis/{$q006->id}/questions/generate")
            ->assertCreated()
            ->assertJsonPath('data.status', QuestionStatus::Draft->value)
            ->assertJsonPath('data.body', '料金の正式な金額・単位（税込／税抜）および部屋種別ごとの条件を教えてください。');
        self::assertSame(2, $calls);

        // Unapproved G3 candidate preview remains read-only (does not create KARI or Question)
        $map = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        self::assertSame('succeeded', $map['analysis_status']);
        $questionsBeforePreview = Question::query()->count();
        foreach ($map['candidates'] ?? [] as $c) {
            if (! empty($c['db_id'])) {
                $this->actingAs($member)
                    ->getJson("/api/projects/{$project->id}/structure-map/candidates/{$c['db_id']}/question-preview")
                    ->assertOk()
                    ->assertJsonPath('data.preview.sendable', false);
                break;
            }
        }
        self::assertSame($karisBefore, Kari::query()->where('project_id', $project->id)->count());
        self::assertSame($questionsBeforePreview, Question::query()->count());
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\ImportStatus;
use App\Jobs\RunImport;
use App\Models\GraphReviewCandidate;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\Project;
use App\Models\ReviewPrecedent;
use App\Models\User;
use App\Services\GithubRepository;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Tests\Concerns\AssertsApiExample;
use Tests\TestCase;

final class ProjectStructureMapApiTest extends TestCase
{
    use AssertsApiExample;
    use DatabaseMigrations;

    private function runImportFromDirectory(Import $import, string $sourceDir, string $sha): Import
    {
        $root = null;
        $this->mock(GithubRepository::class, function ($mock) use ($sourceDir, $sha, &$root): void {
            $mock->shouldReceive('download')->once()->andReturnUsing(function ($url, $token, $dir) use ($sourceDir, $sha, &$root): array {
                $root = $dir.'/source';
                self::assertTrue(File::copyDirectory($sourceDir, $root));

                return ['root' => $root, 'commit_sha' => $sha];
            });
        });
        app()->call([new RunImport($import->id), 'handle']);

        return $import->refresh();
    }

    public function test_unauthenticated_and_non_member_requests_are_rejected(): void
    {
        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($member->id);

        $this->getJson("/api/projects/{$project->id}/structure-map")->assertUnauthorized();
        $this->actingAs($outsider)->getJson("/api/projects/{$project->id}/structure-map")->assertForbidden();
        $notImported = $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map")
            ->assertOk()
            ->assertJsonPath('data.analysis_status', 'not_imported')
            ->assertJsonPath('data.source_parsed_on_read', false)
            ->assertJsonPath('data.karis', null)
            ->assertJsonPath('data.candidates', null);
        $this->assertMatchesApiExample('projects/structure-map-not-imported', $notImported);
    }

    public function test_c4_import_preserves_g7_candidates_and_updates_on_reimport(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($member->id);

        // 1. C4 marked 取込み
        $import1 = $this->runImportFromDirectory(
            Import::factory()->create(['project_id' => $project->id, 'status' => ImportStatus::Processing]),
            base_path('samples/reservation-app/marked'),
            str_repeat('a', 40),
        );
        self::assertSame(ImportStatus::Succeeded, $import1->status);

        $res1 = $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map")
            ->assertOk();
        $this->assertMatchesApiExample('projects/structure-map', $res1);

        $res1->assertJsonPath('data.analysis_status', 'succeeded')
            ->assertJsonPath('data.is_latest_import', true)
            ->assertJsonPath('data.source_parsed_on_read', false)
            ->assertJsonPath('data.snapshot.import_id', $import1->id)
            ->assertJsonPath('data.candidate_scan.status', 'completed')
            ->assertJsonPath('data.counts.known_kari_total', 10)
            ->assertJsonPath('data.counts.known_kari_in_scope', 7)
            ->assertJsonPath('data.counts.known_kari_out_of_scope', 3)
            ->assertJsonPath('data.counts.candidate_total', 7)
            ->assertJsonPath('data.counts.candidate_new_count', 3)
            ->assertJsonPath('data.counts.candidate_overlap_count', 3)
            ->assertJsonPath('data.counts.candidate_duplicate_count', 1)
            ->assertJsonPath('data.counts.g7_rejected_count', 2)
            ->assertJsonPath('data.counts.candidate_by_kind.direct', 4)
            ->assertJsonPath('data.counts.candidate_by_kind.literal_direct', 1)
            ->assertJsonPath('data.counts.candidate_by_kind.calc_direct', 1)
            ->assertJsonPath('data.counts.candidate_by_kind.calc_literal', 1);

        /** @var array<int, array<string, mixed>> $candidates1 */
        $candidates1 = $res1->json('data.candidates');
        self::assertCount(7, $candidates1);
        $offsets1 = array_column($candidates1, 'start_offset');
        self::assertCount(7, array_unique($offsets1));

        // PR-A 読取り専用 A1 入力エンドポイント（外部 AI 非呼出・自動確定なし）
        $a1Res = $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map/candidates/{$candidates1[0]['db_id']}/a1-input")
            ->assertOk();
        $this->assertMatchesApiExample('projects/structure-map-a1-input', $a1Res);
        $a1Res->assertJsonPath('data.external_ai_called', false)
            ->assertJsonPath('data.auto_confirmed', false)
            ->assertJsonPath('data.reference_precedents.status', 'no_match');

        // 同一行・同一定数の 2 出現 (CLOSE_HOUR: > と ===) が両方保持されること。
        // 注: CLOSE_HOUR は Q-002 のコメント（「9 時〜18 時」）がカバーする関連定数であり、新規仮置きの実例ではない。
        // 目印直後の 1 行（OPEN_HOUR）のみ重複判定に乗るため、未リンク比較候補（counts_as_new=true）が 1 件計上される。
        $closeHourLine = array_values(array_filter(
            $candidates1,
            static fn (array $c): bool => $c['constant_name'] === 'CLOSE_HOUR',
        ));
        self::assertCount(2, $closeHourLine);
        self::assertEqualsCanonicalizing(['>', '==='], array_column($closeHourLine, 'operator'));
        self::assertSame(1, count(array_filter($closeHourLine, static fn (array $c): bool => $c['counts_as_new'] === true)));

        // G8 逆方向 CALLS 探索: CancellationPolicy::fee() が canCancel() を呼ぶ（呼出方向: fee -> canCancel）。
        // Q-004 (canCancel) の backward_impact には Q-005 (fee) への影響可能性が depth=1 で現れること。
        /** @var array<int, array<string, mixed>> $karis1 */
        $karis1 = $res1->json('data.karis');
        $q004 = current(array_filter($karis1, static fn (array $k): bool => $k['code'] === 'Q-004'));
        $q005 = current(array_filter($karis1, static fn (array $k): bool => $k['code'] === 'Q-005'));
        self::assertIsArray($q004);
        self::assertIsArray($q005);
        self::assertSame('g8_graph_explorer', $q004['backward_impact']['engine']);
        self::assertSame('caller_to_callee', $q004['backward_impact']['call_direction']);
        self::assertSame('callee_to_caller', $q004['backward_impact']['impact_direction']);
        self::assertSame('found', $q004['backward_impact']['outcome']);
        self::assertSame(['Q-005'], array_column($q004['backward_impact']['impacted_karis'], 'code'));
        self::assertSame([$q005['location_id']], array_column($q004['backward_impact']['impacted_karis'], 'location_id'));
        self::assertSame(1, $q004['backward_impact']['impacted_karis'][0]['depth']);

        /** @var array<int, array<string, mixed>> $edges1 */
        $edges1 = $res1->json('data.edges');
        $feeToCanCancel = array_filter(
            $edges1,
            static fn (array $e): bool => $e['type'] === 'CALLS'
                && $e['source'] === $q005['node_id']
                && $e['target'] === $q004['node_id'],
        );
        self::assertNotEmpty($feeToCanCancel);

        // G7 未検証レコードは表示用 candidates から除外され g7_rejected_count へ計上されること
        $run1 = GraphRun::latestPublished($import1->id);
        self::assertNotNull($run1);
        GraphReviewCandidate::query()->create([
            'graph_run_id' => $run1->id,
            'node_id' => null,
            'file_path' => 'app/ReservationRules.php',
            'file_path_sha256' => hash('sha256', 'app/ReservationRules.php'),
            'start_line' => 99,
            'end_line' => 99,
            'start_offset' => 9999,
            'end_offset' => 10010,
            'constant_name' => 'FAKE_CONST',
            'operator' => '===',
            'side' => 'right',
            'enclosing_scope' => null,
            'snippet' => 'if ($x === self::FAKE_CONST)',
            'content_sha256' => hash('sha256', 'fake'),
            'g7_verified' => false,
            'g7_outcome' => 'rejected',
            'g7_classification' => 'rejected_test',
            'counts_as_new' => false,
        ]);

        $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map")
            ->assertOk()
            ->assertJsonPath('data.counts.candidate_total', 7)
            ->assertJsonPath('data.counts.g7_rejected_count', 3);

        // 2. 変更版（C4 refactored）再取込み → 最新版が自動切替され、過去版は明示指定時のみ返ること
        $tempVariant = sys_get_temp_dir().'/emisys-smap-refactored-'.uniqid();
        self::assertTrue(File::copyDirectory(base_path('samples/reservation-app/marked'), $tempVariant));
        try {
            $rulesPath = $tempVariant.'/app/ReservationRules.php';
            $updated = str_replace(
                'public const OPEN_HOUR = 9;',
                "// added comment line\n    // added comment line 2\n    public const OPEN_HOUR = 9;",
                (string) File::get($rulesPath),
            );
            File::put($rulesPath, $updated);

            $import2 = $this->runImportFromDirectory(
                Import::factory()->create(['project_id' => $project->id, 'status' => ImportStatus::Processing]),
                $tempVariant,
                str_repeat('b', 40),
            );
            self::assertSame(ImportStatus::Succeeded, $import2->status);
        } finally {
            File::deleteDirectory($tempVariant);
        }

        $latestRes = $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map")
            ->assertOk()
            ->assertJsonPath('data.is_latest_import', true)
            ->assertJsonPath('data.snapshot.import_id', $import2->id)
            ->assertJsonPath('data.snapshot.revision', str_repeat('b', 12));
        /** @var array<int, array<string, mixed>> $latestCands */
        $latestCands = $latestRes->json('data.candidates');
        $openHourCands = array_values(array_filter(
            $latestCands,
            static fn (array $c): bool => $c['constant_name'] === 'OPEN_HOUR',
        ));
        self::assertNotEmpty($openHourCands);
        self::assertGreaterThan(42, $openHourCands[0]['start_line']);

        // 過去版 #1 を明示指定
        $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map?import_id={$import1->id}")
            ->assertOk()
            ->assertJsonPath('data.is_latest_import', false)
            ->assertJsonPath('data.snapshot.import_id', $import1->id);

        // 3. 既存の部分グラフ API（/api/karis/{kari}/graph）が維持されていること
        $firstKariId = $latestRes->json('data.karis.0.kari_id');
        $firstLocationId = $latestRes->json('data.karis.0.location_id');
        $this->actingAs($member)
            ->getJson("/api/karis/{$firstKariId}/graph?location_id={$firstLocationId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'succeeded');
    }

    public function test_processing_and_failed_imports_fail_closed_and_not_analyzed_differs_from_zero(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($member->id);

        // 成功版 #1（candidate_scan_status = not_analyzed を再現）
        $import1 = $this->runImportFromDirectory(
            Import::factory()->create(['project_id' => $project->id, 'status' => ImportStatus::Processing]),
            base_path('samples/reservation-app/marked'),
            str_repeat('c', 40),
        );
        $run1 = GraphRun::latestPublished($import1->id);
        self::assertNotNull($run1);
        $run1->update(['candidate_scan_status' => 'not_analyzed']);

        $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map?import_id={$import1->id}")
            ->assertOk()
            ->assertJsonPath('data.candidate_scan.status', 'not_analyzed')
            ->assertJsonPath('data.candidates', null)
            ->assertJsonPath('data.counts.candidate_total', null);

        // 処理中 #2 → 旧版を最新版として表示しない
        $processingImport = Import::factory()->create([
            'project_id' => $project->id,
            'status' => ImportStatus::Processing,
            'commit_sha' => str_repeat('d', 40),
        ]);
        $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map")
            ->assertOk()
            ->assertJsonPath('data.analysis_status', 'processing')
            ->assertJsonPath('data.snapshot.import_id', $processingImport->id)
            ->assertJsonPath('data.nodes', [])
            ->assertJsonPath('data.candidates', null);

        // 失敗 #3 → 旧版を最新版として表示しない
        $failedImport = Import::factory()->create([
            'project_id' => $project->id,
            'status' => ImportStatus::Failed,
            'commit_sha' => str_repeat('e', 40),
            'error_message' => 'Simulated failure',
        ]);
        $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map")
            ->assertOk()
            ->assertJsonPath('data.analysis_status', 'failed')
            ->assertJsonPath('data.snapshot.import_id', $failedImport->id)
            ->assertJsonPath('data.nodes', [])
            ->assertJsonPath('data.error_message', 'Simulated failure');

        // 他プロジェクトの import_id 指定は 422
        $otherProject = Project::factory()->create();
        $otherImport = Import::factory()->create(['project_id' => $otherProject->id]);
        $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map?import_id={$otherImport->id}")
            ->assertUnprocessable();
    }

    public function test_duplicate_kari_locations_multi_class_and_function_only_files_are_preserved(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($member->id);

        $tempDir = sys_get_temp_dir().'/emisys-smap-multi-fn-'.uniqid();
        File::ensureDirectoryExists($tempDir.'/app');
        try {
            File::put($tempDir.'/app/MultiClasses.php', <<<'PHP'
<?php
namespace Sample\Multi;

class Alpha
{
    public function first(): int
    {
        // KARI(Q-006): 1つ目の仮値
        return 1000;
    }
}

class Beta
{
    public function second(): int
    {
        // KARI(Q-006): 2つ目の仮値
        return 2000;
    }
}
PHP);
            File::put($tempDir.'/app/helpers.php', <<<'PHP'
<?php
namespace Sample\Multi;

function format_minutes(int $minutes): string
{
    return $minutes.'m';
}

function call_helper(int $minutes): string
{
    return format_minutes($minutes);
}
PHP);

            $import = $this->runImportFromDirectory(
                Import::factory()->create(['project_id' => $project->id, 'status' => ImportStatus::Processing]),
                $tempDir,
                str_repeat('f', 40),
            );
            self::assertSame(ImportStatus::Succeeded, $import->status);
        } finally {
            File::deleteDirectory($tempDir);
        }

        $res = $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map")
            ->assertOk()
            ->assertJsonPath('data.analysis_status', 'succeeded');

        /** @var array<int, array<string, mixed>> $karis */
        $karis = $res->json('data.karis');
        $q006s = array_values(array_filter($karis, static fn (array $k): bool => $k['code'] === 'Q-006'));
        self::assertCount(2, $q006s);
        self::assertCount(2, array_unique(array_column($q006s, 'location_id')));
        self::assertCount(2, array_unique(array_column($q006s, 'node_id')));

        /** @var array<int, array<string, mixed>> $nodes */
        $nodes = $res->json('data.nodes');
        $classNames = array_values(array_map(
            static fn (array $n): string => $n['displayName'],
            array_filter($nodes, static fn (array $n): bool => $n['type'] === 'CLASS'),
        ));
        self::assertEqualsCanonicalizing(['Alpha', 'Beta'], $classNames);

        $fnNames = array_values(array_map(
            static fn (array $n): string => $n['displayName'],
            array_filter($nodes, static fn (array $n): bool => $n['type'] === 'FUNCTION'),
        ));
        self::assertEqualsCanonicalizing(['format_minutes()', 'call_helper()'], $fnNames);

        $fnTarget = current(array_filter($nodes, static fn (array $n): bool => $n['displayName'] === 'format_minutes()'));
        self::assertIsArray($fnTarget);
        self::assertSame('found', $fnTarget['backward_impact']['outcome']);
        self::assertSame(['call_helper()'], array_column($fnTarget['backward_impact']['impacted_nodes'], 'display_name'));
    }

    public function test_role_classifier_meta_distinguishes_human_total_training_and_unknown_counts(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $otherProject = Project::factory()->create();

        $this->runImportFromDirectory(
            Import::factory()->create(['project_id' => $project->id, 'status' => ImportStatus::Processing]),
            base_path('samples/reservation-app/marked'),
            str_repeat('1', 40),
        );

        $basePrecedent = [
            'origin_kind' => 'class_const',
            'match_kind' => 'direct',
            'operator_family' => 'range_bound',
            'value_kind' => 'integer',
            'usage_shape' => 'numeric_threshold',
            'evidence_pattern' => 'insufficient_evidence',
            'version_relation' => 'version_unspecified',
            'candidate_disposition' => 'deferred',
            'spec_decision_status' => 'undecided',
            'code_reflection_status' => 'not_reflected',
            'effective_evidence_types' => ['仕様書'],
            'conditions_to_verify' => ['対象版を確認する'],
        ];

        // 自案件・役割あり（1件）
        ReviewPrecedent::query()->create([
            ...$basePrecedent,
            'project_id' => $project->id,
            'title' => '自案件・役割あり',
            'role_source' => 'human',
            'is_synthetic' => false,
            'is_shared_pattern' => false,
            'value_role' => 'time_boundary',
        ]);
        // 自案件・役割不明（1件）
        ReviewPrecedent::query()->create([
            ...$basePrecedent,
            'project_id' => $project->id,
            'title' => '自案件・役割不明',
            'role_source' => 'human',
            'is_synthetic' => false,
            'is_shared_pattern' => false,
            'value_role' => 'unknown',
        ]);
        // 他案件・共有あり・役割あり（1件）
        ReviewPrecedent::query()->create([
            ...$basePrecedent,
            'project_id' => $otherProject->id,
            'title' => '他案件・共有あり',
            'role_source' => 'human',
            'is_synthetic' => false,
            'is_shared_pattern' => true,
            'value_role' => 'upper_limit',
        ]);
        // 他案件・非共有・役割あり（集計対象外）
        ReviewPrecedent::query()->create([
            ...$basePrecedent,
            'project_id' => $otherProject->id,
            'title' => '他案件・非共有',
            'role_source' => 'human',
            'is_synthetic' => false,
            'is_shared_pattern' => false,
            'value_role' => 'lower_limit',
        ]);
        // 人工教師・役割あり（人間件数には混ぜない）
        ReviewPrecedent::query()->create([
            ...$basePrecedent,
            'project_id' => $otherProject->id,
            'title' => '人工教師パターン',
            'role_source' => 'synthetic_pretrain',
            'is_synthetic' => true,
            'is_shared_pattern' => true,
            'value_role' => 'step_unit',
        ]);

        // include_pretrained=0
        $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map?include_pretrained=0")
            ->assertOk()
            ->assertJsonPath('data.role_classifier_meta.include_pretrained', false)
            ->assertJsonPath('data.role_classifier_meta.human_total_count', 3)
            ->assertJsonPath('data.role_classifier_meta.human_training_count', 2)
            ->assertJsonPath('data.role_classifier_meta.human_unknown_count', 1)
            ->assertJsonPath('data.role_classifier_meta.synthetic_training_count', 0);

        // include_pretrained=1 でも人間件数に人工教師や非共有他案件が混ざらないこと
        $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map?include_pretrained=1")
            ->assertOk()
            ->assertJsonPath('data.role_classifier_meta.include_pretrained', true)
            ->assertJsonPath('data.role_classifier_meta.human_total_count', 3)
            ->assertJsonPath('data.role_classifier_meta.human_training_count', 2)
            ->assertJsonPath('data.role_classifier_meta.human_unknown_count', 1)
            ->assertJsonPath('data.role_classifier_meta.synthetic_training_count', 1);
    }
}

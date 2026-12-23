<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\ImportStatus;
use App\Jobs\RunImport;
use App\Models\GraphReviewCandidate;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\Project;
use App\Models\User;
use App\Services\GithubRepository;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class ProjectStructureMapApiTest extends TestCase
{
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
        $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map")
            ->assertOk()
            ->assertJsonPath('data.analysis_status', 'not_imported')
            ->assertJsonPath('data.source_parsed_on_read', false)
            ->assertJsonPath('data.karis', null)
            ->assertJsonPath('data.candidates', null);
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

        $res1->assertJsonPath('data.analysis_status', 'succeeded')
            ->assertJsonPath('data.is_latest_import', true)
            ->assertJsonPath('data.source_parsed_on_read', false)
            ->assertJsonPath('data.snapshot.import_id', $import1->id)
            ->assertJsonPath('data.candidate_scan.status', 'completed')
            ->assertJsonPath('data.counts.known_kari_total', 10)
            ->assertJsonPath('data.counts.known_kari_in_scope', 7)
            ->assertJsonPath('data.counts.known_kari_out_of_scope', 3)
            ->assertJsonPath('data.counts.candidate_total', 4)
            ->assertJsonPath('data.counts.candidate_new_count', 1)
            ->assertJsonPath('data.counts.candidate_overlap_count', 2)
            ->assertJsonPath('data.counts.candidate_duplicate_count', 1)
            ->assertJsonPath('data.counts.g7_rejected_count', 0);

        /** @var array<int, array<string, mixed>> $candidates1 */
        $candidates1 = $res1->json('data.candidates');
        self::assertCount(4, $candidates1);
        $offsets1 = array_column($candidates1, 'start_offset');
        self::assertCount(4, array_unique($offsets1));

        // 同一行・同一定数の 2 出現 (CLOSE_HOUR: > と ===) が両方保持され、1 件のみ新規計上されること
        $closeHourLine = array_values(array_filter(
            $candidates1,
            static fn (array $c): bool => $c['constant_name'] === 'CLOSE_HOUR',
        ));
        self::assertCount(2, $closeHourLine);
        self::assertEqualsCanonicalizing(['>', '==='], array_column($closeHourLine, 'operator'));
        self::assertSame(1, count(array_filter($closeHourLine, static fn (array $c): bool => $c['counts_as_new'] === true)));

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
            ->assertJsonPath('data.counts.candidate_total', 4)
            ->assertJsonPath('data.counts.g7_rejected_count', 1);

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
        self::assertNotEmpty($latestCands);
        self::assertGreaterThan(42, $latestCands[0]['start_line']);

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
}

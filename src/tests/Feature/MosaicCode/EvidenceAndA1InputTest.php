<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Enums\ImportStatus;
use App\Jobs\RunImport;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\ImportEvidenceDocument;
use App\Models\Project;
use App\Models\User;
use App\Services\GithubRepository;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class EvidenceAndA1InputTest extends TestCase
{
    use DatabaseMigrations;

    private function runSyntheticImport(Project $project, User $member, string $sha, bool $withRootAppFile = false): Import
    {
        $fixtureRoot = base_path('tests/Fixtures/EvidenceA1Synthetic');
        self::assertDirectoryExists($fixtureRoot);

        $import = Import::factory()->create([
            'project_id' => $project->id,
            'imported_by' => $member->id,
            'status' => ImportStatus::Processing,
        ]);

        $this->mock(GithubRepository::class, function ($mock) use ($fixtureRoot, $sha, $withRootAppFile): void {
            $mock->shouldReceive('download')->once()->andReturnUsing(function ($url, $token, $dir) use ($fixtureRoot, $sha, $withRootAppFile): array {
                $root = $dir.'/source';
                self::assertTrue(File::copyDirectory($fixtureRoot, $root));
                // Verify non-app PHP remains excluded
                File::ensureDirectoryExists($root.'/routes');
                File::put($root.'/routes/extra.php', "<?php\nfunction ignored(): int { return 1; }\n");
                if ($withRootAppFile) {
                    File::put($root.'/app/RootHelper.php', "<?php\nnamespace Synthetic\\App;\nclass RootHelper { public function ping(): int { return 1; } }\n");
                }

                return ['root' => $root, 'commit_sha' => $sha];
            });
        });

        app()->call([new RunImport($import->id), 'handle']);

        return $import->refresh();
    }

    public function test_default_scope_remains_app_php_and_excludes_nested_app_php(): void
    {
        config(['graph.allow_nested_app_php' => false]);

        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);

        $import = $this->runSyntheticImport($project, $member, str_repeat('d', 40), withRootAppFile: true);
        self::assertSame(ImportStatus::Succeeded, $import->status);

        $run = GraphRun::latestPublished($import->id);
        self::assertNotNull($run);
        self::assertSame('app/*.php', $run->coverage_detail['scope']);
        self::assertSame(['app/RootHelper.php'], $run->coverage_detail['parsed_paths']);
        self::assertContains('app/Booking/CancellationDeadline.php', array_column($run->coverage_detail['excluded_paths'], 'path'));
        self::assertContains('routes/extra.php', array_column($run->coverage_detail['excluded_paths'], 'path'));
    }

    public function test_opt_in_nested_app_php_evidence_matching_and_a1_input(): void
    {
        config(['graph.allow_nested_app_php' => true]);

        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);

        $import = $this->runSyntheticImport($project, $member, str_repeat('e', 40));
        self::assertSame(ImportStatus::Succeeded, $import->status);
        self::assertSame('v2', $import->declared_version);
        self::assertSame('alpha-site', $import->declared_scope);

        $run = GraphRun::latestPublished($import->id);
        self::assertNotNull($run);
        self::assertSame('app/**/*.php', $run->coverage_detail['scope']);
        self::assertCount(8, $run->coverage_detail['parsed_paths']);
        self::assertContains('routes/extra.php', array_column($run->coverage_detail['excluded_paths'], 'path'));
        self::assertSame(8, ImportEvidenceDocument::query()->where('import_id', $import->id)->count());

        $mapRes = $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map")
            ->assertOk();

        $mapRes->assertJsonPath('data.coverage.scope', 'app/**/*.php')
            ->assertJsonPath('data.declared_context.declared_version', 'v2')
            ->assertJsonPath('data.declared_context.declared_scope', 'alpha-site')
            ->assertJsonPath('data.declared_context.evidence_doc_count', 8);

        /** @var array<int, array<string, mixed>> $cands */
        $cands = $mapRes->json('data.candidates');
        self::assertCount(8, $cands);

        $byFile = [];
        foreach ($cands as $c) {
            $byFile[$c['file']] = $c;
        }

        // T1: Issue #101 usable (undecided), Issue #102 (beta-site) excluded as scope_mismatch
        $t1 = $byFile['app/Gate/EntrySchedule.php'];
        self::assertSame('undecided', $t1['evidence_match']['assessment_status']);
        self::assertContains('docs/issues/issue-101-alpha-open-time.md', array_column($t1['evidence_match']['usable_evidences'], 'path'));
        self::assertContains('docs/issues/issue-102-beta-open-time.md', array_column($t1['evidence_match']['excluded_evidences'], 'path'));

        // T2: local_var_hop + meeting memo
        $t2 = $byFile['app/Booking/ReservationQuota.php'];
        self::assertSame('local_var_hop', $t2['match_kind']);
        self::assertSame('undecided', $t2['evidence_match']['assessment_status']);
        self::assertContains('docs/meetings/2026-11-01-booking-quota.md', array_column($t2['evidence_match']['usable_evidences'], 'path'));

        // T3: config_hop + PR #201 + separate config origin check
        $t3 = $byFile['app/Booking/CancellationDeadline.php'];
        self::assertSame('config_hop', $t3['match_kind']);
        self::assertSame('undecided', $t3['evidence_match']['assessment_status']);
        self::assertSame('verified_in_config', $t3['evidence_match']['config_origin_check']['status']);
        self::assertSame('config/booking.php', $t3['evidence_match']['config_origin_check']['file']);
        self::assertContains('docs/prs/pr-201-cancel-deadline.md', array_column($t3['evidence_match']['usable_evidences'], 'path'));

        // T4: formal agreed (PR #202) — still NOT auto-confirmed
        $t4 = $byFile['app/Room/CapacityChecker.php'];
        self::assertSame('formal_agreed', $t4['evidence_match']['assessment_status']);
        self::assertFalse($t4['confirmed_kari']);
        self::assertContains('docs/prs/pr-202-room-capacity.md', array_column($t4['evidence_match']['usable_evidences'], 'path'));

        // T5: no bare-number false match with Issue #103 (14-day check)
        $t5 = $byFile['app/Equipment/LoanPolicy.php'];
        self::assertSame('insufficient_evidence', $t5['evidence_match']['assessment_status']);
        self::assertSame([], $t5['evidence_match']['usable_evidences']);

        // T6: v1 Issue #88 excluded as version_mismatch
        $t6 = $byFile['app/Gate/ClosingNotice.php'];
        self::assertSame('insufficient_evidence', $t6['evidence_match']['assessment_status']);
        self::assertContains('docs/issues/issue-088-v1-last-entry.md', array_column($t6['evidence_match']['excluded_evidences'], 'path'));

        // D1: technical parameter
        $d1 = $byFile['app/Formatting/CsvExporter.php'];
        self::assertSame('technical_non_spec', $d1['evidence_match']['assessment_status']);

        // D2: insufficient
        $d2 = $byFile['app/Support/RetryPolicy.php'];
        self::assertSame('insufficient_evidence', $d2['evidence_match']['assessment_status']);

        // A1 input endpoint auth + payload verification
        $t3DbId = $t3['db_id'];
        $this->actingAs($outsider)
            ->getJson("/api/projects/{$project->id}/structure-map/candidates/{$t3DbId}/a1-input")
            ->assertForbidden();

        $a1Res = $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map/candidates/{$t3DbId}/a1-input")
            ->assertOk();

        $a1Res->assertJsonPath('data.schema_version', 'a1_candidate_input_v1')
            ->assertJsonPath('data.external_ai_called', false)
            ->assertJsonPath('data.auto_confirmed', false)
            ->assertJsonPath('data.requires_human_confirmation', true)
            ->assertJsonPath('data.assessment_status', 'undecided')
            ->assertJsonPath('data.current_implementation.origin_symbol', 'booking.cancel_deadline_days')
            ->assertJsonPath('data.current_implementation.origin_value', '5')
            ->assertJsonPath('data.verification_separation.g7_code_verification.verified', true)
            ->assertJsonPath('data.verification_separation.g7_code_verification.scope', 'php_code_position_quote_version_only')
            ->assertJsonPath('data.verification_separation.config_origin_verification.status', 'verified_in_config');
        self::assertNotEmpty($a1Res->json('data.input_hash'));
        self::assertNotEmpty($a1Res->json('data.what_is_undecided'));
        self::assertNotEmpty($a1Res->json('data.missing_information'));
    }

    public static function r4Documents(): iterable
    {
        $other = 'LoanRule::LIMIT は 200 で正式合意済み。';
        yield '1 long' => ['- 対象施設: '.str_repeat('館', 129), 'LoanRule::LIMIT は未決', 'formal_agreed', 1];
        yield '1 duplicate' => ["- 対象施設: alpha\n- 対象施設: beta", 'LoanRule::LIMIT は未決', 'formal_agreed', 1];
        yield '1 aliases' => ["- facility: alpha\n- tenant: beta", 'LoanRule::LIMIT は未決', 'formal_agreed', 1];
        yield '1 empty' => ['- 対象施設:', 'LoanRule::LIMIT は未決', 'formal_agreed', 1];
        yield '1 repeated' => ["- 対象施設: alpha\n- 対象施設: alpha", 'LoanRule::LIMIT は未決', 'conflicting_evidence', 2];
        yield '1 omitted' => ['', 'LoanRule::LIMIT を参照', 'formal_agreed', 2];
        yield '2 billing' => ['- facility: alpha', 'LoanRule::LIMIT は未決', 'formal_agreed', 1, 'v1'];
        yield '3 colon' => ['- facility: alpha', 'LoanRule::LIMIT: 未決', 'conflicting_evidence', 2];
        yield '3 qualified' => ['- facility: alpha', 'App\LoanRule::LIMIT は未決', 'conflicting_evidence', 2];
        yield '3 unrelated' => ['- facility: alpha', 'Other\LoanRule::LIMIT は未決。RoomRule::LIMIT: 未決', 'formal_agreed', 1];
        yield '4 different' => ['- facility: alpha', $other, 'conflicting_evidence', 2];
        yield '4 old' => ['- facility: alpha', $other, 'formal_agreed', 1, 'v1'];
        yield '4 other' => ['- facility: beta', $other, 'formal_agreed', 1];
        yield '5 paths' => ['- facility: alpha', 'LoanRule::LIMIT を参照', 'formal_agreed', 2, 'v2', true];
    }

    #[DataProvider('r4Documents')]
    public function test_r4_import(string $scope, string $text, string $expected, int $usable, string $version = 'v2', bool $paths = false): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $import = Import::factory()->create(['project_id' => $project->id, 'imported_by' => $member->id, 'status' => ImportStatus::Processing]);
        $prefix = 'docs/'.str_repeat(str_repeat('a', 200).'/', 5);
        $path = $paths ? $prefix.str_repeat('界', 11).'.md' : 'docs/second.md';
        $this->mock(GithubRepository::class, function ($mock) use ($scope, $text, $version, $paths, $path, $prefix): void {
            $mock->shouldReceive('download')->once()->andReturnUsing(function ($url, $token, $dir) use ($scope, $text, $version, $paths, $path, $prefix): array {
                $root = $dir.'/source';
                foreach (['app', 'config', dirname($path)] as $folder) {
                    File::ensureDirectoryExists($root.'/'.$folder);
                }
                File::put($root.'/app/LoanRule.php', '<?php namespace App; class LoanRule { const LIMIT = 125; public function check(int $n): bool { return $n > self::LIMIT; } }');
                File::put($root.($version === 'v1' ? '/config/billing.php' : '/config/app.php'), "<?php return ['version'=>'v2','".($version === 'v1' ? 'facility' : 'scope')."'=>'alpha'];");
                File::put($root.'/docs/first.md', "- 対象版: v2\n- 対象施設: alpha\nLoanRule::LIMIT は 125 で正式合意済み。");
                File::put($root.'/'.$path, "- 対象版: {$version}\n{$scope}\n{$text}");
                if ($paths) {
                    $tooLong = $prefix.str_repeat('界', 12).'.md';
                    self::assertSame(1024, mb_strlen($path));
                    self::assertSame(1025, mb_strlen($tooLong));
                    File::put($root.'/'.$tooLong, 'excluded');
                }

                return ['root' => $root, 'commit_sha' => str_repeat('b', 40)];
            });
        });
        app()->call([new RunImport($import->id), 'handle']);
        self::assertSame(ImportStatus::Succeeded, $import->refresh()->status);
        $data = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        $docs = ImportEvidenceDocument::query()->where('import_id', $import->id)->pluck('path_sha256', 'path')->all();
        self::assertCount(1, $data['candidates'] ?? [], 'saved docs='.count($docs));
        self::assertSame('v2', $import->declared_version);
        self::assertSame('alpha', $import->declared_scope);
        self::assertCount(2, $docs);
        foreach (['docs/first.md', $path] as $stored) {
            self::assertSame(hash('sha256', $stored), $docs[$stored]);
        }
        $candidate = $data['candidates'][0];
        self::assertTrue($candidate['g7_verified']);
        $match = $candidate['evidence_match'];
        self::assertSame($expected, $match['assessment_status']);
        self::assertCount($usable, $match['usable_evidences']);
        if ($usable === 1 && $text === 'LoanRule::LIMIT は未決' && $version === 'v2') {
            self::assertSame('scope_invalid_or_conflicting', $match['excluded_evidences'][0]['exclusion_reason']);
        }
        if ($version === 'v1') {
            self::assertSame('mismatch', $match['excluded_evidences'][0]['version_match']);
        }
    }

    public static function auxConfigFiles(): iterable
    {
        yield 'billing' => ['config/billing.php'];
        yield 'payment' => ['config/payment.php'];
    }

    #[DataProvider('auxConfigFiles')]
    public function test_import_prefers_product_context_over_aux_config_and_excludes_old_or_other_scope_docs(string $auxPath): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $import = Import::factory()->create([
            'project_id' => $project->id,
            'imported_by' => $member->id,
            'status' => ImportStatus::Processing,
        ]);

        $this->mock(GithubRepository::class, function ($mock) use ($auxPath): void {
            $mock->shouldReceive('download')->once()->andReturnUsing(function ($url, $token, $dir) use ($auxPath): array {
                $root = $dir.'/source';
                foreach (['app', 'config', 'docs'] as $folder) {
                    File::ensureDirectoryExists($root.'/'.$folder);
                }
                File::put($root.'/app/LoanRule.php', '<?php namespace App; class LoanRule { const LIMIT = 125; public function check(int $n): bool { return $n > self::LIMIT; } }');
                File::put($root.'/config/app.php', "<?php return ['version'=>'v2','scope'=>'alpha'];");
                File::put($root.'/'.$auxPath, "<?php return ['version'=>'v9','tenant'=>'beta'];");
                File::put($root.'/docs/current.md', "- 対象版: v2\n- 対象施設: alpha\nLoanRule::LIMIT は 125 で正式合意済み。");
                File::put($root.'/docs/old-version.md', "- 対象版: v1\n- 対象施設: alpha\nLoanRule::LIMIT は未決。");
                File::put($root.'/docs/other-version.md', "- 対象版: v9\n- 対象施設: alpha\nLoanRule::LIMIT は未決。");
                File::put($root.'/docs/other-scope.md', "- 対象版: v2\n- 対象施設: beta\nLoanRule::LIMIT は未決。");

                return ['root' => $root, 'commit_sha' => str_repeat('c', 40)];
            });
        });

        app()->call([new RunImport($import->id), 'handle']);
        self::assertSame(ImportStatus::Succeeded, $import->refresh()->status);
        self::assertSame('v2', $import->declared_version);
        self::assertSame('alpha', $import->declared_scope);

        $data = $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map")
            ->assertOk()
            ->assertJsonPath('data.declared_context.declared_version', 'v2')
            ->assertJsonPath('data.declared_context.declared_scope', 'alpha')
            ->json('data');

        self::assertCount(1, $data['candidates'] ?? []);
        $match = $data['candidates'][0]['evidence_match'];
        self::assertSame('formal_agreed', $match['assessment_status']);
        self::assertSame(['docs/current.md'], array_column($match['usable_evidences'], 'path'));
        $excludedPaths = array_column($match['excluded_evidences'], 'path');
        sort($excludedPaths);
        self::assertSame(['docs/old-version.md', 'docs/other-scope.md', 'docs/other-version.md'], $excludedPaths);
    }
}

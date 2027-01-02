<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\ImportStatus;
use App\Jobs\RunImport;
use App\Models\GraphReviewCandidate;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\Kari;
use App\Models\Project;
use App\Models\User;
use App\Services\GithubRepository;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class ProjectStructureMapOverlapAdoptionTest extends TestCase
{
    use DatabaseMigrations;

    private function importFixture(Project $project, User $member, ?string $sourceDir = null, ?string $commitSha = null): Import
    {
        $sourceDir ??= base_path('samples/reservation-app/marked');
        $import = Import::factory()->create([
            'project_id' => $project->id,
            'imported_by' => $member->id,
            'status' => ImportStatus::Processing,
        ]);

        $this->mock(GithubRepository::class, function ($mock) use ($sourceDir, $commitSha): void {
            $mock->shouldReceive('download')->once()->andReturnUsing(function ($url, $token, $dir) use ($sourceDir, $commitSha): array {
                $root = $dir.'/source';
                self::assertTrue(File::copyDirectory($sourceDir, $root));

                return ['root' => $root, 'commit_sha' => $commitSha ?? str_repeat('a', 40)];
            });
        });
        app()->call([new RunImport($import->id), 'handle']);

        return $import->refresh();
    }

    /** @return array<string, mixed> */
    private function openHourOverlapCandidate(Project $project, User $member, ?string $quoteContains = null): array
    {
        $map = $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map")
            ->assertOk()
            ->json('data');
        $matches = array_values(array_filter(
            $map['candidates'],
            static fn (array $candidate): bool => $candidate['constant_name'] === 'OPEN_HOUR'
                && $candidate['overlap_reason'] === 'same_constant_kari_overlap'
                && $candidate['overlaps_kari_code'] === 'Q-002'
                && ($quoteContains === null || str_contains($candidate['full_line_quote'], $quoteContains)),
        ));
        self::assertCount(1, $matches);

        return $matches[0];
    }

    public function test_unconfirmed_same_constant_marker_overlap_is_not_adopted(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $this->importFixture($project, $member);
        $candidate = $this->openHourOverlapCandidate($project, $member);
        self::assertTrue($candidate['g7_verified']);
        self::assertSame('candidate', $candidate['g7_outcome']);
        self::assertFalse($candidate['counts_as_new']);

        $kari = Kari::query()->where('project_id', $project->id)->where('code', 'Q-002')->sole();
        self::assertSame($kari->id, $candidate['overlapping_kari_id']);
        $before = [
            'karis' => DB::table('karis')->where('project_id', $project->id)->count(),
            'locations' => DB::table('kari_locations')->count(),
            'histories' => DB::table('kari_status_histories')->count(),
            'links' => DB::table('graph_kari_links')->count(),
            'candidate_overlap' => GraphReviewCandidate::query()->whereKey($candidate['db_id'])->value('overlap_reason'),
            'candidate_code' => GraphReviewCandidate::query()->whereKey($candidate['db_id'])->value('overlaps_kari_code'),
        ];

        $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidate['db_id']}/adopt", [
                'description' => '別の未決事項として扱うか確認前',
            ])
            ->assertConflict()
            ->assertJsonPath('reason', 'existing_kari_overlap')
            ->assertJsonPath('overlapping_kari_id', $kari->id)
            ->assertJsonPath('overlapping_kari_code', 'Q-002')
            ->assertJsonPath('overlap_reason', 'same_constant_kari_overlap');

        self::assertSame($before['karis'], DB::table('karis')->where('project_id', $project->id)->count());
        self::assertSame($before['locations'], DB::table('kari_locations')->count());
        self::assertSame($before['histories'], DB::table('kari_status_histories')->count());
        self::assertSame($before['links'], DB::table('graph_kari_links')->count());
        self::assertSame($before['candidate_overlap'], GraphReviewCandidate::query()->whereKey($candidate['db_id'])->value('overlap_reason'));
        self::assertSame($before['candidate_code'], GraphReviewCandidate::query()->whereKey($candidate['db_id'])->value('overlaps_kari_code'));
        self::assertSame($kari->id, Kari::query()->where('project_id', $project->id)->where('code', 'Q-002')->value('id'));
    }

    public function test_overlap_confirmation_must_match_the_current_kari_and_reason(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $this->importFixture($project, $member);
        $candidate = $this->openHourOverlapCandidate($project, $member);
        $overlappingKari = Kari::query()->where('project_id', $project->id)->where('code', 'Q-002')->sole();
        $wrongKari = Kari::query()->where('project_id', $project->id)->where('code', 'Q-001')->sole();

        foreach (['same_line_kari_overlap', 'same_via_line_kari_overlap', 'same_constant_kari_overlap'] as $overlapReason) {
            GraphReviewCandidate::query()->whereKey($candidate['db_id'])->update(['overlap_reason' => $overlapReason]);
            $this->actingAs($member)
                ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidate['db_id']}/adopt", [
                    'description' => '別の未決事項',
                    'reason' => '同じ定数を別の業務判断にも使うため',
                    'confirm_distinct' => true,
                    'overlapping_kari_id' => $wrongKari->id,
                ])
                ->assertConflict()
                ->assertJsonPath('reason', 'existing_kari_overlap')
                ->assertJsonPath('overlapping_kari_id', $overlappingKari->id)
                ->assertJsonPath('overlapping_kari_code', 'Q-002')
                ->assertJsonPath('overlap_reason', $overlapReason);
        }

        GraphReviewCandidate::query()->whereKey($candidate['db_id'])->update(['overlap_reason' => 'same_constant_kari_overlap']);
        $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidate['db_id']}/adopt", [
                'description' => '別の未決事項',
                'reason' => '   ',
                'confirm_distinct' => true,
                'overlapping_kari_id' => $overlappingKari->id,
            ])
            ->assertConflict()
            ->assertJsonPath('reason', 'existing_kari_overlap');

        self::assertSame(10, Kari::query()->where('project_id', $project->id)->count());
        self::assertSame(0, Kari::query()->where('project_id', $project->id)->where('source_candidate_id', $candidate['db_id'])->count());
    }

    public function test_g7_rejected_overlap_candidate_remains_unadoptable(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $this->importFixture($project, $member);
        $candidate = $this->openHourOverlapCandidate($project, $member);
        $overlappingKari = Kari::query()->where('project_id', $project->id)->where('code', 'Q-002')->sole();
        $before = [
            'karis' => Kari::query()->where('project_id', $project->id)->count(),
            'locations' => DB::table('kari_locations')->count(),
            'histories' => DB::table('kari_status_histories')->count(),
            'links' => DB::table('graph_kari_links')->count(),
        ];
        GraphReviewCandidate::query()->whereKey($candidate['db_id'])->update([
            'g7_verified' => false,
            'g7_outcome' => 'rejected',
        ]);

        $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidate['db_id']}/adopt", [
                'description' => '別の未決事項',
                'reason' => '独立して確認する',
                'confirm_distinct' => true,
                'overlapping_kari_id' => $overlappingKari->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['candidate']);

        self::assertSame($before['karis'], Kari::query()->where('project_id', $project->id)->count());
        self::assertSame($before['locations'], DB::table('kari_locations')->count());
        self::assertSame($before['histories'], DB::table('kari_status_histories')->count());
        self::assertSame($before['links'], DB::table('graph_kari_links')->count());
        $storedCandidate = GraphReviewCandidate::query()->whereKey($candidate['db_id'])->firstOrFail();
        self::assertFalse($storedCandidate->g7_verified);
        self::assertSame('same_constant_kari_overlap', $storedCandidate->overlap_reason);
        self::assertSame('Q-002', $storedCandidate->overlaps_kari_code);
    }

    public function test_distinct_same_constant_usage_can_be_adopted_with_reason_and_is_idempotent(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $variant = sys_get_temp_dir().'/emisys-318-distinct-'.uniqid();
        self::assertTrue(File::copyDirectory(base_path('samples/reservation-app/marked'), $variant));

        try {
            $rulesPath = $variant.'/app/ReservationRules.php';
            $source = (string) File::get($rulesPath);
            $closingBrace = strrpos($source, "\n}");
            self::assertNotFalse($closingBrace);
            $source = substr($source, 0, $closingBrace)
                ."\n\n    public function isBeforeOpeningBoundary(int \$hour): bool\n    {\n        return \$hour < self::OPEN_HOUR;\n    }"
                .substr($source, $closingBrace);
            File::put($rulesPath, $source);

            $this->importFixture($project, $member, $variant);
            $candidate = $this->openHourOverlapCandidate($project, $member, '$hour < self::OPEN_HOUR');
            self::assertFalse($candidate['counts_as_new']);
            $overlappingKari = Kari::query()->where('project_id', $project->id)->where('code', 'Q-002')->sole();
            $originalDescription = $overlappingKari->description;
            $originalReason = $overlappingKari->reason;
            $originalHistoryCount = $overlappingKari->statusHistories()->count();
            $reason = '別の未決事項として、受付前の利用可否を独立して確認する';
            $payload = [
                'description' => '受付前の利用可否',
                'reason' => $reason,
                'confirm_distinct' => true,
                'overlapping_kari_id' => $overlappingKari->id,
            ];

            $adopted = $this->actingAs($member)
                ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidate['db_id']}/adopt", $payload)
                ->assertCreated()
                ->assertJsonPath('data.code', 'C-001')
                ->assertJsonPath('data.reason', $reason)
                ->assertJsonPath('data.source_candidate_id', $candidate['db_id'])
                ->json('data');

            $overlappingKari->refresh();
            self::assertSame($originalDescription, $overlappingKari->description);
            self::assertSame($originalReason, $overlappingKari->reason);
            self::assertSame($originalHistoryCount, $overlappingKari->statusHistories()->count());
            $history = Kari::query()->findOrFail($adopted['id'])->statusHistories()->sole();
            self::assertStringContainsString('Q-002', $history->note);
            self::assertStringContainsString($reason, $history->note);

            $this->actingAs($member)
                ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidate['db_id']}/adopt", $payload)
                ->assertOk()
                ->assertJsonPath('data.id', $adopted['id'])
                ->assertJsonPath('data.code', 'C-001');
            self::assertSame(1, Kari::query()->where('project_id', $project->id)->where('source_candidate_id', $candidate['db_id'])->count());
            self::assertSame(1, Kari::query()->findOrFail($adopted['id'])->statusHistories()->count());
        } finally {
            File::deleteDirectory($variant);
        }
    }

    public function test_distinct_same_constant_adoption_reconciles_across_two_reimports(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $variant = sys_get_temp_dir().'/emisys-327-distinct-'.uniqid();
        self::assertTrue(File::copyDirectory(base_path('samples/reservation-app/marked'), $variant));

        try {
            $rulesPath = $variant.'/app/ReservationRules.php';
            $source = (string) File::get($rulesPath);
            $closingBrace = strrpos($source, "\n}");
            self::assertNotFalse($closingBrace);
            $source = substr($source, 0, $closingBrace)
                ."\n\n    public function isAfterOpeningBoundary(int \$hour): bool\n    {\n        return \$hour > self::OPEN_HOUR;\n    }"
                .substr($source, $closingBrace);
            File::put($rulesPath, $source);

            $firstImport = $this->importFixture($project, $member, $variant, str_repeat('a', 40));
            self::assertSame(ImportStatus::Succeeded, $firstImport->status);
            $candidate = $this->openHourOverlapCandidate($project, $member, '$hour > self::OPEN_HOUR');
            self::assertTrue($candidate['g7_verified']);
            $overlappingKari = Kari::query()->where('project_id', $project->id)->where('code', 'Q-002')->sole();
            $originalQ002 = $overlappingKari->getAttributes();
            $originalQ002Location = DB::table('kari_locations')->where('import_id', $firstImport->id)
                ->where('kari_id', $overlappingKari->id)->sole();
            $firstRun = GraphRun::latestPublished($firstImport->id);
            self::assertNotNull($firstRun);
            $originalQ002Link = DB::table('graph_kari_links')->where('graph_run_id', $firstRun->id)
                ->where('kari_location_id', $originalQ002Location->id)->sole();
            $reason = '別の未決事項として、受付前の利用可否を独立して確認する';
            $payload = [
                'description' => '受付前の利用可否',
                'reason' => $reason,
                'confirm_distinct' => true,
                'overlapping_kari_id' => $overlappingKari->id,
            ];
            $adopted = $this->actingAs($member)
                ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidate['db_id']}/adopt", $payload)
                ->assertCreated()
                ->assertJsonPath('data.code', 'C-001')
                ->json('data');
            $adoptedKari = Kari::query()->findOrFail((int) $adopted['id']);
            $sourceEvidence = [
                'source_candidate_id' => $adoptedKari->source_candidate_id,
                'source_import_id' => $adoptedKari->source_import_id,
                'source_commit_sha' => $adoptedKari->source_commit_sha,
                'description' => $adoptedKari->description,
                'reason' => $adoptedKari->reason,
            ];
            $kariCount = Kari::query()->where('project_id', $project->id)->count();

            foreach ([str_repeat('b', 40), str_repeat('c', 40)] as $commitSha) {
                $import = $this->importFixture($project, $member, $variant, $commitSha);
                self::assertSame(ImportStatus::Succeeded, $import->status);
                self::assertSame($commitSha, $import->commit_sha);
                $adoptedKari->refresh();
                self::assertSame('matched', $adoptedKari->reconcile_status);
                self::assertSame($import->id, $adoptedKari->reconcile_import_id);
                self::assertSame($commitSha, $adoptedKari->reconcile_commit_sha);

                $locations = $adoptedKari->locations()->where('import_id', $import->id)->get();
                self::assertCount(1, $locations);
                $location = $locations->sole();
                $run = GraphRun::latestPublished($import->id);
                self::assertNotNull($run);
                $links = DB::table('graph_kari_links')->where('graph_run_id', $run->id)
                    ->where('kari_location_id', $location->id)->get();
                self::assertCount(1, $links);
                self::assertSame('linked', $links->sole()->status);

                $map = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")
                    ->assertOk()->json('data');
                $reconciledCandidates = array_values(array_filter(
                    $map['candidates'],
                    static fn (array $row): bool => $row['constant_name'] === 'OPEN_HOUR'
                        && str_contains((string) ($row['full_line_quote'] ?? ''), '$hour > self::OPEN_HOUR'),
                ));
                self::assertCount(1, $reconciledCandidates);
                self::assertSame('adopted_reconciled', $reconciledCandidates[0]['overlap_reason']);
                self::assertSame('C-001', $reconciledCandidates[0]['overlaps_kari_code']);
                self::assertSame((int) $adopted['id'], $reconciledCandidates[0]['adopted_kari_id']);

                $this->actingAs($member)
                    ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$reconciledCandidates[0]['db_id']}/adopt", [
                        'description' => '再取込み後の同一採用確認',
                    ])
                    ->assertOk()
                    ->assertJsonPath('data.id', $adopted['id'])
                    ->assertJsonPath('data.code', 'C-001');

                self::assertSame($kariCount, Kari::query()->where('project_id', $project->id)->count());
                self::assertSame(1, Kari::query()->where('project_id', $project->id)->where('code', 'C-001')->count());
                self::assertSame(1, $adoptedKari->statusHistories()->count());
                self::assertSame($sourceEvidence, [
                    'source_candidate_id' => $adoptedKari->source_candidate_id,
                    'source_import_id' => $adoptedKari->source_import_id,
                    'source_commit_sha' => $adoptedKari->source_commit_sha,
                    'description' => $adoptedKari->description,
                    'reason' => $adoptedKari->reason,
                ]);
                self::assertSame($originalQ002, $overlappingKari->fresh()->getAttributes());
                self::assertEquals($originalQ002Location, DB::table('kari_locations')->where('id', $originalQ002Location->id)->sole());
                self::assertEquals($originalQ002Link, DB::table('graph_kari_links')->where('id', $originalQ002Link->id)->sole());
            }
        } finally {
            File::deleteDirectory($variant);
        }
    }

    public function test_missing_same_project_overlap_target_holds_without_exposing_another_project_kari(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $this->importFixture($project, $member, base_path('samples/reservation-app/unmarked'));
        $map = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        $candidate = $map['candidates'][0];
        self::assertTrue($candidate['g7_verified']);

        $otherProject = Project::factory()->create(['created_by' => $member->id]);
        $otherProject->members()->attach($member->id);
        $this->importFixture($otherProject, $member);
        $otherKari = Kari::query()->where('project_id', $otherProject->id)->where('code', 'Q-002')->sole();
        GraphReviewCandidate::query()->whereKey($candidate['db_id'])->update([
            'overlap_reason' => 'same_constant_kari_overlap',
            'overlaps_kari_code' => 'Q-002',
        ]);

        $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidate['db_id']}/adopt", [
                'description' => '別の未決事項',
                'reason' => '独立して確認する',
                'confirm_distinct' => true,
                'overlapping_kari_id' => $otherKari->id,
            ])
            ->assertConflict()
            ->assertJsonPath('reason', 'existing_kari_overlap')
            ->assertJsonPath('overlapping_kari_id', null)
            ->assertJsonPath('overlapping_kari_code', null)
            ->assertJsonPath('overlap_reason', 'same_constant_kari_overlap');

        self::assertSame(0, Kari::query()->where('project_id', $project->id)->count());
        self::assertSame(10, Kari::query()->where('project_id', $otherProject->id)->count());
        self::assertSame($otherKari->id, Kari::query()->where('project_id', $otherProject->id)->where('code', 'Q-002')->value('id'));
    }

    public function test_overlap_adoption_works_when_marker_comment_is_removed_and_current_location_remains(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $this->importFixture($project, $member, commitSha: str_repeat('a', 40));

        $variant = sys_get_temp_dir().'/emisys-327-marker-removed-'.uniqid();
        self::assertTrue(File::copyDirectory(base_path('samples/reservation-app/marked'), $variant));

        try {
            $rulesPath = $variant.'/app/ReservationRules.php';
            $source = (string) File::get($rulesPath);
            $markerLine = "    // KARI(Q-002): 営業時間を聞いていないので、ひとまず 9 時〜18 時にしている\n";
            self::assertStringContainsString($markerLine, $source);
            File::put($rulesPath, str_replace($markerLine, '', $source));

            $secondImport = $this->importFixture($project, $member, $variant, str_repeat('b', 40));
            self::assertSame(ImportStatus::Succeeded, $secondImport->status);

            $overlappingKari = Kari::query()->where('project_id', $project->id)->where('code', 'Q-002')->sole();
            $currentLocation = $overlappingKari->locations()->where('import_id', $secondImport->id)->sole();
            self::assertFalse((bool) $currentLocation->marker_present);

            $originalQ002 = $overlappingKari->getAttributes();
            $originalLocation = DB::table('kari_locations')->where('id', $currentLocation->id)->sole();
            $originalHistoryCount = $overlappingKari->statusHistories()->count();

            $candidate = $this->openHourOverlapCandidate($project, $member);
            self::assertSame($overlappingKari->id, $candidate['overlapping_kari_id']);

            $this->actingAs($member)
                ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidate['db_id']}/adopt", [
                    'description' => '目印消失後の未確認採用',
                ])
                ->assertConflict()
                ->assertJsonPath('reason', 'existing_kari_overlap')
                ->assertJsonPath('overlapping_kari_id', $overlappingKari->id)
                ->assertJsonPath('overlapping_kari_code', 'Q-002')
                ->assertJsonPath('overlap_reason', 'same_constant_kari_overlap');

            $reason = '目印削除後も別件として独立確認する';
            $this->actingAs($member)
                ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidate['db_id']}/adopt", [
                    'description' => '目印消失後の別用途採用',
                    'reason' => $reason,
                    'confirm_distinct' => true,
                    'overlapping_kari_id' => $overlappingKari->id,
                ])
                ->assertCreated()
                ->assertJsonPath('data.code', 'C-001')
                ->assertJsonPath('data.reason', $reason);

            self::assertSame($originalQ002, $overlappingKari->fresh()->getAttributes());
            self::assertEquals($originalLocation, DB::table('kari_locations')->where('id', $currentLocation->id)->sole());
            self::assertSame($originalHistoryCount, $overlappingKari->statusHistories()->count());
        } finally {
            File::deleteDirectory($variant);
        }
    }

    public function test_typed_constant_with_marker_triggers_overlap_confirmation(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $variant = sys_get_temp_dir().'/emisys-327-typed-const-'.uniqid();
        self::assertTrue(File::copyDirectory(base_path('samples/reservation-app/marked'), $variant));

        try {
            $rulesPath = $variant.'/app/ReservationRules.php';
            $source = (string) File::get($rulesPath);
            $closingBrace = strrpos($source, "\n}");
            self::assertNotFalse($closingBrace);
            $addition = "\n\n    // const COMMENT_ONLY = 1;\n"
                ."    // KARI(Q-011): 保管日数が未決なので仮に 14 日にしている\n"
                ."    public const int DAYS = 14;\n\n"
                ."    public function isRetentionExpired(int \$days): bool\n"
                ."    {\n"
                .'        return $days > self::DAYS;'."\n"
                .'    }';
            File::put($rulesPath, substr($source, 0, $closingBrace).$addition.substr($source, $closingBrace));

            $import = $this->importFixture($project, $member, $variant, str_repeat('a', 40));
            self::assertSame(ImportStatus::Succeeded, $import->status);

            $overlappingKari = Kari::query()->where('project_id', $project->id)->where('code', 'Q-011')->sole();
            $map = $this->actingAs($member)
                ->getJson("/api/projects/{$project->id}/structure-map")
                ->assertOk()
                ->json('data');
            $matches = array_values(array_filter(
                $map['candidates'],
                static fn (array $row): bool => $row['constant_name'] === 'DAYS',
            ));
            self::assertCount(1, $matches);
            $candidate = $matches[0];

            self::assertSame('same_constant_kari_overlap', $candidate['overlap_reason']);
            self::assertSame('Q-011', $candidate['overlaps_kari_code']);
            self::assertSame($overlappingKari->id, $candidate['overlapping_kari_id']);
            self::assertFalse($candidate['counts_as_new']);

            $this->actingAs($member)
                ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidate['db_id']}/adopt", [
                    'description' => '型付き定数の未確認採用',
                ])
                ->assertConflict()
                ->assertJsonPath('reason', 'existing_kari_overlap')
                ->assertJsonPath('overlapping_kari_id', $overlappingKari->id)
                ->assertJsonPath('overlapping_kari_code', 'Q-011')
                ->assertJsonPath('overlap_reason', 'same_constant_kari_overlap');

            $reason = '保管期限とは別の用途として確認する';
            $this->actingAs($member)
                ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidate['db_id']}/adopt", [
                    'description' => '型付き定数の別用途採用',
                    'reason' => $reason,
                    'confirm_distinct' => true,
                    'overlapping_kari_id' => $overlappingKari->id,
                ])
                ->assertCreated()
                ->assertJsonPath('data.code', 'C-001')
                ->assertJsonPath('data.reason', $reason);
        } finally {
            File::deleteDirectory($variant);
        }
    }
}

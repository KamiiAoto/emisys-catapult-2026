<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Jobs\RunImport;
use App\Models\Import;
use App\Models\Kari;
use App\Models\Project;
use App\Models\User;
use App\Services\GithubRepository;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * PR-C 単独検証（PR-D の質問生成器・デモ Seeder・外部 API なし）:
 * 1. 目印なし候補の明示採用（G7 検証・最新版の照合・由来区別・誤警告なし）
 * 2. 重複採用の冪等性（200）および古い取込み版の候補採用拒否（409 version_mismatch）
 * 3. 同一行の別候補（OPEN_HOUR / CLOSE_HOUR / 0）の独立性維持
 * 4. 採用 → 手書き質問 → ローカル送信 → 架空回答 → impact_guide（auto_code_modified=false）
 *    → コード修正 → 再取込み（重複登録なし・changed_matched・answered と fixed の独立管理）→ 反映確認（fixed）
 * 5. 再取込み時の複数一致（ambiguous_hold）および条件消失（not_found_hold）の明示保留
 */
final class PrCCandidateAdoptionAndReconcileTest extends TestCase
{
    use DatabaseMigrations;

    private function runFixtureImport(Project $project, User $member, string $sourceDir, string $sha): Import
    {
        $import = Import::factory()->create([
            'project_id' => $project->id,
            'imported_by' => $member->id,
            'status' => ImportStatus::Processing,
        ]);

        $this->mock(GithubRepository::class, function ($mock) use ($sourceDir, $sha): void {
            $mock->shouldReceive('download')->once()->andReturnUsing(function ($url, $token, $dir) use ($sourceDir, $sha): array {
                $root = $dir.'/source';
                self::assertTrue(File::copyDirectory($sourceDir, $root));

                return ['root' => $root, 'commit_sha' => $sha];
            });
            $mock->shouldReceive('compare')->andReturn(null);
        });

        app()->call([new RunImport($import->id), 'handle']);

        return $import->refresh();
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return array<string, mixed>|null
     */
    private function findCandidate(array $candidates, string $file, string $token, string $operator): ?array
    {
        foreach ($candidates as $c) {
            if (($c['file'] ?? '') === $file
                && (string) ($c['token'] ?? '') === $token
                && (string) ($c['operator'] ?? '') === $operator) {
                return $c;
            }
        }

        return null;
    }

    public function test_adopt_answer_modify_reimport_reconcile_and_duplicate_or_stale_guards(): void
    {
        $unmarked = base_path('samples/reservation-app/unmarked');
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);

        // 1. Import #1 (C4 unmarked) — zero auto-created KARIs
        $import1 = $this->runFixtureImport($project, $member, $unmarked, str_repeat('1', 40));
        self::assertSame(ImportStatus::Succeeded, $import1->status);
        self::assertSame(0, Kari::query()->where('project_id', $project->id)->count());

        $map1 = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        $openCand = $this->findCandidate($map1['candidates'], 'app/ReservationRules.php', 'self::OPEN_HOUR', '<');
        $closeCand = $this->findCandidate($map1['candidates'], 'app/ReservationRules.php', 'self::CLOSE_HOUR', '>');
        self::assertNotNull($openCand);
        self::assertNotNull($closeCand);

        // 2. Adopt OPEN_HOUR -> C-001 (candidate_adopted, no false marker warning)
        $adopted = $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$openCand['db_id']}/adopt", [
                'description' => '受付開始時刻が未決のため、ひとまず 9 時としている',
                'reason' => '目印なし候補から採用',
            ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'C-001')
            ->assertJsonPath('data.source_type', Kari::SOURCE_CANDIDATE_ADOPTED)
            ->assertJsonPath('data.warnings', [])
            ->assertJsonPath('data.impact_guide.auto_code_modified', false)
            ->json('data');
        $kariId = (int) $adopted['id'];

        // Duplicate adoption is idempotent (200, same C-001)
        $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$openCand['db_id']}/adopt", [
                'description' => '重複採用テスト',
            ])
            ->assertOk()
            ->assertJsonPath('data.id', $kariId)
            ->assertJsonPath('data.code', 'C-001');
        self::assertSame(1, Kari::query()->where('project_id', $project->id)->count());

        // 3. Manual draft -> send locally -> customer answer
        $draft = $this->actingAs($member)
            ->postJson("/api/karis/{$kariId}/questions", [
                'body' => '受付の正式な開始時刻をご教示ください。',
                'options' => [['body' => '10 時から']],
            ])
            ->assertCreated()
            ->json('data');

        $sent = $this->actingAs($member)
            ->postJson("/api/questions/{$draft['id']}/send", [
                'draft_version' => $draft['draft_version'],
            ])
            ->assertOk()
            ->json('data');
        $token = basename((string) parse_url((string) $sent['answer_url'], PHP_URL_PATH));

        $this->postJson("/api/answer/{$token}", [
            'body' => '正式な開始時刻は 10 時です。',
            'respondent_name' => 'テスト担当者',
        ])->assertCreated();

        $detailAnswered = $this->actingAs($member)->getJson("/api/karis/{$kariId}")->assertOk()->json('data');
        self::assertSame('answered', $detailAnswered['status']);
        self::assertSame('candidate_adopted', $detailAnswered['source_type']);
        self::assertSame([], $detailAnswered['warnings']);
        self::assertFalse($detailAnswered['impact_guide']['auto_code_modified']);
        self::assertStringContainsString('10 時', (string) $detailAnswered['impact_guide']['answer_summary']);

        // 4. Developer modifies OPEN_HOUR 9 -> 10 and re-imports (#2)
        $tmp2 = sys_get_temp_dir().'/emisys-prc-v2-'.uniqid();
        self::assertTrue(File::copyDirectory($unmarked, $tmp2));
        try {
            $rules = $tmp2.'/app/ReservationRules.php';
            File::put($rules, str_replace('public const OPEN_HOUR = 9;', 'public const OPEN_HOUR = 10;', (string) File::get($rules)));
            $import2 = $this->runFixtureImport($project, $member, $tmp2, str_repeat('2', 40));
            self::assertSame(ImportStatus::Succeeded, $import2->status);
        } finally {
            File::deleteDirectory($tmp2);
        }

        // Stale candidate from import #1 MUST be rejected with 409 version_mismatch
        $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$closeCand['db_id']}/adopt", [
                'description' => '古い版の候補採用試行',
            ])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'version_mismatch');

        // Reconciled C-001: NO duplicate KARI, changed_matched, still 'answered' (NOT auto-fixed!)
        self::assertSame(1, Kari::query()->where('project_id', $project->id)->count());
        $detailReconciled = $this->actingAs($member)->getJson("/api/karis/{$kariId}")->assertOk()->json('data');
        self::assertSame('changed_matched', $detailReconciled['reconcile_status']);
        self::assertSame('answered', $detailReconciled['status']);
        self::assertSame([], $detailReconciled['warnings']);

        // CLOSE_HOUR on same line remains independent in import #2
        $map2 = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        $openV2 = $this->findCandidate($map2['candidates'], 'app/ReservationRules.php', 'self::OPEN_HOUR', '<');
        $closeV2 = $this->findCandidate($map2['candidates'], 'app/ReservationRules.php', 'self::CLOSE_HOUR', '>');
        self::assertNotNull($openV2);
        self::assertNotNull($closeV2);
        self::assertSame($kariId, $openV2['adopted_kari_id']);
        self::assertFalse($openV2['counts_as_new']);
        self::assertNull($closeV2['adopted_kari_id']);
        self::assertTrue($closeV2['counts_as_new']);

        // Developer explicitly confirms code reflection -> fixed
        $this->actingAs($member)
            ->patchJson("/api/karis/{$kariId}/status", ['status' => KariStatus::Fixed->value])
            ->assertOk()
            ->assertJsonPath('data.status', 'fixed');

        // 5. Re-import with 2 identical OPEN_HOUR < comparisons -> ambiguous_hold
        $tmp3 = sys_get_temp_dir().'/emisys-prc-v3-'.uniqid();
        self::assertTrue(File::copyDirectory($unmarked, $tmp3));
        try {
            $rules = $tmp3.'/app/ReservationRules.php';
            $src = (string) File::get($rules);
            $src = str_replace(
                'return $errors;',
                "if (\$startHour < self::OPEN_HOUR) { \$errors[] = 'dup'; }\n        return \$errors;",
                $src,
            );
            File::put($rules, $src);
            $this->runFixtureImport($project, $member, $tmp3, str_repeat('3', 40));
        } finally {
            File::deleteDirectory($tmp3);
        }
        self::assertSame('ambiguous_hold', Kari::query()->findOrFail($kariId)->reconcile_status);

        // 6. Re-import with OPEN_HOUR < removed -> not_found_hold
        $tmp4 = sys_get_temp_dir().'/emisys-prc-v4-'.uniqid();
        self::assertTrue(File::copyDirectory($unmarked, $tmp4));
        try {
            $rules = $tmp4.'/app/ReservationRules.php';
            File::put($rules, str_replace('$startHour < self::OPEN_HOUR || ', '', (string) File::get($rules)));
            $this->runFixtureImport($project, $member, $tmp4, str_repeat('4', 40));
        } finally {
            File::deleteDirectory($tmp4);
        }
        self::assertSame('not_found_hold', Kari::query()->findOrFail($kariId)->reconcile_status);
    }

    public function test_marked_kari_path_and_pr_b_defaults_remain_intact(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);

        $this->runFixtureImport($project, $member, base_path('samples/reservation-app/marked'), str_repeat('m', 40));
        $q001 = Kari::query()->where('project_id', $project->id)->where('code', 'Q-001')->firstOrFail();
        self::assertSame(Kari::SOURCE_MARKER, $q001->source_type);

        $map = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        self::assertSame('app/*.php', $map['coverage']['scope']);
        self::assertFalse($map['role_classifier_meta']['include_pretrained']);
        self::assertSame(0, $map['role_classifier_meta']['synthetic_training_count']);
    }
}

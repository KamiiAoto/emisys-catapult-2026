<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Enums\ImportStatus;
use App\Jobs\RunImport;
use App\Models\Import;
use App\Models\Kari;
use App\Models\Project;
use App\Models\ReviewPrecedent;
use App\Models\User;
use App\Services\GithubRepository;
use Database\Seeders\PretrainedRoleModelSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * 事前学習済み初期構造認識器の再現・業務分離評価（正答・誤認・保留）・比較UI API・運用更新検証。
 *
 * - dataset/role_pretrain/train/ (50候補: Booking/Warehouse/Subscription/Clinic) のみから
 *   pretrained_model.json を生成し、eval/ (24候補: Manufacturing/Transit) は一切学習に使わない。
 * - 人工教師（synthetic_pretrain）と開発者確認（human）の出典を区別する。
 * - 人工事例由来の推定で仮置き確定・除外を自動化しない。外部 API 0 件。
 */
final class PretrainedRoleModelTest extends TestCase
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

    public function test_pretrained_model_build_disjoint_eval_comparison_and_live_human_override(): void
    {
        // 1. Build reusable pretrained_model.json strictly from train/ PHP
        $this->artisan('role:pretrain')->assertExitCode(0);
        $artifactPath = base_path('dataset/role_pretrain/pretrained_model.json');
        self::assertFileExists($artifactPath);

        /** @var array<string, mixed> $artifact */
        $artifact = json_decode((string) file_get_contents($artifactPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('synthetic_pretrain', $artifact['source_origin']);
        self::assertSame(52, $artifact['total_train_labeled']);
        self::assertSame(5, $artifact['unknown_examples_excluded_from_positive_training']);
        self::assertNotContains('Manufacturing', array_column($artifact['examples'], 'domain'));
        self::assertNotContains('Transit', array_column($artifact['examples'], 'domain'));

        // 2. Setup isolated project & import strictly unseen eval/ PHP
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);

        $evalDir = base_path('dataset/role_pretrain/eval');
        $this->runFixtureImport($project, $member, $evalDir, str_repeat('e', 40));

        // 3. Seed pretrained initial model (idempotent!) with synthetic_pretrain provenance
        $seeder = new PretrainedRoleModelSeeder;
        $seeder->run($project->id);
        $seeder->run($project->id);
        self::assertSame(52, ReviewPrecedent::query()->where('role_source', 'synthetic_pretrain')->count());
        self::assertSame(0, ReviewPrecedent::query()->where('role_source', 'synthetic_pretrain')->where('candidate_disposition', 'accepted_as_kari')->count());

        // 4. Compare WITH vs WITHOUT pretraining through the real structure-map API
        $mapWithout = $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map?include_pretrained=0")
            ->assertOk()
            ->json('data');
        $mapWith = $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map?include_pretrained=1")
            ->assertOk()
            ->json('data');

        self::assertSame(0, $mapWithout['role_classifier_meta']['comparison']['without_pretrained_known_count']);
        self::assertGreaterThan(0, $mapWith['role_classifier_meta']['comparison']['with_pretrained_known_count']);
        self::assertSame(52, $mapWith['role_classifier_meta']['synthetic_training_count']);
        self::assertSame(0, $mapWith['role_classifier_meta']['human_training_count']);

        /** @var array<string, mixed> $manifest */
        $manifest = json_decode((string) file_get_contents(base_path('dataset/role_pretrain/manifest.json')), true, 512, JSON_THROW_ON_ERROR);
        $evalLabels = $manifest['eval'];

        $metrics = [
            'without' => ['correct' => 0, 'wrong' => 0, 'abstained' => 0],
            'rule' => ['correct' => 0, 'wrong' => 0, 'abstained' => 0],
            'pretrained' => ['correct' => 0, 'wrong' => 0, 'abstained' => 0],
        ];

        $byKey = static function (array $candidates, string $file, string $kind, string $op, string $token, int $line): ?array {
            foreach ($candidates as $c) {
                if (($c['file'] ?? '') === $file
                    && ($c['match_kind'] ?? '') === $kind
                    && ($c['operator'] ?? '') === $op
                    && ($c['token'] ?? '') === $token
                    && (int) ($c['start_line'] ?? 0) === $line) {
                    return $c;
                }
            }

            return null;
        };

        foreach ($evalLabels as $label) {
            $cWith = $byKey($mapWith['candidates'], $label['file'], $label['match_kind'], $label['operator'], $label['token'], (int) $label['line']);
            $cWithout = $byKey($mapWithout['candidates'], $label['file'], $label['match_kind'], $label['operator'], $label['token'], (int) $label['line']);
            self::assertNotNull($cWith, 'Missing eval candidate: '.json_encode($label));
            self::assertNotNull($cWithout);

            $exp = (string) $label['role'];
            $pWithout = (string) $cWithout['role_prediction']['predicted_role'];
            $pRule = (string) $cWith['role_prediction']['baseline_role'];
            $pWith = (string) $cWith['role_prediction']['predicted_role'];

            foreach (['without' => $pWithout, 'rule' => $pRule, 'pretrained' => $pWith] as $sys => $pred) {
                if ($exp === 'unknown') {
                    if ($pred === 'unknown') {
                        $metrics[$sys]['abstained']++;
                    } else {
                        $metrics[$sys]['wrong']++;
                    }
                } elseif ($pred === $exp) {
                    $metrics[$sys]['correct']++;
                } elseif ($pred === 'unknown') {
                    $metrics[$sys]['abstained']++;
                } else {
                    $metrics[$sys]['wrong']++;
                }
            }

            fwrite(STDOUT, sprintf(
                "PRE %s:%d %s expected=%s rule=%s without=%s with=%s status=%s conf=%.3f\n",
                basename($label['file']),
                $label['line'],
                $label['token'],
                $exp,
                $pRule,
                $pWithout,
                $pWith,
                $cWith['role_prediction']['confidence_status'],
                $cWith['role_prediction']['confidence'],
            ));

            self::assertFalse($cWith['role_prediction']['auto_confirmed']);
            self::assertFalse($cWith['confirmed_kari']);
        }

        fwrite(STDOUT, sprintf(
            "METRICS(24 eval, 4 unknown) without=%s rule=%s pretrained=%s\n",
            json_encode($metrics['without']),
            json_encode($metrics['rule']),
            json_encode($metrics['pretrained']),
        ));

        // Pretrained model must achieve far higher correct rate than without/rule and zero auto-created KARIs
        self::assertGreaterThan($metrics['rule']['correct'], $metrics['pretrained']['correct']);
        self::assertSame(0, $metrics['without']['correct']);
        self::assertSame(0, Kari::query()->where('project_id', $project->id)->count());

        // 5. Operational human correction & feedback update prediction + precedent ranking without mutating provenance!
        $targetCand = $byKey($mapWith['candidates'], 'app/KilnOperations.php', 'direct', '<=', 'self::PRESS_LOAD_A', 59);
        self::assertNotNull($targetCand);
        $topSynthetic = $targetCand['precedent_match']['matched_precedents'][0] ?? null;
        self::assertNotNull($topSynthetic);
        self::assertSame('synthetic_pretrain', $topSynthetic['role_source']);

        // Record human precedent + mark not_helpful on synthetic precedent
        $humanPrecedent = $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$targetCand['db_id']}/precedents", [
                'title' => '[運用確認] プレス負荷上限の実案件判断',
                'value_role' => 'upper_limit',
                'candidate_disposition' => 'accepted_as_kari',
                'spec_decision_status' => 'confirmed',
                'code_reflection_status' => 'not_reflected',
                'effective_evidence_types' => ['運用確認メモ'],
                'conditions_to_verify' => ['実際の負荷上限と単位を確認'],
                'is_shared_pattern' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.role_source', 'human')
            ->assertJsonPath('data.is_synthetic', false)
            ->json('data');

        $this->actingAs($member)->patchJson("/api/projects/{$project->id}/precedents/{$topSynthetic['id']}", [
            'feedback' => ['verdict' => 'not_helpful'],
        ])->assertOk();

        $mapUpdated = $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map?include_pretrained=1")
            ->assertOk()
            ->json('data');
        self::assertSame(52, $mapUpdated['role_classifier_meta']['synthetic_training_count']);
        self::assertSame(1, $mapUpdated['role_classifier_meta']['human_training_count']);

        $afterTarget = $byKey($mapUpdated['candidates'], 'app/KilnOperations.php', 'direct', '<=', 'self::PRESS_LOAD_A', 59);
        self::assertNotNull($afterTarget);
        self::assertSame($humanPrecedent['id'], $afterTarget['precedent_match']['matched_precedents'][0]['id']);
        self::assertSame('human', $afterTarget['precedent_match']['matched_precedents'][0]['role_source']);
    }
}

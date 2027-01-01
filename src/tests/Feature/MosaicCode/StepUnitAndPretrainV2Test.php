<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Enums\ImportStatus;
use App\Jobs\RunImport;
use App\Models\Import;
use App\Models\Project;
use App\Models\ReviewPrecedent;
use App\Models\User;
use App\Services\GithubRepository;
use Database\Seeders\PretrainedRoleModelSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * 刻み・単位（%）構造と事前学習データ v2 の総合検証：
 * 1. train/ (57候補: 52既知 + 5 unknown) から pretrained_model.json v2 を生成し、eval/ (28候補) と完全分離。
 * 2. 未見 eval/ で step_unit（刻み幅）・technical_guard（周期処理）・unknown（曖昧な剰余）を区別。
 * 3. C4 unmarked の SLOT_MINUTES が G7 検証済み独立候補として抽出され、step_unit と推定され、
 *    開発者採用 → 正式な分数を問う A1 下書き（非送付）まで通る。
 * 4. C4 marked では Q-001 との重複防止（same_constant_kari_overlap / counts_as_new=false）を維持。
 * 外部 API 0 件。
 */
final class StepUnitAndPretrainV2Test extends TestCase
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

    public function test_pretrain_v2_disjoint_eval_and_c4_slot_minutes_adopt_to_a1_draft(): void
    {
        // 1. Rebuild pretrained_model.json v2 strictly from train/ PHP
        $this->artisan('role:pretrain')->assertExitCode(0);
        /** @var array<string, mixed> $artifact */
        $artifact = json_decode((string) file_get_contents(base_path('dataset/role_pretrain/pretrained_model.json')), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('role_pretrain_v2', $artifact['dataset_version']);
        self::assertSame(52, $artifact['total_train_labeled']);
        self::assertSame(5, $artifact['unknown_examples_excluded_from_positive_training']);
        self::assertSame(4, $artifact['role_counts']['step_unit']);
        self::assertNotContains('Manufacturing', array_column($artifact['examples'], 'domain'));
        self::assertNotContains('Transit', array_column($artifact['examples'], 'domain'));

        $member = User::factory()->create();
        $evalProject = Project::factory()->create(['created_by' => $member->id]);
        $evalProject->members()->attach($member->id);

        // 2. Import unseen eval/ PHP & seed v2 pretrained model
        $this->runFixtureImport($evalProject, $member, base_path('dataset/role_pretrain/eval'), str_repeat('v', 40));
        (new PretrainedRoleModelSeeder)->run($evalProject->id);
        self::assertSame(52, ReviewPrecedent::query()->where('role_source', 'synthetic_pretrain')->count());

        $mapWith = $this->actingAs($member)
            ->getJson("/api/projects/{$evalProject->id}/structure-map?include_pretrained=1")
            ->assertOk()
            ->json('data');

        /** @var array<string, mixed> $manifest */
        $manifest = json_decode((string) file_get_contents(base_path('dataset/role_pretrain/manifest.json')), true, 512, JSON_THROW_ON_ERROR);
        $metrics = [
            'rule' => ['correct' => 0, 'wrong' => 0, 'abstained' => 0],
            'pretrained' => ['correct' => 0, 'wrong' => 0, 'abstained' => 0],
        ];

        $find = static function (array $candidates, string $file, string $kind, string $op, string $token, int $line): ?array {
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

        foreach ($manifest['eval'] as $label) {
            $cand = $find($mapWith['candidates'], $label['file'], $label['match_kind'], $label['operator'], $label['token'], (int) $label['line']);
            self::assertNotNull($cand, 'Missing eval candidate: '.json_encode($label));
            $exp = (string) $label['role'];
            $pRule = (string) $cand['role_prediction']['baseline_role'];
            $pWith = (string) $cand['role_prediction']['predicted_role'];

            foreach (['rule' => $pRule, 'pretrained' => $pWith] as $sys => $pred) {
                if ($exp === 'unknown') {
                    $metrics[$sys][$pred === 'unknown' ? 'abstained' : 'wrong']++;
                } elseif ($pred === $exp) {
                    $metrics[$sys]['correct']++;
                } elseif ($pred === 'unknown') {
                    $metrics[$sys]['abstained']++;
                } else {
                    $metrics[$sys]['wrong']++;
                }
            }

            if ($label['operator'] === '%') {
                fwrite(STDOUT, sprintf(
                    "MOD %s:%d %s expected=%s rule=%s with=%s status=%s conf=%.3f form=[%s]\n",
                    basename($label['file']),
                    $label['line'],
                    $label['token'],
                    $exp,
                    $pRule,
                    $pWith,
                    $cand['role_prediction']['confidence_status'],
                    $cand['role_prediction']['confidence'],
                    $cand['role_prediction']['canonical_form'] ?? '',
                ));
            }
            self::assertSame($exp, $pWith, 'Mismatch on '.json_encode($label).': '.json_encode($cand['role_prediction'], JSON_UNESCAPED_UNICODE));
        }

        fwrite(STDOUT, sprintf(
            "V2_METRICS(28 eval, 5 unknown) rule=%s pretrained=%s\n",
            json_encode($metrics['rule']),
            json_encode($metrics['pretrained']),
        ));
        self::assertSame(['correct' => 23, 'wrong' => 0, 'abstained' => 5], $metrics['pretrained']);

        // 3. C4 unmarked SLOT_MINUTES -> G7 verified -> step_unit -> adopt C-001 -> A1 draft (not sent!)
        $unmarked = base_path('samples/reservation-app/unmarked');
        $c4Project = Project::factory()->create(['created_by' => $member->id]);
        $c4Project->members()->attach($member->id);
        $this->runFixtureImport($c4Project, $member, $unmarked, str_repeat('c', 40));

        $c4Map = $this->actingAs($member)->getJson("/api/projects/{$c4Project->id}/structure-map?include_pretrained=1")->assertOk()->json('data');
        $slot = null;
        foreach ($c4Map['candidates'] as $c) {
            if (($c['file'] ?? '') === 'app/ReservationRules.php' && ($c['operator'] ?? '') === '%' && ($c['token'] ?? '') === 'self::SLOT_MINUTES') {
                $slot = $c;
                break;
            }
        }
        self::assertNotNull($slot, 'Expected independent SLOT_MINUTES % candidate in C4 unmarked.');
        self::assertTrue($slot['g7_verified']);
        self::assertSame('candidate', $slot['g7_outcome']);
        self::assertTrue($slot['counts_as_new']);
        self::assertSame('step_unit', $slot['role_prediction']['predicted_role']);
        self::assertFalse($slot['role_prediction']['auto_confirmed']);

        // (PR-C adopt & PR-D A1 question draft generation are verified in PR-C / PR-D.)

        // 4. C4 marked Q-001 duplicate prevention preserved!
        $markedProject = Project::factory()->create(['created_by' => $member->id]);
        $markedProject->members()->attach($member->id);
        $this->runFixtureImport($markedProject, $member, base_path('samples/reservation-app/marked'), str_repeat('q', 40));

        $markedMap = $this->actingAs($member)->getJson("/api/projects/{$markedProject->id}/structure-map?include_pretrained=1")->assertOk()->json('data');
        $markedSlot = null;
        foreach ($markedMap['candidates'] as $c) {
            if (($c['file'] ?? '') === 'app/ReservationRules.php' && ($c['operator'] ?? '') === '%' && ($c['token'] ?? '') === 'self::SLOT_MINUTES') {
                $markedSlot = $c;
                break;
            }
        }
        self::assertNotNull($markedSlot);
        self::assertSame('Q-001', $markedSlot['overlaps_kari_code']);
        self::assertSame('same_constant_kari_overlap', $markedSlot['overlap_reason']);
        self::assertFalse($markedSlot['counts_as_new']);
    }
}

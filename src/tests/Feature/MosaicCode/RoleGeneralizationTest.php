<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Enums\ImportStatus;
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
 * 実際の PHP 原文を通常の取込み経路（RunImport → ImportedGraphLinker → StructuralContextAnalyzer → LocalRoleClassifier）
 * に通した汎化評価（教師ラベル事前入力なし）。
 *
 * 学習用 PHP（予約・倉庫・運用ガード）から人間ラベル付き事例を API 保存し、
 * 分離した未見 PHP（Plant：反転比較・変数経由・条件分割・1-hopメソッド呼出・ハードネガティブ・未解析外部呼出し）で
 * 固定規則 / 旧 v1 kNN / 改善版 v2 の差を比較する。外部API 0件。
 */
final class RoleGeneralizationTest extends TestCase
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
    private function findBySymbol(array $candidates, string $symbol): ?array
    {
        foreach ($candidates as $c) {
            if ((string) ($c['token'] ?? '') === $symbol) {
                return $c;
            }
        }

        return null;
    }

    public function test_real_php_generalization_across_reversed_split_and_method_call_expressions(): void
    {
        $trainDir = base_path('tests/Fixtures/RoleGeneralization/train');
        $evalDir = base_path('tests/Fixtures/RoleGeneralization/eval');

        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);

        // --- 1. Import training PHP repo via normal RunImport pipeline & save human-labeled precedents ---
        $this->runFixtureImport($project, $member, $trainDir, str_repeat('a', 40));
        $trainMap = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        self::assertSame('succeeded', $trainMap['analysis_status']);

        $labels = [
            'self::RESERVATION_CAP' => ['role' => 'upper_limit', 'title' => '[予約] 同時予約数上限'],
            'self::OPEN_AT' => ['role' => 'time_boundary', 'title' => '[予約] 開始時刻境界'],
            'self::MIN_GUESTS' => ['role' => 'lower_limit', 'title' => '[予約] 最小人数'],
            'self::BAY_LIMIT' => ['role' => 'upper_limit', 'title' => '[倉庫] レーン上限(例外)'],
            'self::GATE_OPEN' => ['role' => 'time_boundary', 'title' => '[倉庫] 入庫開始時刻'],
            'self::CRATE_FLOOR' => ['role' => 'lower_limit', 'title' => '[倉庫] 最小パレット'],
            'self::LOOP_STOP' => ['role' => 'technical_guard', 'title' => '[運用] 再試行ループガード'],
            'self::MUTE_TIME' => ['role' => 'technical_guard', 'title' => '[運用] 抑止時刻ガード'],
        ];

        $savedCount = 0;
        foreach ($labels as $sym => $meta) {
            $cand = $this->findBySymbol($trainMap['candidates'], $sym);
            self::assertNotNull($cand, "Training candidate {$sym} not extracted from real PHP!");
            $this->actingAs($member)
                ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$cand['db_id']}/precedents", [
                    'title' => $meta['title'],
                    'value_role' => $meta['role'],
                    'candidate_disposition' => 'accepted_as_kari',
                    'spec_decision_status' => 'confirmed',
                    'code_reflection_status' => 'not_reflected',
                    'effective_evidence_types' => ['実PHP確認'],
                    'conditions_to_verify' => ['対象版で境界条件を確認'],
                    'is_shared_pattern' => true,
                ])
                ->assertCreated();
            $savedCount++;
        }
        self::assertSame(8, $savedCount);

        // --- 2. Import completely unseen Plant PHP repo (separate project sharing the learned patterns!) ---
        $evalProject = Project::factory()->create(['created_by' => $member->id]);
        $evalProject->members()->attach($member->id);
        $this->runFixtureImport($evalProject, $member, $evalDir, str_repeat('b', 40));

        $evalMap = $this->actingAs($member)->getJson("/api/projects/{$evalProject->id}/structure-map")->assertOk()->json('data');
        self::assertSame('succeeded', $evalMap['analysis_status']);
        self::assertFalse($evalMap['source_parsed_on_read']);

        $expected = [
            'self::PRESS_LOAD_A' => 'upper_limit',     // E1: reversed comparison
            'self::TANK_LEVEL_B' => 'upper_limit',     // E2: var-hop + split bool condition
            'self::STAGE_VAL_C' => 'upper_limit',      // E3: 1-hop intra-class method call + throw (combined features!)
            'self::SHIFT_BELL_A' => 'time_boundary',   // E4: reversed time boundary
            'self::LOT_BASE_K' => 'lower_limit',       // E5: reversed lower limit
            'self::PLC_PULSE_N' => 'technical_guard',  // E6: hard negative (same value 10 as E1!)
            'self::MODE_SIG_Q' => 'unknown',           // E7: ambiguous bare equality
            'self::FACTOR_Z' => 'unknown',             // E8: unresolved external method call
        ];

        $ruleCorrect = 0;
        $v1Correct = 0;
        $v2Correct = 0;

        foreach ($expected as $sym => $expRole) {
            $cand = $this->findBySymbol($evalMap['candidates'], $sym);
            self::assertNotNull($cand, "Unseen candidate {$sym} not extracted from real PHP!");
            $rp = $cand['role_prediction'];
            $unresolvedCodes = array_column($rp['unresolved_relations'] ?? [], 'code');

            if ($rp['baseline_role'] === $expRole) {
                $ruleCorrect++;
            }
            if ($rp['v1_knn_role'] === $expRole) {
                $v1Correct++;
            }
            if ($rp['predicted_role'] === $expRole) {
                $v2Correct++;
            }

            fwrite(STDOUT, sprintf(
                "GEN %s expected=%s rule=%s v1=%s v2=%s status=%s conf=%.3f sim=%.3f llr=%.3f unresolved=[%s] form=[%s]\n",
                $sym,
                $expRole,
                $rp['baseline_role'],
                $rp['v1_knn_role'],
                $rp['predicted_role'],
                $rp['confidence_status'],
                $rp['confidence'],
                $rp['top_similarity'],
                $rp['combined_log_odds'],
                implode(',', $unresolvedCodes),
                $rp['canonical_form'] ?? '',
            ));

            self::assertSame($expRole, $rp['predicted_role'], "Failed on {$sym}: ".json_encode($rp, JSON_UNESCAPED_UNICODE));
            self::assertFalse($rp['auto_confirmed']);
            self::assertFalse($rp['confirmed_kari']);
            self::assertTrue($rp['requires_human_confirmation']);
        }

        // E8 MUST explicitly surface peer_method_body_unresolved
        $e8 = $this->findBySymbol($evalMap['candidates'], 'self::FACTOR_Z');
        self::assertNotNull($e8);
        self::assertContains('peer_method_body_unresolved', array_column($e8['role_prediction']['unresolved_relations'], 'code'));

        // E2 MUST have followed split bool variable & extracted var-hop + error list effect!
        $e2 = $this->findBySymbol($evalMap['candidates'], 'self::TANK_LEVEL_B');
        self::assertNotNull($e2);
        self::assertSame('local_var_hop', $e2['match_kind']);
        self::assertArrayHasKey('cond_split_via_bool_var', $e2['structural_features_json']);
        self::assertArrayHasKey('effect_appends_list', $e2['structural_features_json']);

        // E1 (reversed <=) and E2 (normal >=) must share the SAME canonical direction!
        $e1 = $this->findBySymbol($evalMap['candidates'], 'self::PRESS_LOAD_A');
        self::assertNotNull($e1);
        self::assertArrayHasKey('cmp_dir:at_or_above_threshold', $e1['structural_features_json']);
        self::assertArrayHasKey('cmp_dir:at_or_above_threshold', $e2['structural_features_json']);

        // v2 MUST outperform rule baseline AND must never auto-create KARIs
        fwrite(STDOUT, sprintf("SUMMARY rule=%d/8 v1=%d/8 v2=%d/8\n", $ruleCorrect, $v1Correct, $v2Correct));
        self::assertGreaterThan($ruleCorrect, $v2Correct);
        self::assertSame(0, Kari::query()->where('project_id', $evalProject->id)->count());

        // Auxiliary integration check: PrecedentMatcher uses v2 prediction softly (aux_predicted_role) when rule was unknown
        $e1MatchReasons = $e1['precedent_match']['matched_precedents'][0]['match_reasons'] ?? [];
        self::assertContains('aux_predicted_role:upper_limit(+2)', $e1MatchReasons);
        self::assertFalse($e1['precedent_match']['facts_transferable']);
        self::assertFalse($e1['precedent_match']['auto_confirmed']);
    }
}

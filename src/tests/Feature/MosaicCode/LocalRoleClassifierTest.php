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
use App\MosaicCode\Precedents\LocalRoleClassifier;
use App\MosaicCode\Precedents\PrecedentStructureExtractor;
use App\MosaicCode\Precedents\StructuralRoleFeatureExtractor;
use App\Services\GithubRepository;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * 業務分離（予約・倉庫で学習 → 未見の工場で評価）での軽量近傍分類器検証。
 * 同じ数値（10, 30）や同じ時刻（09:00）でも役割が異なる例を含み、
 * 学習前後（0件 → 教師事例追加後）と既存固定規則との比較、低信頼時の unknown 維持、
 * および構造マップ API での登録・訂正→再推定の一連動作を確認する。外部API 0件。
 */
final class LocalRoleClassifierTest extends TestCase
{
    use DatabaseMigrations;

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array{called_by?: list<string>, calls?: list<string>}  $relations
     */
    private function makePrecedent(
        Project $project,
        string $title,
        string $role,
        array $candidate,
        array $relations = [],
    ): ReviewPrecedent {
        $sig = (new PrecedentStructureExtractor)->extract($candidate);
        $sig['value_role'] = $role;
        $features = (new StructuralRoleFeatureExtractor)->extract($candidate, $relations);

        return ReviewPrecedent::query()->create([
            'project_id' => $project->id,
            'title' => $title,
            'is_shared_pattern' => true,
            'is_synthetic' => true,
            ...$sig,
            'structural_features_json' => $features,
            'role_source' => 'human',
            'candidate_disposition' => 'accepted_as_kari',
            'spec_decision_status' => 'confirmed',
            'code_reflection_status' => 'not_reflected',
            'effective_evidence_types' => ['架空仕様確認'],
            'conditions_to_verify' => ['今回の対象版で役割と境界条件を確認する'],
            'question_pattern' => '正式な値・単位・条件をご教示ください。',
        ]);
    }

    public function test_single_human_role_cannot_give_high_confidence(): void
    {
        $project = Project::factory()->create(['created_by' => User::factory()->create()->id]);
        $limit = [
            'match_kind' => 'direct',
            'operator' => '>',
            'side' => 'left',
            'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::MAX_ARCHIVE_BYTES', 'value' => '100'],
            'comparison' => ['expression' => '$size > self::MAX_ARCHIVE_BYTES'],
            'full_line_quote' => 'if ($size > self::MAX_ARCHIVE_BYTES) { return false; }',
        ];
        $example = $this->makePrecedent($project, 'archive', 'upper_limit', $limit);
        $example->is_synthetic = false;
        $example->save();
        $classifier = app(LocalRoleClassifier::class);
        $results = [];
        foreach (['1', 'self::TYPE_DIRECTORY'] as $operand) {
            $query = $limit;
            $query['operator'] = '===';
            $query['origin_info'] = ['kind' => $operand === '1' ? 'literal' : 'class_const', 'symbol' => $operand, 'value' => '1'];
            $query['comparison']['expression'] = '$type === '.$operand;
            $query['full_line_quote'] = 'if ($type === '.$operand.') { return false; }';
            $results[$operand] = $classifier->predict($query, [], [$example]);
        }
        $results['limit'] = $classifier->predict($limit, [], [$example]);
        foreach ($results as $label => $result) {
            fwrite(STDERR, sprintf("%s %s %s %.3f\n", $label, $result['predicted_role'], $result['confidence_status'], $result['confidence']));
        }
        self::assertSame('upper_limit', $results['limit']['predicted_role']);
        foreach ($results as $result) {
            self::assertNotSame('high', $result['confidence_status']);
            self::assertLessThan(0.70, $result['confidence']);
        }
    }

    public function test_business_separated_training_improves_unseen_factory_role_estimation(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);

        // --- Training set: Reservation & Warehouse domains ONLY (includes same values 10, 30, '09:00' with DIFFERENT roles!) ---
        $trainSpecs = [
            // Same numeric 10 as upper_limit (business cap)
            [
                'title' => '[予約] 同時予約件数の上限 (10)',
                'role' => 'upper_limit',
                'cand' => [
                    'match_kind' => 'direct',
                    'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::RESERVATION_QUOTA', 'value' => '10'],
                    'operator' => '>=',
                    'side' => 'left',
                    'comparison' => ['expression' => 'count($items) >= self::RESERVATION_QUOTA'],
                    'full_line_quote' => 'if (count($items) >= self::RESERVATION_QUOTA) { $errors[] = "..."; }',
                    'evidence_match' => ['assessment_status' => 'undecided', 'usable_evidences' => []],
                ],
                'rel' => ['called_by' => ['BookingController::store']],
            ],
            [
                'title' => '[倉庫] 入庫レーン同時割当数の上限 (10)',
                'role' => 'upper_limit',
                'cand' => [
                    'match_kind' => 'direct',
                    'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::DOCK_BAY_CAP', 'value' => '10'],
                    'operator' => '>=',
                    'side' => 'left',
                    'comparison' => ['expression' => 'count($activeBays) >= self::DOCK_BAY_CAP'],
                    'full_line_quote' => 'if (count($activeBays) >= self::DOCK_BAY_CAP) { $errors[] = "..."; }',
                    'evidence_match' => ['assessment_status' => 'undecided', 'usable_evidences' => []],
                ],
                'rel' => ['called_by' => ['DockScheduler::assign']],
            ],
            // Same numeric 10 as technical_guard (loop/sleep/guard return)
            [
                'title' => '[予約] 決済API再試行回数の技術ガード (10)',
                'role' => 'technical_guard',
                'cand' => [
                    'match_kind' => 'direct',
                    'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::SYNC_ATTEMPT', 'value' => '10'],
                    'operator' => '>=',
                    'side' => 'left',
                    'comparison' => ['expression' => '$attempt >= self::SYNC_ATTEMPT'],
                    'full_line_quote' => 'while ($ok === false) { usleep(100); if ($attempt >= self::SYNC_ATTEMPT) { return false; } }',
                    'evidence_match' => ['assessment_status' => 'technical_non_spec', 'usable_evidences' => []],
                ],
                'rel' => ['calls' => ['HttpClient::send']],
            ],
            [
                'title' => '[倉庫] バーコード端末ポーリング技術ガード (10)',
                'role' => 'technical_guard',
                'cand' => [
                    'match_kind' => 'direct',
                    'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::SCAN_LOOP_NUM', 'value' => '10'],
                    'operator' => '>=',
                    'side' => 'left',
                    'comparison' => ['expression' => '$tries >= self::SCAN_LOOP_NUM'],
                    'full_line_quote' => 'for ($tries = 0; ; $tries++) { sleep(1); if ($tries >= self::SCAN_LOOP_NUM) { return null; } }',
                    'evidence_match' => ['assessment_status' => 'technical_non_spec', 'usable_evidences' => []],
                ],
                'rel' => ['calls' => ['ScannerSocket::poll']],
            ],
            // Same clock time '09:00' as time_boundary (business schedule)
            [
                'title' => '[予約] 窓口受付の開始時刻境界 (09:00)',
                'role' => 'time_boundary',
                'cand' => [
                    'match_kind' => 'direct',
                    'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::DESK_OPEN_AT', 'value' => '09:00'],
                    'operator' => '<',
                    'side' => 'left',
                    'comparison' => ['expression' => '$now->format(\'H:i\') < self::DESK_OPEN_AT'],
                    'full_line_quote' => "if (\$now->format('H:i') < self::DESK_OPEN_AT) { \$errors[] = '...'; }",
                    'evidence_match' => ['assessment_status' => 'undecided', 'usable_evidences' => []],
                ],
                'rel' => ['called_by' => ['ReceptionService::check']],
            ],
            [
                'title' => '[倉庫] 出荷便締切の時刻境界 (09:00)',
                'role' => 'time_boundary',
                'cand' => [
                    'match_kind' => 'direct',
                    'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::CARRIER_GATE_AT', 'value' => '09:00'],
                    'operator' => '<',
                    'side' => 'left',
                    'comparison' => ['expression' => '$clock->format(\'H:i\') < self::CARRIER_GATE_AT'],
                    'full_line_quote' => "if (\$clock->format('H:i') < self::CARRIER_GATE_AT) { \$errors[] = '...'; }",
                    'evidence_match' => ['assessment_status' => 'undecided', 'usable_evidences' => []],
                ],
                'rel' => ['called_by' => ['DispatchService::validate']],
            ],
            // Same clock time '09:00' as technical_guard (config maintenance guard)
            [
                'title' => '[予約] キャッシュ定期掃除ガード時刻 (09:00)',
                'role' => 'technical_guard',
                'cand' => [
                    'match_kind' => 'config_hop',
                    'origin_info' => ['kind' => 'config_key', 'symbol' => 'runtime.cache_window', 'value' => '09:00'],
                    'operator' => '===',
                    'side' => 'left',
                    'comparison' => ['expression' => '$hhmm === $this->cfg[\'cache_window\']'],
                    'full_line_quote' => "if (\$hhmm === \$this->cfg['cache_window']) { return null; }",
                    'evidence_match' => ['assessment_status' => 'technical_non_spec', 'usable_evidences' => []],
                ],
                'rel' => ['calls' => ['CacheStore::flush']],
            ],
            [
                'title' => '[倉庫] 監視ハートビート抑止時刻 (09:00)',
                'role' => 'technical_guard',
                'cand' => [
                    'match_kind' => 'config_hop',
                    'origin_info' => ['kind' => 'config_key', 'symbol' => 'ops.heartbeat_mute', 'value' => '09:00'],
                    'operator' => '===',
                    'side' => 'left',
                    'comparison' => ['expression' => '$hm === $this->ops[\'heartbeat_mute\']'],
                    'full_line_quote' => "if (\$hm === \$this->ops['heartbeat_mute']) { return false; }",
                    'evidence_match' => ['assessment_status' => 'technical_non_spec', 'usable_evidences' => []],
                ],
                'rel' => ['calls' => ['AlertSink::skip']],
            ],
            // Step unit (30 with modulo)
            [
                'title' => '[予約] 枠刻みチェック (30)',
                'role' => 'step_unit',
                'cand' => [
                    'match_kind' => 'direct',
                    'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::FRAME_SIZE', 'value' => '30'],
                    'operator' => '%',
                    'side' => 'left',
                    'comparison' => ['expression' => '$mins % self::FRAME_SIZE !== 0'],
                    'full_line_quote' => 'if ($mins % self::FRAME_SIZE !== 0) { $errors[] = "..."; }',
                    'evidence_match' => ['assessment_status' => 'undecided', 'usable_evidences' => []],
                ],
                'rel' => ['called_by' => ['BookingRules::errors']],
            ],
            [
                'title' => '[倉庫] 梱包数量の束刻み (30)',
                'role' => 'step_unit',
                'cand' => [
                    'match_kind' => 'direct',
                    'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::PACK_MOD', 'value' => '30'],
                    'operator' => '%',
                    'side' => 'left',
                    'comparison' => ['expression' => '$qty % self::PACK_MOD !== 0'],
                    'full_line_quote' => 'if ($qty % self::PACK_MOD !== 0) { $errors[] = "..."; }',
                    'evidence_match' => ['assessment_status' => 'undecided', 'usable_evidences' => []],
                ],
                'rel' => ['called_by' => ['CartonRule::verify']],
            ],
            // Lower limit (2 / 1)
            [
                'title' => '[予約] 団体申込の最小人数 (2)',
                'role' => 'lower_limit',
                'cand' => [
                    'match_kind' => 'direct',
                    'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::GROUP_FLOOR', 'value' => '2'],
                    'operator' => '<',
                    'side' => 'left',
                    'comparison' => ['expression' => 'count($guests) < self::GROUP_FLOOR'],
                    'full_line_quote' => 'if (count($guests) < self::GROUP_FLOOR) { $errors[] = "..."; }',
                    'evidence_match' => ['assessment_status' => 'undecided', 'usable_evidences' => []],
                ],
                'rel' => ['called_by' => ['GroupOrder::check']],
            ],
            [
                'title' => '[倉庫] 出荷パレット最小数 (1)',
                'role' => 'lower_limit',
                'cand' => [
                    'match_kind' => 'direct',
                    'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::LOAD_BASE', 'value' => '1'],
                    'operator' => '<',
                    'side' => 'left',
                    'comparison' => ['expression' => 'count($crates) < self::LOAD_BASE'],
                    'full_line_quote' => 'if (count($crates) < self::LOAD_BASE) { $errors[] = "..."; }',
                    'evidence_match' => ['assessment_status' => 'undecided', 'usable_evidences' => []],
                ],
                'rel' => ['called_by' => ['PalletOrder::check']],
            ],
        ];

        // --- Unseen evaluation set: Factory domain ONLY (completely unseen identifiers!) ---
        $unseenFactory = [
            'F1_upper_10' => [
                'expected' => 'upper_limit',
                'cand' => [
                    'match_kind' => 'direct',
                    'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::OVEN_RUN_NUM', 'value' => '10'],
                    'operator' => '>=',
                    'side' => 'left',
                    'comparison' => ['expression' => 'count($jobs) >= self::OVEN_RUN_NUM'],
                    'full_line_quote' => 'if (count($jobs) >= self::OVEN_RUN_NUM) { $errors[] = "..."; }',
                    'evidence_match' => ['assessment_status' => 'undecided', 'usable_evidences' => []],
                ],
                'rel' => ['called_by' => ['KilnScheduler::enqueue']],
            ],
            'F2_guard_10' => [
                'expected' => 'technical_guard',
                'cand' => [
                    'match_kind' => 'direct',
                    'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::PLC_CYCLE_NUM', 'value' => '10'],
                    'operator' => '>=',
                    'side' => 'left',
                    'comparison' => ['expression' => '$cycle >= self::PLC_CYCLE_NUM'],
                    'full_line_quote' => 'while (! $ready) { usleep(50); if ($cycle >= self::PLC_CYCLE_NUM) { return false; } }',
                    'evidence_match' => ['assessment_status' => 'technical_non_spec', 'usable_evidences' => []],
                ],
                'rel' => ['calls' => ['PlcBridge::read']],
            ],
            'F3_time_0900' => [
                'expected' => 'time_boundary',
                'cand' => [
                    'match_kind' => 'direct',
                    'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::SHIFT_BELL', 'value' => '09:00'],
                    'operator' => '<',
                    'side' => 'left',
                    'comparison' => ['expression' => '$stamp->format(\'H:i\') < self::SHIFT_BELL'],
                    'full_line_quote' => "if (\$stamp->format('H:i') < self::SHIFT_BELL) { \$errors[] = '...'; }",
                    'evidence_match' => ['assessment_status' => 'undecided', 'usable_evidences' => []],
                ],
                'rel' => ['called_by' => ['LineGate::allow']],
            ],
            'F4_guard_time_0900' => [
                'expected' => 'technical_guard',
                'cand' => [
                    'match_kind' => 'config_hop',
                    'origin_info' => ['kind' => 'config_key', 'symbol' => 'sensor.diag_at', 'value' => '09:00'],
                    'operator' => '===',
                    'side' => 'left',
                    'comparison' => ['expression' => '$ts === $this->sensor[\'diag_at\']'],
                    'full_line_quote' => "if (\$ts === \$this->sensor['diag_at']) { return null; }",
                    'evidence_match' => ['assessment_status' => 'technical_non_spec', 'usable_evidences' => []],
                ],
                'rel' => ['calls' => ['DiagCollector::skip']],
            ],
            'F5_step_30' => [
                'expected' => 'step_unit',
                'cand' => [
                    'match_kind' => 'direct',
                    'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::PRESS_PITCH', 'value' => '30'],
                    'operator' => '%',
                    'side' => 'left',
                    'comparison' => ['expression' => '$count % self::PRESS_PITCH !== 0'],
                    'full_line_quote' => 'if ($count % self::PRESS_PITCH !== 0) { $errors[] = "..."; }',
                    'evidence_match' => ['assessment_status' => 'undecided', 'usable_evidences' => []],
                ],
                'rel' => ['called_by' => ['PressRule::check']],
            ],
            'F6_lower_2' => [
                'expected' => 'lower_limit',
                'cand' => [
                    'match_kind' => 'direct',
                    'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::TRAY_START', 'value' => '2'],
                    'operator' => '<',
                    'side' => 'left',
                    'comparison' => ['expression' => 'count($trays) < self::TRAY_START'],
                    'full_line_quote' => 'if (count($trays) < self::TRAY_START) { $errors[] = "..."; }',
                    'evidence_match' => ['assessment_status' => 'undecided', 'usable_evidences' => []],
                ],
                'rel' => ['called_by' => ['BatchRule::check']],
            ],
            'F7_ambiguous_ood' => [
                'expected' => 'unknown',
                'cand' => [
                    'match_kind' => 'literal_direct',
                    'origin_info' => ['kind' => 'literal_string', 'symbol' => 'X9', 'value' => 'X9'],
                    'operator' => '===',
                    'side' => 'right',
                    'comparison' => ['expression' => '$tag === \'X9\''],
                    'full_line_quote' => "if (\$tag === 'X9') { \$mode = 1; }",
                    'evidence_match' => ['assessment_status' => 'insufficient_evidence', 'usable_evidences' => []],
                ],
                'rel' => [],
            ],
        ];

        $classifier = new LocalRoleClassifier;

        // 1. BEFORE training (0 examples): ALL must abstain safely as unknown!
        foreach ($unseenFactory as $case) {
            $pred = $classifier->predict($case['cand'], $case['rel'], []);
            self::assertSame('unknown', $pred['predicted_role']);
            self::assertSame('no_training_data', $pred['confidence_status']);
            self::assertFalse($pred['auto_confirmed']);
        }

        // 2. Seed training precedents (Reservation + Warehouse ONLY)
        $trained = [];
        foreach ($trainSpecs as $spec) {
            $trained[] = $this->makePrecedent($project, $spec['title'], $spec['role'], $spec['cand'], $spec['rel']);
        }

        // 3. AFTER training: evaluate strictly unseen Factory cases
        $baselineCorrect = 0;
        $classifierCorrect = 0;
        foreach ($unseenFactory as $name => $case) {
            $pred = $classifier->predict($case['cand'], $case['rel'], $trained);
            if ($pred['baseline_role'] === $case['expected']) {
                $baselineCorrect++;
            }
            if ($pred['predicted_role'] === $case['expected']) {
                $classifierCorrect++;
            }
            fwrite(STDOUT, sprintf(
                "EVAL %s expected=%s baseline=%s pred=%s status=%s conf=%.3f sim=%.3f margin=%.3f\n",
                $name,
                $case['expected'],
                $pred['baseline_role'],
                $pred['predicted_role'],
                $pred['confidence_status'],
                $pred['confidence'],
                $pred['top_similarity'],
                $pred['margin'],
            ));
            self::assertSame($case['expected'], $pred['predicted_role'], "Case {$name} failed: ".json_encode($pred, JSON_UNESCAPED_UNICODE));
            self::assertFalse($pred['auto_confirmed']);
            self::assertFalse($pred['confirmed_kari']);
            self::assertTrue($pred['requires_human_confirmation']);
        }

        // Fixed rule gets F1(10->unknown) and F6(2->unknown) wrong (5/7), while classifier gets 7/7!
        self::assertSame(5, $baselineCorrect);
        self::assertSame(7, $classifierCorrect);
    }

    public function test_role_prediction_updates_after_saving_and_correcting_precedent_in_structure_map(): void
    {
        $unmarked = base_path('samples/reservation-app/unmarked');
        if (! is_dir($unmarked)) {
            $this->markTestSkipped('C4 unmarked fixture missing.');
        }

        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $import = Import::factory()->create([
            'project_id' => $project->id,
            'imported_by' => $member->id,
            'status' => ImportStatus::Processing,
        ]);

        $this->mock(GithubRepository::class, function ($mock) use ($unmarked): void {
            $mock->shouldReceive('download')->once()->andReturnUsing(function ($url, $token, $dir) use ($unmarked): array {
                $root = $dir.'/source';
                self::assertTrue(File::copyDirectory($unmarked, $root));

                return ['root' => $root, 'commit_sha' => str_repeat('r', 40)];
            });
            $mock->shouldReceive('compare')->andReturn(null);
        });

        app()->call([new RunImport($import->id), 'handle']);

        // 1. Before any precedent is saved -> OPEN_HOUR & CLOSE_HOUR predict unknown (no_training_data)
        $mapBefore = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        $openCand = null;
        $closeCand = null;
        foreach ($mapBefore['candidates'] as $c) {
            if (($c['token'] ?? '') === 'self::OPEN_HOUR' && ($c['operator'] ?? '') === '<') {
                $openCand = $c;
            }
            if (($c['token'] ?? '') === 'self::CLOSE_HOUR' && ($c['operator'] ?? '') === '>') {
                $closeCand = $c;
            }
        }
        self::assertNotNull($openCand);
        self::assertNotNull($closeCand);
        self::assertSame('unknown', $closeCand['role_prediction']['predicted_role']);
        self::assertSame('no_training_data', $closeCand['role_prediction']['confidence_status']);

        // 2. Save human-confirmed precedent from OPEN_HOUR with value_role = 'time_boundary'
        $saved = $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$openCand['db_id']}/precedents", [
                'title' => '受付開始時刻の境界確認',
                'value_role' => 'time_boundary',
                'candidate_disposition' => 'accepted_as_kari',
                'spec_decision_status' => 'confirmed',
                'code_reflection_status' => 'not_reflected',
                'effective_evidence_types' => ['運用仕様書'],
                'conditions_to_verify' => ['時刻境界の含む/含まないを確認する'],
                'is_shared_pattern' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.value_role', 'time_boundary')
            ->assertJsonPath('data.role_source', 'human')
            ->json('data');
        self::assertNotEmpty($saved['structural_features_json']);
        $precedentId = (int) $saved['id'];

        // 3. After saving -> unseen CLOSE_HOUR now predicts 'time_boundary' with explanation & NO auto-confirmation!
        $mapAfter = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        $closeAfter = null;
        foreach ($mapAfter['candidates'] as $c) {
            if (($c['token'] ?? '') === 'self::CLOSE_HOUR' && ($c['operator'] ?? '') === '>') {
                $closeAfter = $c;
                break;
            }
        }
        self::assertNotNull($closeAfter);
        self::assertSame('time_boundary', $closeAfter['role_prediction']['predicted_role']);
        self::assertSame(1, $closeAfter['role_prediction']['training_count']);
        self::assertNotEmpty($closeAfter['role_prediction']['nearest_examples']);
        self::assertFalse($closeAfter['role_prediction']['auto_confirmed']);
        self::assertFalse($closeAfter['confirmed_kari']);
        self::assertSame(0, Kari::query()->where('project_id', $project->id)->count());

        // 4. Human corrects the precedent's role -> history preserved & prediction updates immediately!
        $updated = $this->actingAs($member)
            ->patchJson("/api/projects/{$project->id}/precedents/{$precedentId}", [
                'value_role' => 'upper_limit',
                'role_correction_note' => '評価用の訂正テスト',
            ])
            ->assertOk()
            ->assertJsonPath('data.value_role', 'upper_limit')
            ->json('data');
        self::assertSame('time_boundary', $updated['role_correction_history'][0]['from']);
        self::assertSame('upper_limit', $updated['role_correction_history'][0]['to']);

        $mapCorrected = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        foreach ($mapCorrected['candidates'] as $c) {
            if (($c['token'] ?? '') === 'self::CLOSE_HOUR' && ($c['operator'] ?? '') === '>') {
                self::assertSame('upper_limit', $c['role_prediction']['predicted_role']);
                break;
            }
        }
    }
}

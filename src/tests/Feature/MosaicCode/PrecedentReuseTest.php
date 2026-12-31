<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Enums\ImportStatus;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\Project;
use App\Models\ReviewPrecedent;
use App\Models\User;
use App\MosaicCode\Precedents\PrecedentMatcher;
use App\MosaicCode\Precedents\SyntheticPrecedentLibrary;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 過去事例（確認方法パターン）の登録 → 独立3状態更新 → 未見異ドメイン候補での検索 → A1入力接続 → 該当なし正常結果の検証。
 * 外部 API 呼出し 0 件。
 */
final class PrecedentReuseTest extends TestCase
{
    use DatabaseMigrations;

    /**
     * @return array{member: User, project: Project, import: Import, run: GraphRun, cand_id: int}
     */
    private function seedProjectWithCandidate(
        string $name,
        string $file,
        int $line,
        string $symbol,
        string $value,
        string $operator,
        string $matchKind,
        string $originKind,
        string $snippet,
        string $docContent,
    ): array {
        $member = User::factory()->create();
        $project = Project::factory()->create(['name' => $name, 'created_by' => $member->id]);
        $project->members()->attach($member->id);
        $import = Import::factory()->create([
            'project_id' => $project->id,
            'imported_by' => $member->id,
            'status' => ImportStatus::Succeeded,
            'declared_version' => 'v2',
            'declared_scope' => 'warehouse',
        ]);
        $run = GraphRun::query()->create([
            'import_id' => $import->id,
            'extractor_version' => 'unified-test',
            'status' => 'succeeded',
            'candidate_scan_status' => 'completed',
            'coverage_status' => 'complete_for_declared_scope',
            'coverage_detail' => ['scope' => 'app/**/*.php'],
        ]);
        $candId = DB::table('graph_review_candidates')->insertGetId([
            'graph_run_id' => $run->id,
            'file_path' => $file,
            'file_path_sha256' => hash('sha256', $file),
            'start_line' => $line,
            'end_line' => $line,
            'start_offset' => $line * 10,
            'end_offset' => $line * 10 + 10,
            'constant_name' => $originKind === 'class_const' ? $symbol : null,
            'origin_kind' => $originKind,
            'origin_symbol' => $originKind === 'class_const' ? 'self::'.$symbol : $symbol,
            'origin_value' => $value,
            'origin_status' => $originKind === 'config_key' ? 'resolved_in_config' : 'resolved_const',
            'match_kind' => $matchKind,
            'operator' => $operator,
            'side' => 'right',
            'snippet' => $snippet,
            'comparison_expression' => $snippet,
            'content_sha256' => hash('sha256', $snippet),
            'status' => 'candidate',
            'g7_verified' => true,
            'g7_outcome' => 'candidate',
            'counts_as_new' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($docContent !== '') {
            $docPath = 'docs/warehouse.md';
            DB::table('import_evidence_documents')->insert([
                'import_id' => $import->id,
                'path' => $docPath,
                'path_sha256' => hash('sha256', $docPath),
                'doc_kind' => 'spec',
                'title' => '倉庫仕様メモ',
                'content' => $docContent,
                'content_sha256' => hash('sha256', $docContent),
                'declared_version' => 'v2',
                'declared_scope' => 'warehouse',
                'metadata_json' => json_encode(['version' => 'v2', 'scope' => 'warehouse']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return ['member' => $member, 'project' => $project, 'import' => $import, 'run' => $run, 'cand_id' => $candId];
    }

    public function test_register_precedent_updates_three_states_independently_and_excludes_internal_notes(): void
    {
        $ctx = $this->seedProjectWithCandidate(
            'Reservation Source',
            'app/Booking/Limit.php',
            20,
            'BOOKING_MAX',
            '30',
            '<',
            'direct',
            'class_const',
            'if ($days < self::BOOKING_MAX) {}',
            'BOOKING_MAX は未決のため仮置き。',
        );

        $created = $this->actingAs($ctx['member'])
            ->postJson("/api/projects/{$ctx['project']->id}/structure-map/candidates/{$ctx['cand_id']}/precedents", [
                'title' => '上限値の直接定数（未決パターン）',
                'candidate_disposition' => 'accepted_as_kari',
                'spec_decision_status' => 'undecided',
                'code_reflection_status' => 'not_reflected',
                'effective_evidence_types' => ['同版仕様書'],
                'conditions_to_verify' => ['正式な上限値と単位を確認する'],
                'question_pattern' => '正式な値・単位・適用条件を教えてください。',
                'developer_note' => 'SECRET_OLD_VALUE=9999_DO_NOT_LEAK',
                'is_shared_pattern' => true,
            ])
            ->assertCreated();

        $precedentId = (int) $created->json('data.id');
        self::assertSame('accepted_as_kari', $created->json('data.candidate_disposition'));
        self::assertSame('undecided', $created->json('data.spec_decision_status'));
        self::assertSame('not_reflected', $created->json('data.code_reflection_status'));

        // Update ONLY spec_decision_status -> other 2 states MUST stay unchanged!
        $this->actingAs($ctx['member'])
            ->patchJson("/api/projects/{$ctx['project']->id}/precedents/{$precedentId}", [
                'spec_decision_status' => 'confirmed',
            ])
            ->assertOk()
            ->assertJsonPath('data.candidate_disposition', 'accepted_as_kari')
            ->assertJsonPath('data.spec_decision_status', 'confirmed')
            ->assertJsonPath('data.code_reflection_status', 'not_reflected');

        // Unseen DIFFERENT-DOMAIN project retrieves pattern WITHOUT developer_note or old concrete values
        $unseen = $this->seedProjectWithCandidate(
            'Warehouse Unseen',
            'app/Warehouse/StoragePolicy.php',
            12,
            'MAX_STORAGE_DAYS',
            '14',
            '<',
            'direct',
            'class_const',
            'if ($storedDays < self::MAX_STORAGE_DAYS) {}',
            'MAX_STORAGE_DAYS は未決のため仮置き。',
        );

        $own = "/api/projects/{$ctx['project']->id}/precedents";
        $foreign = "/api/projects/{$unseen['project']->id}";
        $url = "$foreign/precedents/$precedentId";
        $pattern = ReviewPrecedent::findOrFail($precedentId);
        $pattern->forceFill(['title' => 'SECRET_TITLE', 'target_version' => 'SECRET_VERSION', 'target_scope' => 'SECRET_SCOPE'])->save();
        $this->patchJson("$own/$precedentId", [
            'value_role' => $pattern->value_role === 'upper_limit' ? 'lower_limit' : 'upper_limit',
            'role_correction_note' => 'SECRET_CORRECTION',
            'feedback' => ['verdict' => 'helpful', 'reason' => 'SECRET_REASON', 'source_candidate_id' => $ctx['cand_id']],
        ])->assertOk()->assertJsonPath('data.role_correction_history.0.note', 'SECRET_CORRECTION');

        $ownCandidate = "/api/projects/{$ctx['project']->id}/structure-map/candidates/{$ctx['cand_id']}";
        $this->getJson("$ownCandidate/precedents")->assertOk()->assertJsonPath('data.matched_precedents.0.can_edit', true);
        $before = $pattern->refresh()->getAttributes();
        $summary = $this->getJson($own)->assertOk()->json('data.0.feedback_summary');
        self::assertSame($ctx['cand_id'], $summary['recent_history'][0]['source_candidate_id']);
        foreach ([$unseen['cand_id'], max($ctx['cand_id'], $unseen['cand_id']) + 1] as $invalid) {
            $this->patchJson("$own/$precedentId", [
                'developer_note' => 'must not change',
                'feedback' => ['verdict' => 'not_helpful', 'source_candidate_id' => $invalid],
            ])->assertUnprocessable()->assertJsonValidationErrors('feedback.source_candidate_id');
            self::assertSame($before, $pattern->refresh()->getAttributes());
            self::assertSame($summary, $this->getJson($own)->assertOk()->json('data.0.feedback_summary'));
            self::assertSame(1, $pattern->feedbacks()->count());
        }

        $this->actingAs($unseen['member']);
        $this->patchJson($url, ['feedback' => ['verdict' => 'helpful', 'source_candidate_id' => $ctx['cand_id']]])
            ->assertUnprocessable()->assertJsonValidationErrors('feedback.source_candidate_id');
        $this->patchJson($url, ['developer_note' => null, 'feedback' => ['verdict' => 'helpful']])->assertForbidden();
        $this->patchJson($url, ['role_correction_note' => 'x', 'feedback' => ['verdict' => 'helpful']])->assertForbidden();
        self::assertSame(1, $pattern->feedbacks()->count());
        self::assertSame('SECRET_OLD_VALUE=9999_DO_NOT_LEAK', $pattern->refresh()->developer_note);
        $expected = ['id', 'title', 'is_shared_pattern', 'is_synthetic', 'origin_kind', 'match_kind', 'operator_family', 'value_kind', 'usage_shape', 'value_role', 'structural_features_json', 'role_source', 'evidence_pattern', 'version_relation', 'effective_evidence_types', 'conditions_to_verify', 'question_pattern', 'visibility', 'feedback_summary'];
        $shared = $this->getJson("$foreign/precedents")->assertOk()->json('data.0');
        self::assertEqualsCanonicalizing($expected, array_keys($shared));
        self::assertSame('shared', $shared['visibility']);
        self::assertSame([], $shared['feedback_summary']['recent_history']);
        $rated = $this->patchJson($url, ['feedback' => ['verdict' => 'helpful', 'reason' => 'LOCAL_REASON', 'source_candidate_id' => $unseen['cand_id']]])
            ->assertOk()->assertJsonPath('data.feedback_summary.helpful_count', 2)->json('data');
        self::assertEqualsCanonicalizing($expected, array_keys($rated));
        self::assertSame($unseen['cand_id'], $rated['feedback_summary']['recent_history'][0]['source_candidate_id']);
        self::assertCount(1, $rated['feedback_summary']['recent_history']);
        $candidate = "$foreign/structure-map/candidates/{$unseen['cand_id']}";
        foreach ([$shared, $rated, $this->getJson("$foreign/structure-map")->assertOk()->json(), $this->getJson("$candidate/a1-input")->assertOk()->json()] as $payload) {
            $raw = json_encode($payload, JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString('SECRET_', $raw);
            self::assertDoesNotMatchRegularExpression('/"source_candidate_id":'.$ctx['cand_id'].'\b/', $raw);
        }
        $this->actingAs($ctx['member'])->getJson($own)->assertOk()->assertJsonCount(1, 'data.0.feedbacks')->assertJsonPath('data.0.feedbacks.0.reason', 'SECRET_REASON');

        $match = $this->actingAs($unseen['member'])
            ->getJson("/api/projects/{$unseen['project']->id}/structure-map/candidates/{$unseen['cand_id']}/precedents")
            ->assertOk()
            ->assertJsonPath('data.status', 'matched')
            ->assertJsonPath('data.facts_transferable', false)
            ->assertJsonPath('data.auto_confirmed', false)
            ->assertJsonPath('data.auto_excluded', false)
            ->json('data');

        self::assertGreaterThanOrEqual(1, $match['match_count']);
        $encoded = json_encode($match, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('SECRET_', $encoded);
        self::assertDoesNotMatchRegularExpression('/"source_candidate_id":'.$ctx['cand_id'].'\b/', $encoded);
        self::assertFalse($match['matched_precedents'][0]['can_edit']);
        self::assertArrayNotHasKey('project_id', $match['matched_precedents'][0]);
        self::assertArrayNotHasKey('spec_decision_status', $match['matched_precedents'][0]);
        self::assertSame(4, $match['matched_precedents'][0]['feedback_adjustment']);
        self::assertStringNotContainsString('9999', $encoded);
        self::assertNotEmpty($match['next_checks']);

        // Structure map AND A1 structured input expose reference_precedents (facts_transferable=false)
        // (StructuredQuestionPromptBuilder verification belongs to PR-D.)
        $this->actingAs($unseen['member'])
            ->getJson("/api/projects/{$unseen['project']->id}/structure-map/candidates/{$unseen['cand_id']}/a1-input")
            ->assertOk()
            ->assertJsonPath('data.reference_precedents.matched_precedents.0.can_edit', false)
            ->assertJsonPath('data.reference_precedents.status', 'matched')
            ->assertJsonPath('data.reference_precedents.facts_transferable', false);

        // Equal structures: the newer record wins ties once the rating advantage disappears.
        $peer = $pattern->replicate();
        $peer->save();
        $this->getJson("$candidate/precedents")->assertOk()->assertJsonPath('data.matched_precedents.0.id', $precedentId);
        for ($i = 0; $i < 2; $i++) {
            $this->patchJson($url, ['feedback' => $i === 0 ? ['verdict' => 'not_helpful'] : ['verdict' => 'not_helpful', 'source_candidate_id' => null]])->assertOk();
        }
        $this->getJson("$candidate/precedents")->assertOk()
            ->assertJsonPath('data.matched_precedents.0.id', $peer->id)
            ->assertJsonPath('data.matched_precedents.1.feedback_adjustment', 0);
    }

    public function test_human_precedents_are_project_private_by_default_and_pretrained_is_opt_in(): void
    {
        $owner = $this->seedProjectWithCandidate(
            'Private Project A',
            'app/LimitA.php',
            12,
            'LIMIT_A',
            '10',
            '<',
            'direct',
            'class_const',
            'if ($x < self::LIMIT_A) {}',
            'プロジェクトAの非公開判断。',
        );
        $other = $this->seedProjectWithCandidate(
            'Other Project B',
            'app/LimitB.php',
            12,
            'LIMIT_B',
            '20',
            '<',
            'direct',
            'class_const',
            'if ($x < self::LIMIT_B) {}',
            'プロジェクトBの別判断。',
        );

        // Save WITHOUT is_shared_pattern -> MUST default to false (project-private)
        $privatePrecedent = $this->actingAs($owner['member'])
            ->postJson("/api/projects/{$owner['project']->id}/structure-map/candidates/{$owner['cand_id']}/precedents", [
                'title' => 'A専用・非共有事例',
                'value_role' => 'upper_limit',
                'candidate_disposition' => 'accepted_as_kari',
                'spec_decision_status' => 'undecided',
                'code_reflection_status' => 'not_reflected',
                'effective_evidence_types' => ['社内確認メモ'],
                'conditions_to_verify' => ['A案件のみで確認'],
            ])
            ->assertCreated()
            ->assertJsonPath('data.is_shared_pattern', false)
            ->assertJsonPath('data.role_source', 'human')
            ->json('data');

        // Also insert a synthetic_pretrain record to verify opt-in default OFF
        $teacher = ReviewPrecedent::query()->create([
            'project_id' => $owner['project']->id,
            'title' => '人工初期教師テストパターン',
            'is_shared_pattern' => true,
            'is_synthetic' => true,
            'role_source' => 'synthetic_pretrain',
            'origin_kind' => 'class_const',
            'match_kind' => 'direct',
            'operator_family' => 'lt_family',
            'value_kind' => 'integer',
            'usage_shape' => 'generic_comparison',
            'value_role' => 'upper_limit',
            'evidence_pattern' => 'insufficient_evidence',
            'version_relation' => 'version_unspecified',
            'candidate_disposition' => 'deferred',
            'spec_decision_status' => 'undecided',
            'code_reflection_status' => 'not_reflected',
            'effective_evidence_types' => ['人工教師パターン'],
            'conditions_to_verify' => ['確認する'],
        ]);

        $base = "/api/projects/{$owner['project']->id}";
        $matches = $this->actingAs($owner['member'])->getJson("$base/structure-map/candidates/{$owner['cand_id']}/precedents?include_pretrained=1")
            ->assertOk()->json('data.matched_precedents');
        self::assertFalse(array_column($matches, 'can_edit', 'id')[$teacher->id]);
        $this->patchJson("$base/precedents/{$teacher->id}", [
            'include_pretrained' => true, 'value_role' => 'lower_limit', 'feedback' => ['verdict' => 'helpful'],
        ])->assertForbidden();
        self::assertSame('upper_limit', $teacher->refresh()->value_role);
        self::assertSame(0, $teacher->feedbacks()->count());

        // Project B CANNOT see Project A's private human precedent AND does NOT get synthetic by default
        $listBDefault = $this->actingAs($other['member'])
            ->getJson("/api/projects/{$other['project']->id}/precedents")
            ->assertOk()
            ->json('data');
        self::assertSame([], $listBDefault);

        // Project B explicitly opting in sees synthetic ONLY (still NEVER Project A's private human precedent)
        $listBOptIn = $this->actingAs($other['member'])
            ->getJson("/api/projects/{$other['project']->id}/precedents?include_pretrained=1")
            ->assertOk()
            ->json('data');
        self::assertCount(1, $listBOptIn);
        self::assertSame('synthetic_pretrain', $listBOptIn[0]['role_source']);

        // Project B CANNOT patch Project A's private human precedent (404)
        $this->actingAs($other['member'])
            ->patchJson("/api/projects/{$other['project']->id}/precedents/{$privatePrecedent['id']}", [
                'feedback' => ['verdict' => 'helpful'],
            ])
            ->assertNotFound();

        // Structure map default keeps synthetic OFF
        $this->actingAs($other['member'])
            ->getJson("/api/projects/{$other['project']->id}/structure-map")
            ->assertOk()
            ->assertJsonPath('data.role_classifier_meta.include_pretrained', false)
            ->assertJsonPath('data.role_classifier_meta.synthetic_training_count', 0)
            ->assertJsonPath('data.role_classifier_meta.human_training_count', 0);
    }

    public function test_synthetic_library_matches_unseen_domains_and_returns_no_match_cleanly(): void
    {
        foreach (SyntheticPrecedentLibrary::definitions() as $def) {
            ReviewPrecedent::query()->create($def);
        }

        $precedents = ReviewPrecedent::all();
        $matcher = new PrecedentMatcher;

        // 1. Unseen domain (warehouse config cutoff) -> matches config_hop pattern
        $configRes = $matcher->match([
            'origin_info' => ['kind' => 'config_key', 'symbol' => "config('warehouse.free_return_days')", 'value' => '7'],
            'match_kind' => 'config_hop',
            'operator' => '>',
            'evidence_match' => [
                'assessment_status' => 'undecided',
                'usable_evidences' => [['version_match' => 'match']],
                'missing_information' => [],
            ],
        ], $precedents);
        self::assertSame('matched', $configRes['status']);
        self::assertStringContainsString('設定値経由', $configRes['matched_precedents'][0]['title']);
        self::assertJsonStringEqualsJsonString(
            '{"facts_transferable":false}',
            json_encode(array_intersect_key($configRes, ['facts_transferable' => true]), JSON_THROW_ON_ERROR),
        );

        // 2. Unseen domain (factory formal_agreed threshold) -> matches formal_agreed developer check pattern
        $agreedRes = $matcher->match([
            'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::MAX_HUMIDITY_PCT', 'value' => '65'],
            'match_kind' => 'direct',
            'operator' => '<=',
            'evidence_match' => [
                'assessment_status' => 'formal_agreed',
                'usable_evidences' => [['version_match' => 'match']],
                'missing_information' => [],
            ],
        ], $precedents);
        self::assertSame('matched', $agreedRes['status']);
        self::assertSame('rejected_not_kari', $agreedRes['matched_precedents'][0]['candidate_disposition']);
        self::assertSame('confirmed', $agreedRes['matched_precedents'][0]['spec_decision_status']);

        // 3. Unrelated equality string check with no evidence -> normal no_match result!
        $noMatchRes = $matcher->match([
            'origin_info' => ['kind' => 'literal', 'symbol' => "'legacy'", 'value' => 'legacy'],
            'match_kind' => 'literal_direct',
            'operator' => '===',
            'evidence_match' => [
                'assessment_status' => 'insufficient_evidence',
                'usable_evidences' => [],
                'missing_information' => ['no_same_version_basis_doc'],
            ],
        ], $precedents);
        self::assertSame('no_match', $noMatchRes['status']);
        self::assertSame(0, $noMatchRes['match_count']);
        self::assertSame([], $noMatchRes['matched_precedents']);
        self::assertSame([], $noMatchRes['next_checks']);
    }
}

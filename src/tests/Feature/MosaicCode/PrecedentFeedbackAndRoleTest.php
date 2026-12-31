<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Models\Project;
use App\Models\ReviewPrecedent;
use App\Models\ReviewPrecedentFeedback;
use App\Models\User;
use App\MosaicCode\Precedents\PrecedentMatcher;
use App\MosaicCode\Precedents\PrecedentStructureExtractor;
use App\MosaicCode\Precedents\SyntheticPrecedentLibrary;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

/**
 * 評価履歴（役立った / 役立たなかった）・値の役割（time_boundary vs technical_guard / unknown）・
 * 評価蓄積による順位＆提示変化（独立3状態・値非転用）の動作確認。
 * 外部 API 呼出し 0 件。
 */
final class PrecedentFeedbackAndRoleTest extends TestCase
{
    use DatabaseMigrations;

    public function test_same_time_value_distinguishes_business_time_boundary_from_technical_guard_and_keeps_unknown(): void
    {
        foreach (SyntheticPrecedentLibrary::definitions() as $def) {
            ReviewPrecedent::query()->create($def);
        }
        $precedents = ReviewPrecedent::with('feedbacks')->get();
        $extractor = new PrecedentStructureExtractor;
        $matcher = new PrecedentMatcher($extractor);

        // 1. Same value '22:00' as BUSINESS acceptance cutoff
        $businessCand = [
            'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::LAST_ENTRY_TIME', 'value' => '22:00'],
            'match_kind' => 'direct',
            'operator' => '>',
            'comparison' => ['expression' => '$now > self::LAST_ENTRY_TIME'],
            'evidence_match' => [
                'assessment_status' => 'undecided',
                'usable_evidences' => [['title' => '最終入館締切の未決メモ', 'quote' => '受付終了時刻は未決', 'version_match' => 'match']],
                'missing_information' => [],
            ],
        ];
        self::assertSame('time_boundary', $extractor->extract($businessCand)['value_role']);
        $bizMatch = $matcher->match($businessCand, $precedents);
        self::assertSame('matched', $bizMatch['status']);
        self::assertSame('time_boundary', $bizMatch['matched_precedents'][0]['matched_structure']['value_role']);
        self::assertStringContainsString('業務条件', $bizMatch['matched_precedents'][0]['title']);

        // 2. Exact SAME value '22:00' as TECHNICAL guard (maintenance/polling window)
        $techCand = [
            'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::SYNC_GUARD_TIME', 'value' => '22:00'],
            'match_kind' => 'direct',
            'operator' => '>',
            'comparison' => ['expression' => '$tick > self::SYNC_GUARD_TIME'],
            'evidence_match' => [
                'assessment_status' => 'technical_non_spec',
                'usable_evidences' => [['title' => 'メンテナンス監視ガード', 'quote' => '純粋な技術パラメータであり業務仕様ではない', 'version_match' => 'match']],
                'missing_information' => [],
            ],
        ];
        self::assertSame('technical_guard', $extractor->extract($techCand)['value_role']);
        $techMatch = $matcher->match($techCand, $precedents);
        self::assertSame('matched', $techMatch['status']);
        self::assertSame('technical_guard', $techMatch['matched_precedents'][0]['matched_structure']['value_role']);
        self::assertStringContainsString('技術的ガード', $techMatch['matched_precedents'][0]['title']);

        // 3. No clear role cue -> honestly classified as 'unknown' (never forced)
        $unknownCand = [
            'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::VALUE_ALPHA', 'value' => '42'],
            'match_kind' => 'direct',
            'operator' => '<',
            'comparison' => ['expression' => '$x < self::VALUE_ALPHA'],
            'evidence_match' => [
                'assessment_status' => 'insufficient_evidence',
                'usable_evidences' => [],
                'missing_information' => [],
            ],
        ];
        self::assertSame('unknown', $extractor->extract($unknownCand)['value_role']);
    }

    public function test_feedback_changes_ranking_and_presentation_without_mutating_states_or_history(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $projectA = Project::factory()->create(['created_by' => $owner->id]);
        $projectA->members()->attach($owner->id);
        $projectB = Project::factory()->create(['created_by' => $otherUser->id]);
        $projectB->members()->attach($otherUser->id);

        // Two structurally tied precedents (identical structure, different advice patterns)
        $base = [
            'project_id' => $projectA->id,
            'is_shared_pattern' => true,
            'is_synthetic' => true,
            'origin_kind' => 'class_const',
            'match_kind' => 'direct',
            'operator_family' => 'range_bound',
            'value_kind' => 'integer',
            'usage_shape' => 'numeric_threshold',
            'value_role' => 'upper_limit',
            'evidence_pattern' => 'undecided',
            'version_relation' => 'same_version_match',
            'candidate_disposition' => 'accepted_as_kari',
            'spec_decision_status' => 'undecided',
            'code_reflection_status' => 'not_reflected',
        ];
        $pA = ReviewPrecedent::query()->create($base + [
            'title' => 'パターンA（初期同点）',
            'effective_evidence_types' => ['古いメモ'],
            'conditions_to_verify' => ['Aの確認条件'],
            'question_pattern' => 'Aの質問形式',
        ]);
        $pB = ReviewPrecedent::query()->create($base + [
            'title' => 'パターンB（初期同点）',
            'effective_evidence_types' => ['正式要件定義'],
            'conditions_to_verify' => ['Bの確認条件（単位・例外）'],
            'question_pattern' => 'Bの質問形式',
        ]);

        // Unseen different-domain candidate (logistics warehouse max crates)
        $unseen = [
            'origin_info' => ['kind' => 'class_const', 'symbol' => 'self::MAX_PALLET_COUNT', 'value' => '25'],
            'match_kind' => 'direct',
            'operator' => '<=',
            'comparison' => ['expression' => '$pallets <= self::MAX_PALLET_COUNT'],
            'evidence_match' => [
                'assessment_status' => 'undecided',
                'usable_evidences' => [['title' => '上限件数', 'quote' => '最大パレット数は未決', 'version_match' => 'match']],
                'missing_information' => [],
            ],
        ];

        $matcher = new PrecedentMatcher;
        $before = $matcher->match($unseen, ReviewPrecedent::with('feedbacks')->get());
        self::assertSame($pB->id, $before['matched_precedents'][0]['id']);
        self::assertSame('neutral', $before['matched_precedents'][0]['feedback_summary']['presentation_status']);
        self::assertSame('neutral', $before['matched_precedents'][1]['feedback_summary']['presentation_status']);
        self::assertSame($before['matched_precedents'][0]['base_score'], $before['matched_precedents'][1]['base_score']);

        // Record feedback via existing PATCH route from ANOTHER project (no new API route!)
        // Mark pB as not_helpful, pA as helpful
        $this->actingAs($otherUser)->patchJson("/api/projects/{$projectB->id}/precedents/{$pB->id}", [
            'feedback' => ['verdict' => 'not_helpful', 'reason' => '単位が不足していた'],
        ])->assertOk();
        $this->actingAs($otherUser)->patchJson("/api/projects/{$projectB->id}/precedents/{$pA->id}", [
            'feedback' => ['verdict' => 'helpful', 'reason' => '確認項目が明確だった'],
        ])->assertOk();

        // Append a second judgment later -> history is preserved (append-only, never overwritten!)
        $this->actingAs($otherUser)->patchJson("/api/projects/{$projectB->id}/precedents/{$pB->id}", [
            'feedback' => ['verdict' => 'helpful', 'reason' => '別案件では参考になった'],
        ])->assertOk();
        self::assertSame(2, ReviewPrecedentFeedback::query()->where('review_precedent_id', $pB->id)->count());

        // All 3 judgment states MUST remain untouched after feedback!
        $pA->refresh();
        $pB->refresh();
        self::assertSame(['accepted_as_kari', 'undecided', 'not_reflected'], [$pA->candidate_disposition, $pA->spec_decision_status, $pA->code_reflection_status]);
        self::assertSame(['accepted_as_kari', 'undecided', 'not_reflected'], [$pB->candidate_disposition, $pB->spec_decision_status, $pB->code_reflection_status]);

        // After feedback: pA MUST now outrank pB with clear before/after explanation!
        $after = $matcher->match($unseen, ReviewPrecedent::with('feedbacks')->get());
        self::assertSame($pA->id, $after['matched_precedents'][0]['id']);
        self::assertSame('recommended', $after['matched_precedents'][0]['feedback_summary']['presentation_status']);
        self::assertSame(2, $after['matched_precedents'][0]['feedback_adjustment']);
        self::assertSame(0, $after['matched_precedents'][1]['feedback_adjustment']);
        self::assertStringContainsString('役立った 1 / 役立たなかった 0', $after['matched_precedents'][0]['ranking_change_note']);
        self::assertJsonStringEqualsJsonString(
            '{"facts_transferable":false,"auto_confirmed":false,"auto_excluded":false}',
            json_encode(array_intersect_key($after, ['facts_transferable' => true, 'auto_confirmed' => true, 'auto_excluded' => true]), JSON_THROW_ON_ERROR),
        );
        self::assertSame('Bの質問形式', $after['matched_precedents'][1]['question_pattern']);

        // Shared precedent本体 cannot be modified by another project (feedback only!)
        $this->actingAs($otherUser)->patchJson("/api/projects/{$projectB->id}/precedents/{$pA->id}", [
            'spec_decision_status' => 'confirmed',
        ])->assertForbidden();
    }
}

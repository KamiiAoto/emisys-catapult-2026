<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 人が判断した確認方法の再利用事例。
 * 候補採否・仕様決定・コード反映の 3 状態は互いに独立して管理する。
 *
 * @property list<string> $effective_evidence_types
 * @property list<string> $conditions_to_verify
 * @property array<string, float|int>|null $structural_features_json
 * @property list<array{from: string, to: string, note: ?string, corrected_by: ?int, corrected_at: string}>|null $role_correction_history
 */
#[Fillable([
    'project_id',
    'source_candidate_id',
    'created_by',
    'title',
    'is_shared_pattern',
    'is_synthetic',
    'origin_kind',
    'match_kind',
    'operator_family',
    'value_kind',
    'usage_shape',
    'value_role',
    'structural_features_json',
    'role_source',
    'role_correction_history',
    'evidence_pattern',
    'version_relation',
    'target_version',
    'target_scope',
    'candidate_disposition',
    'spec_decision_status',
    'code_reflection_status',
    'effective_evidence_types',
    'conditions_to_verify',
    'question_pattern',
    'developer_note',
])]
class ReviewPrecedent extends Model
{
    public const CANDIDATE_DISPOSITIONS = ['pending', 'accepted_as_kari', 'rejected_not_kari', 'deferred'];

    public const SPEC_DECISION_STATUSES = ['undecided', 'confirmed', 'conflicting', 'needs_developer_check', 'not_applicable'];

    public const CODE_REFLECTION_STATUSES = ['not_reflected', 'reflected', 'not_needed', 'pending_review'];

    public const VALUE_ROLES = [
        'upper_limit',
        'lower_limit',
        'time_boundary',
        'technical_guard',
        'step_unit',
        'unit_rate',
        'business_multiplier',
        'technical_conversion',
        'unknown',
    ];

    /**
     * @return HasMany<ReviewPrecedentFeedback, $this>
     */
    public function feedbacks(): HasMany
    {
        return $this->hasMany(ReviewPrecedentFeedback::class, 'review_precedent_id')->orderByDesc('id');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function canEditInProject(?int $projectId): bool
    {
        return $projectId !== null
            && (int) $this->project_id === $projectId
            && ! $this->is_synthetic
            && $this->role_source === 'human';
    }

    protected function casts(): array
    {
        return [
            'is_shared_pattern' => 'boolean',
            'is_synthetic' => 'boolean',
            'effective_evidence_types' => 'array',
            'conditions_to_verify' => 'array',
            'structural_features_json' => 'array',
            'role_correction_history' => 'array',
        ];
    }
}

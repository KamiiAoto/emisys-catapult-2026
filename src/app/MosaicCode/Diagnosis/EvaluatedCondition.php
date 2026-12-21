<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

/**
 * Stage 3 evidence-reconciled evaluation projection of a ConditionFact (G3-P01-F1 / Sections 3, 5.4, 6.1, 8).
 */
final readonly class EvaluatedCondition
{
    /**
     * @param  list<string>  $applicableSupportingEvidenceIds
     * @param  list<string>  $applicableContradictingEvidenceIds
     * @param  list<string>  $inapplicableEvidenceIds
     * @param  list<string>  $evaluationNotes
     */
    public function __construct(
        public ConditionFact $condition,
        public ConditionEvaluationState $evaluatedState,
        public array $applicableSupportingEvidenceIds,
        public array $applicableContradictingEvidenceIds,
        public array $inapplicableEvidenceIds = [],
        public array $evaluationNotes = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->condition->id,
            'description' => $this->condition->description,
            'category' => $this->condition->category->value,
            'asserted_status' => $this->condition->status,
            'evaluated_state' => $this->evaluatedState->value,
            'applicable_supporting_evidence_ids' => $this->applicableSupportingEvidenceIds,
            'applicable_contradicting_evidence_ids' => $this->applicableContradictingEvidenceIds,
            'inapplicable_evidence_ids' => $this->inapplicableEvidenceIds,
            'evaluation_notes' => $this->evaluationNotes,
        ];
    }
}

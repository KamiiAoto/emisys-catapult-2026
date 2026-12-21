<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

use App\MosaicCode\Graph\GraphInput;
use InvalidArgumentException;

/**
 * Evidence-evaluated projection of a DiagnosticHypothesis (G3-P01 / Sections 7 & 13).
 */
final readonly class EvaluatedHypothesis
{
    public DiagnosticHypothesis $hypothesis;

    public HypothesisEvaluationStatus $status;

    /** @var list<string> */
    public array $supportingConditionIds;

    /** @var list<string> */
    public array $contradictingConditionIds;

    /** @var list<string> */
    public array $undeterminedConditionIds;

    /** @var list<string> */
    public array $supportingEvidenceIds;

    /** @var list<string> */
    public array $contradictingEvidenceIds;

    /** @var list<string> */
    public array $conflictedConditionIds;

    /**
     * @param  list<string>  $supportingConditionIds
     * @param  list<string>  $contradictingConditionIds
     * @param  list<string>  $undeterminedConditionIds
     * @param  list<string>  $supportingEvidenceIds
     * @param  list<string>  $contradictingEvidenceIds
     * @param  list<string>  $conflictedConditionIds
     */
    public function __construct(
        mixed $hypothesis,
        mixed $status,
        mixed $supportingConditionIds = [],
        mixed $contradictingConditionIds = [],
        mixed $undeterminedConditionIds = [],
        mixed $supportingEvidenceIds = [],
        mixed $contradictingEvidenceIds = [],
        mixed $conflictedConditionIds = [],
    ) {
        if (! $hypothesis instanceof DiagnosticHypothesis) {
            throw new InvalidArgumentException('hypothesis must be an instance of DiagnosticHypothesis.');
        }

        if (! $status instanceof HypothesisEvaluationStatus) {
            throw new InvalidArgumentException('status must be an instance of HypothesisEvaluationStatus.');
        }

        $this->hypothesis = $hypothesis;
        $this->status = $status;
        $this->supportingConditionIds = self::validateList($supportingConditionIds, 'supportingConditionIds');
        $this->contradictingConditionIds = self::validateList($contradictingConditionIds, 'contradictingConditionIds');
        $this->undeterminedConditionIds = self::validateList($undeterminedConditionIds, 'undeterminedConditionIds');
        $this->supportingEvidenceIds = self::validateList($supportingEvidenceIds, 'supportingEvidenceIds');
        $this->contradictingEvidenceIds = self::validateList($contradictingEvidenceIds, 'contradictingEvidenceIds');
        $this->conflictedConditionIds = self::validateList($conflictedConditionIds, 'conflictedConditionIds');
    }

    /**
     * @return list<string>
     */
    private static function validateList(mixed $list, string $field): array
    {
        if (! is_array($list) || ! array_is_list($list)) {
            throw new InvalidArgumentException("{$field} must be a list of non-blank strings.");
        }
        /** @var array<string, string> $seen */
        $seen = [];
        foreach ($list as $idx => $entry) {
            $id = GraphInput::nonBlankString($entry, "{$field}.{$idx}");
            $seen['id:'.$id] = $id;
        }
        $ids = array_values($seen);
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'hypothesis' => $this->hypothesis->toArray(),
            'evaluation_status' => $this->status->value,
            'supporting_condition_ids' => $this->supportingConditionIds,
            'contradicting_condition_ids' => $this->contradictingConditionIds,
            'undetermined_condition_ids' => $this->undeterminedConditionIds,
            'supporting_evidence_ids' => $this->supportingEvidenceIds,
            'contradicting_evidence_ids' => $this->contradictingEvidenceIds,
            'conflicted_condition_ids' => $this->conflictedConditionIds,
        ];
    }
}

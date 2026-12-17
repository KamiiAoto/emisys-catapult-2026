<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\SnapshotId;
use InvalidArgumentException;

/**
 * Sealed, immutable result of running AtlasAdoptionGate on a sealed AtlasPatternEvaluation
 * (G3-P02-F1 / CE-03, CE-04, CE-05 / INV-ATLAS-02, 03, 06, 07).
 *
 * Produced EXCLUSIVELY via `AtlasAdoptionEvaluation::evaluate()` (delegated by `AtlasAdoptionGate`)
 * so callers cannot forge `adopted = true` or bypass strict boolean/rule-identity/conflict checks.
 */
final readonly class AtlasAdoptionEvaluation
{
    public AtlasRuleIdentity $ruleIdentity;

    public string $ruleId;

    public string $ruleVersion;

    public string $ruleContentDigest;

    public ?string $conditionId;

    public AtlasAdoptionDecisionState $decisionState;

    public AtlasAdoptionStatus $status;

    public bool $adopted;

    /** @var list<string> */
    public array $missingAuditKeys;

    /** @var list<string> */
    public array $conflictedAuditKeys;

    /** @var list<string> */
    public array $notes;

    public string $evaluationDigest;

    /**
     * @param  list<string>  $missingAuditKeys
     * @param  list<string>  $conflictedAuditKeys
     * @param  list<string>  $notes
     */
    private function __construct(
        AtlasRuleIdentity $ruleIdentity,
        ?string $conditionId,
        AtlasAdoptionDecisionState $decisionState,
        AtlasAdoptionStatus $status,
        bool $adopted,
        string $patternEvaluationDigest,
        array $missingAuditKeys = [],
        array $conflictedAuditKeys = [],
        array $notes = [],
    ) {
        $this->ruleIdentity = $ruleIdentity;
        $this->ruleId = $ruleIdentity->ruleId;
        $this->ruleVersion = $ruleIdentity->ruleVersion;
        $this->ruleContentDigest = $ruleIdentity->contentDigest;
        $this->conditionId = $conditionId;
        $this->decisionState = $decisionState;
        $this->status = $status;
        $this->adopted = $adopted;

        $m = array_values(array_unique($missingAuditKeys));
        sort($m, SORT_STRING);
        $this->missingAuditKeys = $m;

        $c = array_values(array_unique($conflictedAuditKeys));
        sort($c, SORT_STRING);
        $this->conflictedAuditKeys = $c;

        $n = array_values(array_unique($notes));
        sort($n, SORT_STRING);
        $this->notes = $n;

        $payload = json_encode([
            'rule_identity' => $this->ruleIdentity->toArray(),
            'condition_id' => $this->conditionId,
            'decision_state' => $this->decisionState->value,
            'status' => $this->status->value,
            'adopted' => $this->adopted,
            'pattern_evaluation_digest' => $patternEvaluationDigest,
            'missing_audit_keys' => $this->missingAuditKeys,
            'conflicted_audit_keys' => $this->conflictedAuditKeys,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->evaluationDigest = hash('sha256', is_string($payload) ? $payload : '');
    }

    /**
     * Sole public factory evaluating independent adoption/rejection records, mandatory audits, and behavioral observations.
     *
     * Accepts either a single `?AtlasAdoptionRecord` OR a `list<AtlasAdoptionRecord>` to allow
     * order-independent detection of competing approval + rejection records (CE-05).
     *
     * @param  mixed  $adoption  AtlasAdoptionRecord|list<AtlasAdoptionRecord>|null
     * @param  mixed  $authorizedActors  list<string>
     * @param  mixed  $behavioralObservations  list<bool>
     * @param  mixed  $requiredAuditKeys  list<string>
     * @param  mixed  $auditFacts  list<AtlasFactRecord>
     */
    public static function evaluate(
        mixed $evaluation,
        mixed $adoption,
        mixed $authorizedActors,
        mixed $behavioralObservations = [],
        mixed $requiredAuditKeys = [],
        mixed $auditFacts = [],
        mixed $requiresBehavioralObservation = false,
        mixed $observationsAreSyntacticOnly = false,
        mixed $expectedRule = null,
    ): self {
        if (! $evaluation instanceof AtlasPatternEvaluation) {
            throw new InvalidArgumentException('evaluation must be an instance of AtlasPatternEvaluation.');
        }

        if ($expectedRule !== null) {
            if (! $expectedRule instanceof AtlasPatternRule) {
                throw new InvalidArgumentException('expectedRule must be an AtlasPatternRule or null.');
            }
            if (! $evaluation->matchesRule($expectedRule)) {
                throw new InvalidArgumentException(
                    "Pattern evaluation for {$evaluation->ruleCompositeKey()} does not match expected rule {$expectedRule->compositeKey()}.",
                );
            }
        }

        $reqBehav = GraphInput::strictBool($requiresBehavioralObservation, 'requiresBehavioralObservation') || $evaluation->requiresBehavioralObservation;
        $synOnly = GraphInput::strictBool($observationsAreSyntacticOnly, 'observationsAreSyntacticOnly') || $evaluation->syntacticVsBehavioralWarning !== null;

        if (! is_array($authorizedActors) || ! array_is_list($authorizedActors)) {
            throw new InvalidArgumentException('authorizedActors must be a list of non-blank strings.');
        }
        $actors = [];
        foreach ($authorizedActors as $i => $actor) {
            $actors[] = GraphInput::nonBlankString($actor, "authorizedActors[{$i}]");
        }

        if (! is_array($behavioralObservations) || ! array_is_list($behavioralObservations)) {
            throw new InvalidArgumentException('behavioralObservations must be a list of strict booleans.');
        }
        $obsSet = [];
        foreach ($behavioralObservations as $i => $obs) {
            $val = GraphInput::strictBool($obs, "behavioralObservations[{$i}]");
            $obsSet[$val ? '1' : '0'] = $val;
        }

        if (! is_array($requiredAuditKeys) || ! array_is_list($requiredAuditKeys)) {
            throw new InvalidArgumentException('requiredAuditKeys must be a list of non-blank strings.');
        }
        $cleanAuditKeys = [];
        foreach ($requiredAuditKeys as $i => $ak) {
            $cleanAuditKeys[] = GraphInput::nonBlankString($ak, "requiredAuditKeys[{$i}]");
        }

        if (! is_array($auditFacts) || ! array_is_list($auditFacts)) {
            throw new InvalidArgumentException('auditFacts must be a list of AtlasFactRecord.');
        }
        $cleanAuditKeys = array_values(array_unique([...$cleanAuditKeys, ...$evaluation->requiredAuditKeys]));
        $cleanAuditFacts = [];
        foreach ($auditFacts as $i => $fact) {
            if (! $fact instanceof AtlasFactRecord) {
                throw new InvalidArgumentException("auditFacts[{$i}] must be an instance of AtlasFactRecord.");
            }
            $cleanAuditFacts[] = $fact;
        }

        // Normalize adoption input: null, single record, or list of records
        $records = [];
        if ($adoption instanceof AtlasAdoptionRecord) {
            $records = [$adoption];
        } elseif (is_array($adoption)) {
            if (! array_is_list($adoption)) {
                throw new InvalidArgumentException('adoption record collection must be a list of AtlasAdoptionRecord.');
            }
            foreach ($adoption as $i => $rec) {
                if (! $rec instanceof AtlasAdoptionRecord) {
                    throw new InvalidArgumentException("adoption[{$i}] must be an instance of AtlasAdoptionRecord.");
                }
                $records[] = $rec;
            }
        } elseif ($adoption !== null) {
            throw new InvalidArgumentException('adoption must be an AtlasAdoptionRecord, list<AtlasAdoptionRecord>, or null.');
        }

        // 1. Pattern evaluation must be Applicable, ELIGIBLE_FOR_REVIEW, ruleAccepted=true, mappingEstablished=true, guard=[true], exception=[false]
        if (
            $evaluation->applicabilityStatus !== AtlasApplicabilityStatus::Applicable
            || $evaluation->sa01State !== AtlasEvaluationState::EligibleForReview
            || $evaluation->derivedConditionId === null
            || ! $evaluation->ruleAccepted
            || ! $evaluation->mappingEstablished
            || $evaluation->guardValues !== [true]
            || $evaluation->exceptionValues !== [false]
        ) {
            return new self(
                ruleIdentity: $evaluation->ruleIdentity,
                conditionId: $evaluation->derivedConditionId,
                decisionState: AtlasAdoptionDecisionState::NotEligible,
                status: AtlasAdoptionStatus::NotEstablished,
                adopted: false,
                patternEvaluationDigest: $evaluation->evaluationDigest,
                notes: ['pattern_evaluation_not_eligible_for_review:'.$evaluation->sa01State->value],
            );
        }

        // 2. Evaluate ALL candidate adoption/rejection records order-independently (CE-03 & CE-05)
        if ($records === []) {
            return new self(
                ruleIdentity: $evaluation->ruleIdentity,
                conditionId: $evaluation->derivedConditionId,
                decisionState: AtlasAdoptionDecisionState::EligibleAwaitingAdoption,
                status: AtlasAdoptionStatus::NotEstablished,
                adopted: false,
                patternEvaluationDigest: $evaluation->evaluationDigest,
                notes: ['missing_independent_adoption_record'],
            );
        }

        $hasAuthorizedApproval = false;
        $hasAuthorizedRejection = false;
        $mismatchNotes = [];

        foreach ($records as $record) {
            $recMismatches = self::checkRecordBinding($record, $evaluation, $actors);
            if ($recMismatches !== []) {
                foreach ($recMismatches as $m) {
                    $mismatchNotes[] = $m;
                }

                continue;
            }

            if ($record->approved) {
                $hasAuthorizedApproval = true;
            } else {
                $hasAuthorizedRejection = true;
            }
        }

        // Order-independent approval vs rejection conflict detection (CE-05)
        if ($hasAuthorizedApproval && $hasAuthorizedRejection) {
            return new self(
                ruleIdentity: $evaluation->ruleIdentity,
                conditionId: $evaluation->derivedConditionId,
                decisionState: AtlasAdoptionDecisionState::Conflict,
                status: AtlasAdoptionStatus::AdoptionConflict,
                adopted: false,
                patternEvaluationDigest: $evaluation->evaluationDigest,
                notes: [...$mismatchNotes, 'competing_authorized_approval_and_rejection_records'],
            );
        }

        // Explicit authorized rejection distinct from missing/not-eligible (CE-05)
        if ($hasAuthorizedRejection) {
            return new self(
                ruleIdentity: $evaluation->ruleIdentity,
                conditionId: $evaluation->derivedConditionId,
                decisionState: AtlasAdoptionDecisionState::Rejected,
                status: AtlasAdoptionStatus::Rejected,
                adopted: false,
                patternEvaluationDigest: $evaluation->evaluationDigest,
                notes: [...$mismatchNotes, 'explicitly_rejected_by_authorized_actor'],
            );
        }

        if (! $hasAuthorizedApproval) {
            return new self(
                ruleIdentity: $evaluation->ruleIdentity,
                conditionId: $evaluation->derivedConditionId,
                decisionState: AtlasAdoptionDecisionState::InapplicableRecord,
                status: AtlasAdoptionStatus::NotEstablished,
                adopted: false,
                patternEvaluationDigest: $evaluation->evaluationDigest,
                notes: $mismatchNotes !== [] ? $mismatchNotes : ['missing_independent_adoption_record'],
            );
        }

        // 3. Shared EC-A01-R mandatory audit check
        if ($cleanAuditKeys !== []) {
            $auditCheck = self::evaluateMandatoryAudits(
                $cleanAuditKeys,
                $cleanAuditFacts,
                $evaluation->scope,
                $evaluation->snapshot,
                $evaluation->targetId,
            );
            if ($auditCheck['missing'] !== [] || $auditCheck['conflicted'] !== []) {
                return new self(
                    ruleIdentity: $evaluation->ruleIdentity,
                    conditionId: $evaluation->derivedConditionId,
                    decisionState: AtlasAdoptionDecisionState::Adopted,
                    status: AtlasAdoptionStatus::HoldAudit,
                    adopted: false,
                    patternEvaluationDigest: $evaluation->evaluationDigest,
                    missingAuditKeys: $auditCheck['missing'],
                    conflictedAuditKeys: $auditCheck['conflicted'],
                    notes: [...$mismatchNotes, 'mandatory_audit_obligations_incomplete_or_conflicted'],
                );
            }
        }

        // 4. Distinguish syntactic-only observation from behavioral dependency (SA-01 x-x+y guard)
        if ($reqBehav && $synOnly) {
            return new self(
                ruleIdentity: $evaluation->ruleIdentity,
                conditionId: $evaluation->derivedConditionId,
                decisionState: AtlasAdoptionDecisionState::Adopted,
                status: AtlasAdoptionStatus::Unknown,
                adopted: true,
                patternEvaluationDigest: $evaluation->evaluationDigest,
                notes: [...$mismatchNotes, 'syntactic_only_observation_rejected_for_behavioral_condition'],
            );
        }

        // 5. Exact SA-01 `diagnose()` observation 4-value classification
        $hasTrue = isset($obsSet['1']);
        $hasFalse = isset($obsSet['0']);

        if ($hasTrue && $hasFalse) {
            $status = AtlasAdoptionStatus::Conflict;
        } elseif ($hasTrue) {
            $status = AtlasAdoptionStatus::Satisfied;
        } elseif ($hasFalse) {
            $status = AtlasAdoptionStatus::Violated;
        } else {
            $status = AtlasAdoptionStatus::Unknown;
        }

        return new self(
            ruleIdentity: $evaluation->ruleIdentity,
            conditionId: $evaluation->derivedConditionId,
            decisionState: AtlasAdoptionDecisionState::Adopted,
            status: $status,
            adopted: true,
            patternEvaluationDigest: $evaluation->evaluationDigest,
            notes: $mismatchNotes,
        );
    }

    /**
     * Single shared mandatory-audit evaluator reused across AtlasAdoptionGate and AtlasDiagnosisBundle (Section 14).
     *
     * @param  list<string>  $requiredAuditKeys
     * @param  list<AtlasFactRecord>  $auditFacts
     * @return array{missing: list<string>, conflicted: list<string>}
     */
    public static function evaluateMandatoryAudits(
        array $requiredAuditKeys,
        array $auditFacts,
        string $scope,
        SnapshotId $snapshot,
        string $targetId,
    ): array {
        $uniqueKeys = array_values(array_unique($requiredAuditKeys));
        sort($uniqueKeys, SORT_STRING);

        $missing = [];
        $conflicted = [];

        foreach ($uniqueKeys as $auditKey) {
            $seenTrue = false;
            $seenFalse = false;
            foreach ($auditFacts as $fact) {
                if (! $fact->isEligibleFor($auditKey, $scope, $snapshot, $targetId)) {
                    continue;
                }
                if ($fact->value) {
                    $seenTrue = true;
                } else {
                    $seenFalse = true;
                }
            }
            if ($seenTrue && $seenFalse) {
                $conflicted[] = $auditKey;
            } elseif (! $seenTrue && ! $seenFalse) {
                $missing[] = $auditKey;
            }
        }

        return [
            'missing' => $missing,
            'conflicted' => $conflicted,
        ];
    }

    public function ruleCompositeKey(): string
    {
        return $this->ruleIdentity->compositeKey();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'rule_id' => $this->ruleId,
            'rule_version' => $this->ruleVersion,
            'rule_content_digest' => $this->ruleContentDigest,
            'condition_id' => $this->conditionId,
            'decision_state' => $this->decisionState->value,
            'status' => $this->status->value,
            'adopted' => $this->adopted,
            'missing_audit_keys' => $this->missingAuditKeys,
            'conflicted_audit_keys' => $this->conflictedAuditKeys,
            'notes' => $this->notes,
            'evaluation_digest' => $this->evaluationDigest,
        ];
    }

    /**
     * @param  list<string>  $authorizedActors
     * @return list<string>
     */
    private static function checkRecordBinding(
        AtlasAdoptionRecord $record,
        AtlasPatternEvaluation $evaluation,
        array $authorizedActors,
    ): array {
        $notes = [];
        if ($record->ruleId !== $evaluation->ruleId) {
            $notes[] = 'adoption_rule_mismatch';
        }
        if ($record->ruleVersion !== $evaluation->ruleVersion) {
            $notes[] = 'adoption_rule_version_mismatch';
        }
        if (! hash_equals($evaluation->ruleContentDigest, $record->ruleContentDigest)) {
            $notes[] = 'adoption_rule_content_digest_mismatch';
        }
        if ($record->conditionId !== $evaluation->derivedConditionId) {
            $notes[] = 'adoption_condition_mismatch';
        }
        if ($record->scope !== $evaluation->scope) {
            $notes[] = 'adoption_scope_mismatch';
        }
        if (! $record->snapshot->equals($evaluation->snapshot)) {
            $notes[] = 'adoption_snapshot_stale_or_mismatch';
        }
        if ($record->target !== null && ! AtlasPatternEvaluation::hasConsistentTargetReferences($record->target, $record->snapshot)) {
            $notes[] = 'adoption_target_nested_reference_mismatch';
        }
        if ($record->targetId !== $evaluation->targetId || AtlasPatternEvaluation::subject($record->target) !== AtlasPatternEvaluation::subject($evaluation->target)) {
            $notes[] = 'adoption_target_mismatch';
        }
        if (! in_array($record->actor, $authorizedActors, true)) {
            $notes[] = 'adoption_unauthorized_actor:'.$record->actor;
        }

        return $notes;
    }
}

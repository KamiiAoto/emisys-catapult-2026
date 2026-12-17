<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Diagnosis\TraversalRequirement;
use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use InvalidArgumentException;

/**
 * Sealed, immutable OBS-G3-R4-01 caller trust boundary declaration (G3-P02-F1 / CE-04, CE-07 / INV-ATLAS-05, 07).
 *
 * Produced EXCLUSIVELY via `AtlasPolicyDeclaration::evaluate()` so callers cannot forge inconsistent
 * waiver grants, coerce boolean flags from non-strict callers, or bypass traversal/coverage obligations.
 */
final readonly class AtlasPolicyDeclaration
{
    /** @var list<ResolutionConditionBasis> */
    public array $conditionBases;

    /** @var list<string> */
    public array $requiredStructureKinds;

    /** @var list<RelationType> */
    public array $requiredRelationTypes;

    /** @var list<string> */
    public array $requiredEvidenceKinds;

    /** @var list<string> */
    public array $requiredAuditKeys;

    /** @var list<string> */
    public array $missingAuditKeys;

    /** @var list<string> */
    public array $conflictedAuditKeys;

    public bool $auditContractPinned;

    public bool $anyConditionDependsOnAbsenceOfUnobservedCode;

    public bool $coverageWaiverRequested;

    public bool $coverageWaiverGranted;

    public bool $effectiveRequireCoverageForResolution;

    public bool $effectiveRequireCompleteExploration;

    public ?string $coverageWaiverReason;

    public string $resolutionClaimScope;

    /** @var list<string> */
    public array $coverageWaiverDeniedReasons;

    public string $directSdaBypassDisclaimer;

    /**
     * @param  list<ResolutionConditionBasis>  $conditionBases
     * @param  list<string>  $requiredStructureKinds
     * @param  list<RelationType>  $requiredRelationTypes
     * @param  list<string>  $requiredEvidenceKinds
     * @param  list<string>  $requiredAuditKeys
     * @param  list<string>  $missingAuditKeys
     * @param  list<string>  $conflictedAuditKeys
     * @param  list<string>  $coverageWaiverDeniedReasons
     */
    private function __construct(
        array $conditionBases,
        array $requiredStructureKinds,
        array $requiredRelationTypes,
        array $requiredEvidenceKinds,
        array $requiredAuditKeys,
        array $missingAuditKeys,
        array $conflictedAuditKeys,
        bool $auditContractPinned,
        bool $anyConditionDependsOnAbsenceOfUnobservedCode,
        bool $coverageWaiverRequested,
        bool $coverageWaiverGranted,
        bool $effectiveRequireCoverageForResolution,
        bool $effectiveRequireCompleteExploration,
        ?string $coverageWaiverReason,
        string $resolutionClaimScope,
        array $coverageWaiverDeniedReasons = [],
    ) {
        $this->conditionBases = $conditionBases;
        $this->requiredStructureKinds = $requiredStructureKinds;
        $this->requiredRelationTypes = $requiredRelationTypes;
        $this->requiredEvidenceKinds = $requiredEvidenceKinds;
        $this->requiredAuditKeys = $requiredAuditKeys;
        $this->missingAuditKeys = $missingAuditKeys;
        $this->conflictedAuditKeys = $conflictedAuditKeys;
        $this->auditContractPinned = $auditContractPinned;
        $this->anyConditionDependsOnAbsenceOfUnobservedCode = $anyConditionDependsOnAbsenceOfUnobservedCode;
        $this->coverageWaiverRequested = $coverageWaiverRequested;
        $this->coverageWaiverGranted = $coverageWaiverGranted;
        $this->effectiveRequireCoverageForResolution = $effectiveRequireCoverageForResolution;
        $this->effectiveRequireCompleteExploration = $effectiveRequireCompleteExploration;
        $this->coverageWaiverReason = $coverageWaiverReason;
        $this->resolutionClaimScope = $resolutionClaimScope;

        $denied = array_values(array_unique($coverageWaiverDeniedReasons));
        sort($denied, SORT_STRING);
        $this->coverageWaiverDeniedReasons = $denied;

        $this->directSdaBypassDisclaimer = 'OBS-G3-R4-01 policy guards apply ONLY when DiagnosisInput is constructed through AtlasDiagnosisAssembler; direct calls to StructuralDeficiencyDiagnoser bypassing the Atlas layer are outside this guarantee.';
    }

    /**
     * Sole public factory evaluating OBS-G3-R4-01 coverage/exploration policy from validated obligations (CE-04, CE-07).
     *
     * @param  mixed  $requiredResolutionConditionIds  list<string>
     * @param  mixed  $basesByConditionId  array<string, ResolutionConditionBasis>
     * @param  mixed  $declaredTraversalRequirements  list<TraversalRequirement>
     * @param  mixed  $requiredAuditKeys  list<string>
     * @param  mixed  $missingAuditKeys  list<string>
     * @param  mixed  $conflictedAuditKeys  list<string>
     * @param  mixed  $extraWaiverDeniedReasons  list<string>
     */
    public static function evaluate(
        mixed $target,
        mixed $snapshot,
        mixed $requiredResolutionConditionIds,
        mixed $basesByConditionId,
        mixed $declaredTraversalRequirements,
        mixed $requiredAuditKeys,
        mixed $missingAuditKeys,
        mixed $conflictedAuditKeys,
        mixed $auditContractPinned,
        mixed $allowCoverageWaiver,
        mixed $coverageWaiverReason,
        mixed $resolutionClaimScope,
        mixed $requireCompleteExploration,
        mixed $extraWaiverDeniedReasons = [],
        ?AtlasEvidenceSupport $evidenceSupport = null,
    ): self {
        if (! $target instanceof DiagnosisTarget) {
            throw new InvalidArgumentException('target must be a DiagnosisTarget.');
        }
        if (! $snapshot instanceof SnapshotId) {
            throw new InvalidArgumentException('snapshot must be a SnapshotId.');
        }
        if (! is_array($requiredResolutionConditionIds) || ! array_is_list($requiredResolutionConditionIds)) {
            throw new InvalidArgumentException('requiredResolutionConditionIds must be a list of strings.');
        }
        if (! is_array($basesByConditionId)) {
            throw new InvalidArgumentException('basesByConditionId must be an array.');
        }
        if (! is_array($declaredTraversalRequirements) || ! array_is_list($declaredTraversalRequirements)) {
            throw new InvalidArgumentException('declaredTraversalRequirements must be a list of TraversalRequirement.');
        }
        if (! is_array($requiredAuditKeys) || ! array_is_list($requiredAuditKeys)) {
            throw new InvalidArgumentException('requiredAuditKeys must be a list of strings.');
        }
        if (! is_array($missingAuditKeys) || ! array_is_list($missingAuditKeys)) {
            throw new InvalidArgumentException('missingAuditKeys must be a list of strings.');
        }
        if (! is_array($conflictedAuditKeys) || ! array_is_list($conflictedAuditKeys)) {
            throw new InvalidArgumentException('conflictedAuditKeys must be a list of strings.');
        }
        if (! is_array($extraWaiverDeniedReasons) || ! array_is_list($extraWaiverDeniedReasons)) {
            throw new InvalidArgumentException('extraWaiverDeniedReasons must be a list of strings.');
        }

        $pinned = GraphInput::strictBool($auditContractPinned, 'auditContractPinned');
        $waiverReq = GraphInput::strictBool($allowCoverageWaiver, 'allowCoverageWaiver');
        $waiverReason = $coverageWaiverReason === null ? null : GraphInput::nonBlankString($coverageWaiverReason, 'coverageWaiverReason');
        $claimOverride = $resolutionClaimScope === null ? null : GraphInput::nonBlankString($resolutionClaimScope, 'resolutionClaimScope');
        $reqExplore = GraphInput::strictBool($requireCompleteExploration, 'requireCompleteExploration');

        $cleanReqIds = [];
        foreach ($requiredResolutionConditionIds as $i => $cid) {
            $cleanReqIds[] = GraphInput::nonBlankString($cid, "requiredResolutionConditionIds[{$i}]");
        }
        $cleanReqIds = array_values(array_unique($cleanReqIds));
        sort($cleanReqIds, SORT_STRING);

        $cleanAudits = [];
        foreach ($requiredAuditKeys as $i => $ak) {
            $cleanAudits[] = GraphInput::nonBlankString($ak, "requiredAuditKeys[{$i}]");
        }
        $cleanAudits = array_values(array_unique($cleanAudits));
        sort($cleanAudits, SORT_STRING);

        $cleanMissing = [];
        foreach ($missingAuditKeys as $i => $ak) {
            $cleanMissing[] = GraphInput::nonBlankString($ak, "missingAuditKeys[{$i}]");
        }
        $cleanMissing = array_values(array_unique($cleanMissing));
        sort($cleanMissing, SORT_STRING);

        $cleanConflicted = [];
        foreach ($conflictedAuditKeys as $i => $ak) {
            $cleanConflicted[] = GraphInput::nonBlankString($ak, "conflictedAuditKeys[{$i}]");
        }
        $cleanConflicted = array_values(array_unique($cleanConflicted));
        sort($cleanConflicted, SORT_STRING);

        $waiverDeniedReasons = [];
        foreach ($extraWaiverDeniedReasons as $i => $r) {
            $waiverDeniedReasons[] = GraphInput::nonBlankString($r, "extraWaiverDeniedReasons[{$i}]");
        }

        $activeBases = [];
        $allRequiredStructures = [];
        $allRequiredRelationsByName = [];
        $allRequiredEvidenceKinds = [];
        $anyAbsenceDep = false;
        $hasAnyTraversalSpec = false;

        foreach ($declaredTraversalRequirements as $i => $tr) {
            if (! $tr instanceof TraversalRequirement) {
                throw new InvalidArgumentException("declaredTraversalRequirements[{$i}] must be a TraversalRequirement.");
            }
            $hasAnyTraversalSpec = true;
            foreach ($tr->requiredRelationTypes as $rt) {
                $allRequiredRelationsByName[$rt->name] = $rt;
            }
        }

        // CE-07d: Explicit traversal requirements preclude local coverage waiver!
        if ($declaredTraversalRequirements !== []) {
            $waiverDeniedReasons[] = 'request_declares_traversal_requirements';
        }

        foreach ($cleanReqIds as $reqCondId) {
            if ($waiverReq && ! AtlasNamespaceGuard::isReserved($reqCondId)
                && ! ($evidenceSupport?->verifiesLocalCondition($target, $reqCondId) ?? false)) {
                $waiverDeniedReasons[] = 'local_condition_without_current_passing_verification:'.$reqCondId;
            }
            $basis = $basesByConditionId[$reqCondId] ?? null;
            if (! $basis instanceof ResolutionConditionBasis || $basis->conditionId !== $reqCondId) {
                $waiverDeniedReasons[] = 'missing_resolution_condition_basis:'.$reqCondId;

                continue;
            }

            $activeBases[] = $basis;
            foreach ($basis->requiredAuditKeys as $key) {
                if (! in_array($key, $cleanAudits, true)) {
                    $waiverDeniedReasons[] = 'basis_audit_not_evaluated:'.$key;
                }
            }
            foreach ($basis->requiredStructureKinds as $sk) {
                $allRequiredStructures[] = $sk;
            }
            foreach ($basis->requiredRelationTypes as $rt) {
                $allRequiredRelationsByName[$rt->name] = $rt;
            }
            foreach ($basis->requiredEvidenceKinds as $ek) {
                $allRequiredEvidenceKinds[] = $ek;
            }
            if ($basis->dependsOnAbsenceOfUnobservedCode) {
                $anyAbsenceDep = true;
            }
            if ($basis->requiredTraversalSpecs !== []) {
                $hasAnyTraversalSpec = true;
            }

            // PREP-R1 Conditions 1, 2, 3: strictly from actual requirements, NEVER category label
            if ($basis->requiredRelationTypes !== []) {
                $waiverDeniedReasons[] = 'condition_requires_relation_types:'.$reqCondId;
            }
            if ($basis->requiredTraversalSpecs !== [] || $basis->requiredStructureKinds !== []) {
                $waiverDeniedReasons[] = 'condition_requires_structure_or_traversal:'.$reqCondId;
            }
            if ($basis->dependsOnAbsenceOfUnobservedCode) {
                $waiverDeniedReasons[] = 'condition_depends_on_absence_of_unobserved_code:'.$reqCondId;
            }
        }

        if ($waiverReq && ! array_any($cleanReqIds, static fn (string $id): bool => ! AtlasNamespaceGuard::isReserved($id))) {
            $waiverDeniedReasons[] = 'no_explicit_resolution_conditions_with_basis';
        }

        // PREP-R1 Condition 4: target in-scope + focusLocation verified hash matching current snapshot + audits pinned/complete
        if ($target->targetGranularity === DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE) {
            $waiverDeniedReasons[] = 'target_is_out_of_scope_file';
        }
        if (
            $target->focusLocation === null
            || $target->focusLocation->contentSha256 === null
            || ! $target->focusLocation->snapshot->equals($snapshot)
        ) {
            $waiverDeniedReasons[] = 'target_focus_location_unverified_or_missing_hash';
        }
        if ($cleanAudits !== [] && (! $pinned || $cleanMissing !== [] || $cleanConflicted !== [])) {
            $waiverDeniedReasons[] = 'mandatory_audits_incomplete_or_unpinned';
        }

        // PREP-R1 Condition 5: explicit waiver reason and explicit resolution claim scope
        if ($waiverReq) {
            if ($waiverReason === null) {
                $waiverDeniedReasons[] = 'missing_coverage_waiver_reason';
            }
            if ($claimOverride === null) {
                $waiverDeniedReasons[] = 'missing_resolution_claim_scope';
            }
        }

        $waiverGranted = $waiverReq && $waiverDeniedReasons === [];
        $effectiveRequireCoverage = ! $waiverGranted;
        $effectiveRequireCompleteExploration = $reqExplore
            || $allRequiredRelationsByName !== []
            || $hasAnyTraversalSpec;

        $allRequiredStructures = array_values(array_unique($allRequiredStructures));
        sort($allRequiredStructures, SORT_STRING);
        ksort($allRequiredRelationsByName, SORT_STRING);
        $allRequiredRelations = array_values($allRequiredRelationsByName);
        $allRequiredEvidenceKinds = array_values(array_unique($allRequiredEvidenceKinds));
        sort($allRequiredEvidenceKinds, SORT_STRING);

        $claimScope = $claimOverride
            ?? ($activeBases !== [] ? $activeBases[0]->resolutionClaimScope : 'Declared analysis scope only; no Level D or intent completeness claimed.');

        return new self(
            conditionBases: $activeBases,
            requiredStructureKinds: $allRequiredStructures,
            requiredRelationTypes: $allRequiredRelations,
            requiredEvidenceKinds: $allRequiredEvidenceKinds,
            requiredAuditKeys: $cleanAudits,
            missingAuditKeys: $cleanMissing,
            conflictedAuditKeys: $cleanConflicted,
            auditContractPinned: $pinned,
            anyConditionDependsOnAbsenceOfUnobservedCode: $anyAbsenceDep,
            coverageWaiverRequested: $waiverReq,
            coverageWaiverGranted: $waiverGranted,
            effectiveRequireCoverageForResolution: $effectiveRequireCoverage,
            effectiveRequireCompleteExploration: $effectiveRequireCompleteExploration,
            coverageWaiverReason: $waiverReason,
            resolutionClaimScope: $claimScope,
            coverageWaiverDeniedReasons: $waiverReq ? $waiverDeniedReasons : [],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'condition_bases' => array_map(static fn (ResolutionConditionBasis $b): array => $b->toArray(), $this->conditionBases),
            'required_structure_kinds' => $this->requiredStructureKinds,
            'required_relation_types' => array_map(static fn (RelationType $r): string => $r->name, $this->requiredRelationTypes),
            'required_evidence_kinds' => $this->requiredEvidenceKinds,
            'required_audit_keys' => $this->requiredAuditKeys,
            'missing_audit_keys' => $this->missingAuditKeys,
            'conflicted_audit_keys' => $this->conflictedAuditKeys,
            'audit_contract_pinned' => $this->auditContractPinned,
            'any_condition_depends_on_absence_of_unobserved_code' => $this->anyConditionDependsOnAbsenceOfUnobservedCode,
            'coverage_waiver_requested' => $this->coverageWaiverRequested,
            'coverage_waiver_granted' => $this->coverageWaiverGranted,
            'effective_require_coverage_for_resolution' => $this->effectiveRequireCoverageForResolution,
            'effective_require_complete_exploration' => $this->effectiveRequireCompleteExploration,
            'coverage_waiver_reason' => $this->coverageWaiverReason,
            'resolution_claim_scope' => $this->resolutionClaimScope,
            'coverage_waiver_denied_reasons' => $this->coverageWaiverDeniedReasons,
            'direct_sda_bypass_disclaimer' => $this->directSdaBypassDisclaimer,
        ];
    }
}

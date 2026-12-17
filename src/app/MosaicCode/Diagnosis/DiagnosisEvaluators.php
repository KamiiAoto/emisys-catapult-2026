<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\Traversal\TraversalResult;

/**
 * Dedicated Stage 2 (Evidence & Traversal Applicability), Stage 3 (Condition Evaluation),
 * Stage 4 (Open-World Hypothesis Evaluation), and Stage 6 (Perturb Discriminator Analysis)
 * evaluator keeping DiagnosisResult focused on pipeline orchestration (G3-P01-F1 / Section 13).
 */
final class DiagnosisEvaluators
{
    private const VERSION_DEPENDENT_EVIDENCE_KINDS = [
        DiagnosisEvidence::KIND_CODE_OBSERVATION => true,
        DiagnosisEvidence::KIND_MARKER_OBSERVATION => true,
        DiagnosisEvidence::KIND_VERIFICATION_RECORD => true,
    ];

    private const FILE_SCOPED_OBSERVATION_KINDS = [
        DiagnosisEvidence::KIND_CODE_OBSERVATION => true,
        DiagnosisEvidence::KIND_MARKER_OBSERVATION => true,
        DiagnosisEvidence::KIND_VERIFICATION_RECORD => true,
    ];

    /**
     * Stage 2A: Determine which validated DiagnosisEvidence items are actually applicable
     * to the diagnosis target and current snapshot, together with each evidence's effective
     * condition scope (`null` = unrestricted, `non-empty list<string>` = restricted) and
     * HX01-B positive-use ineligibility set, without mutating DiagnosisEvidence
     * (CE-G3-R1-02a, 02b / CE-G3-R2-02b / CE-G3-R3-01 / INV-F3-01, 02, 06 / HX01-B).
     *
     * @param  array<string, DiagnosisEvidence>  $evidenceById
     * @return array{
     *     applicableById: array<string, DiagnosisEvidence>,
     *     effectiveConditionScopeById: array<string, non-empty-list<string>|null>,
     *     inapplicableReasons: array<string, string>,
     *     gaps: list<string>,
     *     positiveUseIneligibleIds: list<string>,
     * }
     */
    public static function evaluateEvidenceApplicability(
        DiagnosisInput $input,
        array $evidenceById,
    ): array {
        $target = $input->target;
        $snap = $input->graph->snapshot;

        /** @var array<string, DiagnosisEvidence> $directlyApplicableById */
        $directlyApplicableById = [];
        /** @var array<string, non-empty-list<string>|null> $effectiveConditionScopeById */
        $effectiveConditionScopeById = [];
        /** @var array<string, DiagnosisEvidence> $carryForwardCandidates */
        $carryForwardCandidates = [];
        /** @var array<string, string> $inapplicableReasons */
        $inapplicableReasons = [];
        /** @var list<string> $gaps */
        $gaps = [];
        /** @var array<string, string> $positiveUseIneligibleMap */
        $positiveUseIneligibleMap = [];

        ksort($evidenceById, SORT_STRING);

        // Pass 1 (CE-G3-R2-02b / INV-F3-01, 06): Validate all non-carry-forward evidences first through
        // target/snapshot/file rules so carry-forward revalidation can NEVER read raw unvalidated `$evidenceById`.
        foreach ($evidenceById as $ev) {
            $eid = $ev->id;

            // Target / file scoping check shared across ALL evidence kinds (Section 3 & 5.1).
            $scopeFailure = self::checkEvidenceTargetScope($ev, $target);
            if ($scopeFailure !== null) {
                $inapplicableReasons[$eid] = $scopeFailure;
                $gaps[] = "evidence_inapplicable:{$eid}:{$scopeFailure}";

                continue;
            }

            if ($ev->crossSnapshotPolicy === DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD) {
                $carryForwardCandidates[$eid] = $ev;

                continue;
            }

            $isVersionDependent = isset(self::VERSION_DEPENDENT_EVIDENCE_KINDS[$ev->kind]);
            if ($ev->boundSnapshot === null) {
                if ($isVersionDependent) {
                    $inapplicableReasons[$eid] = 'version_dependent_evidence_missing_bound_snapshot';
                    $gaps[] = "evidence_inapplicable:{$eid}:version_dependent_evidence_missing_bound_snapshot";

                    continue;
                }
                if ($ev->crossSnapshotPolicy !== DiagnosisEvidence::SNAPSHOT_POLICY_CROSS_SNAPSHOT_SPECIFICATION) {
                    $inapplicableReasons[$eid] = 'evidence_unbound_to_snapshot_without_cross_snapshot_policy';
                    $gaps[] = "evidence_inapplicable:{$eid}:evidence_unbound_to_snapshot_without_cross_snapshot_policy";

                    continue;
                }
            }

            $directlyApplicableById[$eid] = $ev;
            $effectiveConditionScopeById[$eid] = $ev->applicableConditionIds === [] ? null : $ev->applicableConditionIds;
            if ($ev->isPassingVerificationRecord() && ! self::isVerificationLocationEligibleForPositiveUse($ev, $input)) {
                $positiveUseIneligibleMap['id:'.$eid] = $eid;
                $gaps[] = "verification_record_location_ineligible_for_positive_use:{$eid}";
            }
        }

        $applicableById = $directlyApplicableById;

        // Pass 2 (CE-G3-R2-02b / CE-G3-R3-01 / INV-F3-02, 03, 06): Validate `reverified_carry_forward` evidences
        // STRICTLY against Pass-1 `$directlyApplicableById` and restrict effective condition scope to the
        // intersection of `$ev` and `$revEv` (never expanding beyond either, never confusing empty intersection with unrestricted).
        foreach ($carryForwardCandidates as $ev) {
            $eid = $ev->id;
            $revId = $ev->reverificationEvidenceId;
            if ($revId === null || $revId === $eid) {
                $inapplicableReasons[$eid] = 'carry_forward_self_or_missing_reverification';
                $gaps[] = "evidence_inapplicable:{$eid}:carry_forward_self_or_missing_reverification";

                continue;
            }

            // Must exist in `$directlyApplicableById` (proving target/file/KARI applicability AND non-carry-forward -> no cycles/chains!).
            $revEv = $directlyApplicableById[$revId] ?? null;
            if (
                $revEv === null
                || ! $revEv->isPassingVerificationRecord()
                || $revEv->boundSnapshot === null
                || ! $revEv->boundSnapshot->equals($snap)
                || ! self::isVerificationLocationEligibleForPositiveUse($revEv, $input)
            ) {
                $inapplicableReasons[$eid] = 'carry_forward_reverification_inapplicable_or_failed';
                $gaps[] = "evidence_inapplicable:{$eid}:carry_forward_reverification_inapplicable_or_failed";

                continue;
            }

            // Require explicit correspondence between reverification record and the carried-forward evidence ID.
            $explicitTargetId = $revEv->reverifiedEvidenceId ?? ($revEv->attributes['reverified_evidence_id'] ?? null);
            if ($explicitTargetId !== $eid) {
                $inapplicableReasons[$eid] = 'carry_forward_reverification_missing_explicit_evidence_link';
                $gaps[] = "evidence_inapplicable:{$eid}:carry_forward_reverification_missing_explicit_evidence_link";

                continue;
            }

            // Compute effective condition scope as exact intersection of $ev and $revEv (INV-F3-02 / CE-G3-R3-01).
            // `[]` on DiagnosisEvidence means unrestricted (universal set); disjoint non-empty sets yield empty -> REJECT!
            $evScope = $ev->applicableConditionIds;
            $revScope = $revEv->applicableConditionIds;
            if ($evScope === [] && $revScope === []) {
                $effectiveScope = null;
            } elseif ($evScope === []) {
                $effectiveScope = $revScope;
            } elseif ($revScope === []) {
                $effectiveScope = $evScope;
            } else {
                $intersection = array_values(array_intersect($evScope, $revScope));
                if ($intersection === []) {
                    $inapplicableReasons[$eid] = 'carry_forward_reverification_condition_scope_mismatch';
                    $gaps[] = "evidence_inapplicable:{$eid}:carry_forward_reverification_condition_scope_mismatch";

                    continue;
                }
                sort($intersection, SORT_STRING);
                $effectiveScope = $intersection;
            }

            // Guard against multiple conflicting reverification records on the current snapshot targeting the same $eid.
            $hasConflictingFailedReverification = false;
            foreach ($directlyApplicableById as $otherEv) {
                if ($otherEv->id === $revId || ! $otherEv->isFailingVerificationRecord()) {
                    continue;
                }
                if ($otherEv->boundSnapshot === null || ! $otherEv->boundSnapshot->equals($snap)) {
                    continue;
                }
                $otherTarget = $otherEv->reverifiedEvidenceId ?? ($otherEv->attributes['reverified_evidence_id'] ?? null);
                if ($otherTarget !== $eid) {
                    continue;
                }
                $otherScope = $otherEv->applicableConditionIds;
                $overlaps = $otherScope === []
                    || $effectiveScope === null
                    || array_intersect($otherScope, $effectiveScope) !== [];
                if ($overlaps) {
                    $hasConflictingFailedReverification = true;
                    break;
                }
            }
            if ($hasConflictingFailedReverification) {
                $inapplicableReasons[$eid] = 'carry_forward_reverification_conflicting_failed_record';
                $gaps[] = "evidence_inapplicable:{$eid}:carry_forward_reverification_conflicting_failed_record";

                continue;
            }

            $applicableById[$eid] = $ev;
            $effectiveConditionScopeById[$eid] = $effectiveScope;
            if ($ev->isPassingVerificationRecord() && ! self::isVerificationLocationEligibleForPositiveUse($ev, $input)) {
                $positiveUseIneligibleMap['id:'.$eid] = $eid;
                $gaps[] = "verification_record_location_ineligible_for_positive_use:{$eid}";
            }
        }

        ksort($applicableById, SORT_STRING);
        ksort($effectiveConditionScopeById, SORT_STRING);

        $gaps = array_values(array_unique($gaps));
        sort($gaps, SORT_STRING);

        $positiveUseIneligibleIds = array_values($positiveUseIneligibleMap);
        sort($positiveUseIneligibleIds, SORT_STRING);

        return [
            'applicableById' => $applicableById,
            'effectiveConditionScopeById' => $effectiveConditionScopeById,
            'inapplicableReasons' => $inapplicableReasons,
            'gaps' => $gaps,
            'positiveUseIneligibleIds' => $positiveUseIneligibleIds,
        ];
    }

    /**
     * HX01-B: Determine whether a physical-location-bearing verification_record satisfies
     * applicable manifest range and known-hash constraints for positive use.
     */
    private static function isVerificationLocationEligibleForPositiveUse(
        DiagnosisEvidence $ev,
        DiagnosisInput $input,
    ): bool {
        if ($ev->kind !== DiagnosisEvidence::KIND_VERIFICATION_RECORD || $ev->location === null) {
            return true;
        }

        $manifest = $input->manifest;
        if ($manifest === null) {
            return true;
        }

        $snap = $input->graph->snapshot;
        $location = $ev->location;
        if (! $manifest->snapshot->equals($snap) || ! $location->snapshot->equals($snap)) {
            return false;
        }

        foreach ($manifest->files as $file) {
            if ($file->logicalPath !== $location->path) {
                continue;
            }
            if (
                ! $file->snapshot->equals($snap)
                || $location->endLine > $file->lineCount
                || ($location->contentSha256 !== null && ! hash_equals($file->contentSha256, $location->contentSha256))
            ) {
                return false;
            }
        }

        if ($input->coverageReport !== null && $input->coverageReport->snapshot->equals($snap)) {
            foreach ($input->coverageReport->fileRecords as $record) {
                if (
                    $record->logicalPath === $location->path
                    && $location->contentSha256 !== null
                    && ! hash_equals($record->contentSha256, $location->contentSha256)
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function checkEvidenceTargetScope(DiagnosisEvidence $ev, DiagnosisTarget $target): ?string
    {
        if ($ev->targetNodeId !== null && $target->structureRef?->nodeId !== $ev->targetNodeId) {
            return 'evidence_target_node_mismatch';
        }
        if ($ev->targetKariCode !== null && $target->kariCode !== $ev->targetKariCode) {
            return 'evidence_target_kari_code_mismatch';
        }
        if (
            isset(self::FILE_SCOPED_OBSERVATION_KINDS[$ev->kind])
            && $ev->location !== null
            && $target->focusLocation !== null
            && $ev->location->path !== $target->focusLocation->path
            && $ev->targetNodeId === null
            && $ev->targetKariCode === null
        ) {
            return 'observation_location_file_mismatch';
        }

        return null;
    }

    /**
     * Stage 2B: Determine which attached Wayfarer TraversalResults are structurally applicable
     * to the diagnosis target and declared TraversalRequirements (CE-G3-R1-01a, 01b, 01c).
     *
     * Uses stable content-derived traversal identifiers (`t:<queryDigest12>`) instead of input
     * array indices so results are strictly order-invariant.
     *
     * @return array{
     *     applicable: list<array{stableId: string, result: TraversalResult, requireCompleteResultSet: bool}>,
     *     inapplicableNotes: list<string>,
     *     unmetRequirementIds: list<string>,
     * }
     */
    public static function evaluateTraversalApplicability(DiagnosisInput $input): array
    {
        $target = $input->target;
        $graph = $input->graph;

        // Precompute direct Contains-children of target node when target is an enclosing proxy
        // (e.g. enclosing class for a PHP class constant).
        /** @var array<string, true> $enclosingMemberIds */
        $enclosingMemberIds = [];
        if (
            $target->structureRef !== null
            && $target->targetGranularity !== DiagnosisTarget::GRANULARITY_EXACT_NODE
            && $target->targetGranularity !== DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE
        ) {
            foreach ($graph->edges as $edge) {
                if ($edge->type === RelationType::Contains && $edge->source->nodeId === $target->structureRef->nodeId) {
                    $enclosingMemberIds[$edge->target->nodeId] = true;
                }
            }
        }

        // Deduplicate & canonically order traversals by stable query+binding digest (order-invariance!).
        /** @var array<string, array{stableId: string, result: TraversalResult}> $canonicalByKey */
        $canonicalByKey = [];
        foreach ($input->traversalResults as $tr) {
            $stableId = 't:'.substr($tr->binding->queryDigest, 0, 12);
            $dedupKey = $tr->binding->queryDigest.'|'.$tr->binding->evidenceDigest.'|'.$tr->outcome->value;
            $canonicalByKey[$dedupKey] = ['stableId' => $stableId, 'result' => $tr];
        }
        ksort($canonicalByKey, SORT_STRING);

        $applicable = [];
        $inapplicableNotes = [];
        /** @var array<string, bool> $reqSatisfied */
        $reqSatisfied = [];
        foreach ($input->traversalRequirements as $req) {
            $reqSatisfied[$req->id] = false;
        }

        foreach ($canonicalByKey as $entry) {
            $tr = $entry['result'];
            $stableId = $entry['stableId'];

            $structurallyAligned = self::isTraversalStructurallyAlignedWithTarget($tr, $target, $enclosingMemberIds, $graph);

            if ($input->traversalRequirements !== []) {
                $matchedAnyReq = false;
                $requireCompleteResults = false;
                foreach ($input->traversalRequirements as $req) {
                    if ($req->matches($tr)) {
                        $matchedAnyReq = true;
                        if ($structurallyAligned) {
                            $reqSatisfied[$req->id] = true;
                            if ($req->requireCompleteResultSet) {
                                $requireCompleteResults = true;
                            }
                        }
                    }
                }
                if ($matchedAnyReq && $structurallyAligned) {
                    $applicable[] = [
                        'stableId' => $stableId,
                        'result' => $tr,
                        'requireCompleteResultSet' => $requireCompleteResults,
                    ];
                } else {
                    $reason = $matchedAnyReq ? 'not_structurally_aligned_with_target' : 'does_not_match_declared_traversal_requirement';
                    $inapplicableNotes[] = "{$stableId}:{$reason}";
                }
            } else {
                // Without explicit TraversalRequirements, only traversals whose query start or query target
                // corresponds structurally to the diagnosis target (never merely appearing inside subgraph,
                // and never disjoint nodes on the same snapshot!) are applicable.
                if ($structurallyAligned) {
                    $applicable[] = [
                        'stableId' => $stableId,
                        'result' => $tr,
                        'requireCompleteResultSet' => false,
                    ];
                } else {
                    $inapplicableNotes[] = "{$stableId}:inapplicable_unrelated_to_diagnosis_target";
                }
            }
        }

        $unmetReqIds = [];
        foreach ($reqSatisfied as $reqId => $met) {
            if (! $met) {
                $unmetReqIds[] = $reqId;
            }
        }
        sort($unmetReqIds, SORT_STRING);
        $inapplicableNotes = array_values(array_unique($inapplicableNotes));
        sort($inapplicableNotes, SORT_STRING);

        return [
            'applicable' => $applicable,
            'inapplicableNotes' => $inapplicableNotes,
            'unmetRequirementIds' => $unmetReqIds,
        ];
    }

    /**
     * @param  array<string, true>  $enclosingMemberIds
     */
    private static function isTraversalStructurallyAlignedWithTarget(
        TraversalResult $tr,
        DiagnosisTarget $target,
        array $enclosingMemberIds,
        GraphResult $graph,
    ): bool {
        if ($target->structureRef === null || $target->targetGranularity === DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE) {
            return false;
        }

        $targetId = $target->structureRef->nodeId;
        $startId = $tr->query->start->nodeId;
        $endId = $tr->query->target?->nodeId;

        if ($startId === $targetId || $endId === $targetId) {
            return true;
        }

        if (isset($enclosingMemberIds[$startId]) || ($endId !== null && isset($enclosingMemberIds[$endId]))) {
            return true;
        }

        // Also allow if target is a method inside an enclosing class that is explicitly the query start/target
        // ONLY when the edge is a direct Contains relation involving target.
        if ($tr->query->allowedRelationTypes === [RelationType::Contains]) {
            foreach ($graph->edges as $edge) {
                if (
                    $edge->type === RelationType::Contains
                    && $edge->target->nodeId === $targetId
                    && ($edge->source->nodeId === $startId || $edge->source->nodeId === $endId)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Stage 3: Evaluate every ConditionFact into SAT / UNSAT / UNKNOWN / CONFLICT
     * based strictly on applicable supporting/contradicting evidence, effective condition scope,
     * verification outcome semantics, positive-use eligibility, and polarity consistency
     * (INV-F3-01, 02, 03, 06 / HX01-B).
     *
     * Formal SDA and Atlas entrypoints, as well as callers consuming evaluateEvidenceApplicability(),
     * MUST pass both `effectiveConditionScopeById` and `positiveUseIneligibleIds`. Low-level calls
     * omitting optional arguments evaluate only the supplied context and do not constitute
     * full physical-reference-verified diagnosis.
     *
     * @param  list<ConditionFact>  $sortedConditions
     * @param  array<string, DiagnosisEvidence>  $applicableEvidenceById
     * @param  array<string, non-empty-list<string>|null>  $effectiveConditionScopeById
     * @param  list<string>  $positiveUseIneligibleIds
     * @return array{
     *     evaluatedById: array<string, EvaluatedCondition>,
     *     knownConditions: list<ConditionFact>,
     *     unsatisfiedConditions: list<ConditionFact>,
     *     undeterminedConditions: list<ConditionFact>,
     *     conflictedConditions: list<ConditionFact>,
     *     gaps: list<string>,
     * }
     */
    public static function evaluateConditions(
        array $sortedConditions,
        array $applicableEvidenceById,
        array $effectiveConditionScopeById = [],
        array $positiveUseIneligibleIds = [],
    ): array {
        /** @var array<string, EvaluatedCondition> $evaluatedById */
        $evaluatedById = [];
        $knownConditions = [];
        $unsatisfiedConditions = [];
        $undeterminedConditions = [];
        $conflictedConditions = [];
        $gaps = [];
        $positiveUseIneligibleLookup = self::indexPositiveUseIneligibleIds($positiveUseIneligibleIds);

        foreach ($sortedConditions as $cond) {
            $appSup = [];
            $appCon = [];
            $inapp = [];
            $notes = [];
            $hasFailedVerificationInSupport = false;
            $hasPassedVerificationInContradiction = false;

            foreach ($cond->supportingEvidenceIds as $eid) {
                $ev = $applicableEvidenceById[$eid] ?? null;
                if ($ev === null) {
                    $inapp[] = $eid;
                    $gaps[] = "condition_references_inapplicable_evidence:{$cond->id}:{$eid}";

                    continue;
                }
                $effScope = array_key_exists($eid, $effectiveConditionScopeById)
                    ? $effectiveConditionScopeById[$eid]
                    : ($ev->applicableConditionIds === [] ? null : $ev->applicableConditionIds);
                if ($effScope !== null && ! in_array($cond->id, $effScope, true)) {
                    $inapp[] = $eid;
                    $gaps[] = "evidence_not_scoped_to_condition:{$cond->id}:{$eid}";

                    continue;
                }
                // INV-F3-03 / CE-G3-R3-04: Verification records supporting satisfaction MUST be explicitly `passed`.
                if ($ev->kind === DiagnosisEvidence::KIND_VERIFICATION_RECORD) {
                    if (! $ev->isPassingVerificationRecord()) {
                        $inapp[] = $eid;
                        $outcome = $ev->resolveVerificationOutcome();
                        if ($ev->isFailingVerificationRecord()) {
                            $hasFailedVerificationInSupport = true;
                            $gaps[] = "verification_record_failed_cannot_support_condition:{$cond->id}:{$eid}";
                        } else {
                            $gaps[] = "verification_record_not_passing_for_support:{$cond->id}:{$eid}:{$outcome}";
                        }

                        continue;
                    }
                    // HX01-B: Passing verification records with ineligible physical locations cannot support satisfaction.
                    if (isset($positiveUseIneligibleLookup['id:'.$eid])) {
                        $inapp[] = $eid;
                        $gaps[] = "verification_record_location_ineligible_for_positive_support:{$cond->id}:{$eid}";

                        continue;
                    }
                }
                $appSup[] = $eid;
            }

            foreach ($cond->contradictingEvidenceIds as $eid) {
                $ev = $applicableEvidenceById[$eid] ?? null;
                if ($ev === null) {
                    $inapp[] = $eid;
                    $gaps[] = "condition_references_inapplicable_evidence:{$cond->id}:{$eid}";

                    continue;
                }
                $effScope = array_key_exists($eid, $effectiveConditionScopeById)
                    ? $effectiveConditionScopeById[$eid]
                    : ($ev->applicableConditionIds === [] ? null : $ev->applicableConditionIds);
                if ($effScope !== null && ! in_array($cond->id, $effScope, true)) {
                    $inapp[] = $eid;
                    $gaps[] = "evidence_not_scoped_to_condition:{$cond->id}:{$eid}";

                    continue;
                }
                // INV-F3-03 / CE-G3-R3-04: Verification records backing refutation MUST be explicitly `failed`.
                if ($ev->kind === DiagnosisEvidence::KIND_VERIFICATION_RECORD) {
                    if (! $ev->isFailingVerificationRecord()) {
                        $inapp[] = $eid;
                        $outcome = $ev->resolveVerificationOutcome();
                        if ($ev->isPassingVerificationRecord()) {
                            $hasPassedVerificationInContradiction = true;
                            $gaps[] = "verification_record_passed_cannot_contradict_condition:{$cond->id}:{$eid}";
                        } else {
                            $gaps[] = "verification_record_not_failing_for_contradiction:{$cond->id}:{$eid}:{$outcome}";
                        }

                        continue;
                    }
                }
                $appCon[] = $eid;
            }

            $inapp = array_values(array_unique($inapp));
            sort($inapp, SORT_STRING);

            $hasDualApplicable = $appSup !== [] && $appCon !== [];
            $hasSameIdPolarityClash = array_intersect($cond->supportingEvidenceIds, $cond->contradictingEvidenceIds) !== [];

            if ($cond->status === ConditionFact::STATUS_CONFLICTED || $hasDualApplicable || $hasSameIdPolarityClash) {
                $state = ConditionEvaluationState::Conflict;
                if ($hasDualApplicable) {
                    $notes[] = 'opposing_applicable_supporting_and_contradicting_evidence';
                }
                if ($hasSameIdPolarityClash) {
                    $notes[] = 'same_evidence_id_cited_as_both_supporting_and_contradicting';
                }
            } elseif ($cond->status === ConditionFact::STATUS_KNOWN_SATISFIED) {
                if ($hasFailedVerificationInSupport) {
                    // CE-G3-R3-04 / INV-F3-03: Asserted SATISFIED citing an explicit failed verification record -> CONFLICT (never SAT/Supported!).
                    $state = ConditionEvaluationState::Conflict;
                    $notes[] = 'asserted_satisfied_contradicts_failed_verification_record';
                    $gaps[] = "condition_polarity_conflict:{$cond->id}";
                } elseif ($appSup === [] && $appCon !== []) {
                    // CE-02d: Asserted SATISFIED backed only by contradicting evidence -> CONFLICT (never knownConditions!).
                    $state = ConditionEvaluationState::Conflict;
                    $notes[] = 'asserted_satisfied_contradicts_only_contradicting_evidence';
                    $gaps[] = "condition_polarity_conflict:{$cond->id}";
                } elseif ($appSup !== []) {
                    $state = ConditionEvaluationState::Satisfied;
                } else {
                    // CE-02c: Asserted SATISFIED with ZERO applicable supporting evidence -> UNKNOWN!
                    $state = ConditionEvaluationState::Unknown;
                    $notes[] = 'asserted_satisfied_without_applicable_supporting_evidence';
                    $gaps[] = "condition_lacks_applicable_supporting_evidence:{$cond->id}";
                }
            } elseif ($cond->status === ConditionFact::STATUS_KNOWN_UNSATISFIED) {
                if ($hasPassedVerificationInContradiction) {
                    // CE-G3-R3-04 / INV-F3-03: Asserted UNSATISFIED citing a passing verification record as refuter -> CONFLICT!
                    $state = ConditionEvaluationState::Conflict;
                    $notes[] = 'asserted_unsatisfied_contradicts_passing_verification_record';
                    $gaps[] = "condition_polarity_conflict:{$cond->id}";
                } elseif ($appCon === [] && $appSup !== []) {
                    // CE-02d: Asserted UNSATISFIED backed only by supporting evidence -> CONFLICT (never DeficiencyConfirmed!).
                    $state = ConditionEvaluationState::Conflict;
                    $notes[] = 'asserted_unsatisfied_contradicts_only_supporting_evidence';
                    $gaps[] = "condition_polarity_conflict:{$cond->id}";
                } elseif ($appCon !== []) {
                    $state = ConditionEvaluationState::Unsatisfied;
                } else {
                    // CE-02c: Asserted UNSATISFIED with ZERO applicable refuting evidence -> UNKNOWN (never DeficiencyConfirmed!).
                    $state = ConditionEvaluationState::Unknown;
                    $notes[] = 'asserted_unsatisfied_without_applicable_refuting_evidence';
                    $gaps[] = "condition_lacks_applicable_refuting_evidence:{$cond->id}";
                }
            } else {
                $state = ConditionEvaluationState::Unknown;
                if ($appSup !== [] || $appCon !== []) {
                    $notes[] = 'condition_marked_undetermined_despite_attached_evidence';
                }
            }

            $eval = new EvaluatedCondition(
                condition: $cond,
                evaluatedState: $state,
                applicableSupportingEvidenceIds: $appSup,
                applicableContradictingEvidenceIds: $appCon,
                inapplicableEvidenceIds: $inapp,
                evaluationNotes: $notes,
            );
            $evaluatedById[$cond->id] = $eval;

            match ($state) {
                ConditionEvaluationState::Satisfied => $knownConditions[] = $cond,
                ConditionEvaluationState::Unsatisfied => $unsatisfiedConditions[] = $cond,
                ConditionEvaluationState::Unknown => $undeterminedConditions[] = $cond,
                ConditionEvaluationState::Conflict => $conflictedConditions[] = $cond,
            };
        }

        $gaps = array_values(array_unique($gaps));
        sort($gaps, SORT_STRING);

        return [
            'evaluatedById' => $evaluatedById,
            'knownConditions' => $knownConditions,
            'unsatisfiedConditions' => $unsatisfiedConditions,
            'undeterminedConditions' => $undeterminedConditions,
            'conflictedConditions' => $conflictedConditions,
            'gaps' => $gaps,
        ];
    }

    /**
     * Build a non-numeric prefixed lookup map so numeric-string IDs (such as "0" or "7")
     * never undergo PHP integer array-key coercion (R6-01).
     *
     * @param  list<string>  $positiveUseIneligibleIds
     * @return array<string, true>
     */
    private static function indexPositiveUseIneligibleIds(array $positiveUseIneligibleIds): array
    {
        /** @var array<string, true> $lookup */
        $lookup = [];
        foreach ($positiveUseIneligibleIds as $eid) {
            if ($eid !== '') {
                $lookup['id:'.$eid] = true;
            }
        }

        return $lookup;
    }

    /**
     * Stage 4: Evaluate a single DiagnosticHypothesis against Stage 3 EvaluatedCondition states
     * under strict Kleene/epistemic logic (CE-G3-R1-03a, CE-G3-R1-03b, Section 6.2).
     *
     * Rules:
     * - `requiredSatisfiedConditionIds` is a conjunction (AND):
     *   - ANY `UNSAT` cleanly refutes the hypothesis (`Refuted`), even if other required conditions are `SAT`.
     *   - ANY `CONFLICT` records a condition conflict (`Conflicted`), preserving both conflict and refutation info.
     * - `refutingConditionIds` is a disjunction (OR) of sufficient refuters:
     *   - ANY `SAT` cleanly refutes the hypothesis (`Refuted`), even if required conditions are `SAT`.
     *   - ANY `CONFLICT` records a condition conflict (`Conflicted`).
     *   - ANY `UNKNOWN` refuter keeps an otherwise-satisfied hypothesis `Undetermined` (not yet safe to claim Supported).
     * - Priority: `CONFLICT` on any referenced condition > clean `Refuted` > `Supported` > `Undetermined`.
     *   (Note: `Supported` means consistent with all declared required conditions with backing evidence, NEVER closed-world truth.)
     *
     * @param  array<string, EvaluatedCondition>  $evaluatedConditionsById
     */
    public static function evaluateHypothesis(
        DiagnosticHypothesis $hyp,
        array $evaluatedConditionsById,
    ): EvaluatedHypothesis {
        $supportingConds = [];
        $contradictingConds = [];
        $undeterminedConds = [];
        $conflictedConds = [];
        $supportingEvs = [];
        $contradictingEvs = [];

        foreach ($hyp->requiredSatisfiedConditionIds as $cid) {
            $ec = $evaluatedConditionsById[$cid] ?? null;
            if ($ec === null || $ec->evaluatedState === ConditionEvaluationState::Unknown) {
                $undeterminedConds[] = $cid;

                continue;
            }

            if ($ec->evaluatedState === ConditionEvaluationState::Conflict) {
                $conflictedConds[] = $cid;
                $supportingEvs = [...$supportingEvs, ...$ec->applicableSupportingEvidenceIds];
                $contradictingEvs = [...$contradictingEvs, ...$ec->applicableContradictingEvidenceIds];
            } elseif ($ec->evaluatedState === ConditionEvaluationState::Satisfied) {
                $supportingConds[] = $cid;
                $supportingEvs = [...$supportingEvs, ...$ec->applicableSupportingEvidenceIds];
            } else {
                // UNSAT: cleanly refutes the conjunction (NOT a conflict!).
                $contradictingConds[] = $cid;
                $contradictingEvs = [...$contradictingEvs, ...$ec->applicableContradictingEvidenceIds];
            }
        }

        foreach ($hyp->refutingConditionIds as $cid) {
            $ec = $evaluatedConditionsById[$cid] ?? null;
            if ($ec === null || $ec->evaluatedState === ConditionEvaluationState::Unknown) {
                $undeterminedConds[] = $cid;

                continue;
            }

            if ($ec->evaluatedState === ConditionEvaluationState::Conflict) {
                $conflictedConds[] = $cid;
                $supportingEvs = [...$supportingEvs, ...$ec->applicableSupportingEvidenceIds];
                $contradictingEvs = [...$contradictingEvs, ...$ec->applicableContradictingEvidenceIds];
            } elseif ($ec->evaluatedState === ConditionEvaluationState::Satisfied) {
                // SAT refuter cleanly refutes the hypothesis even when required conditions are SAT!
                $contradictingConds[] = $cid;
                $contradictingEvs = [...$contradictingEvs, ...$ec->applicableSupportingEvidenceIds];
            }
            // UNSAT refuter: refuter ruled out; does not itself prove the hypothesis.
        }

        if ($conflictedConds !== []) {
            $status = HypothesisEvaluationStatus::Conflicted;
        } elseif ($contradictingConds !== []) {
            $status = HypothesisEvaluationStatus::Refuted;
        } elseif ($hyp->requiredSatisfiedConditionIds !== [] && $undeterminedConds === [] && count($supportingConds) === count($hyp->requiredSatisfiedConditionIds)) {
            $status = HypothesisEvaluationStatus::Supported;
        } else {
            $status = HypothesisEvaluationStatus::Undetermined;
        }

        return new EvaluatedHypothesis(
            hypothesis: $hyp,
            status: $status,
            supportingConditionIds: $supportingConds,
            contradictingConditionIds: $contradictingConds,
            undeterminedConditionIds: $undeterminedConds,
            supportingEvidenceIds: $supportingEvs,
            contradictingEvidenceIds: $contradictingEvs,
            conflictedConditionIds: $conflictedConds,
        );
    }

    /**
     * Stage 6: Counterfactually classify conditions for Perturb / Structure Atlas (CE-G3-R1-05b / Section 8).
     *
     * - Already-decided (`SAT` / `UNSAT`) conditions are NEVER placed in `discriminating_condition_ids`.
     * - `CONFLICT` conditions are placed in `conflict_resolution_condition_ids` (distinct from normal discriminators).
     * - An `UNKNOWN` condition is placed in `discriminating_condition_ids` ONLY IF setting it to `SAT` vs `UNSAT`
     *   (holding all other conditions fixed) produces distinct evaluation transitions across surviving hypotheses.
     * - Other `UNKNOWN` conditions go into `non_discriminating_undetermined_condition_ids`.
     *
     * @param  list<EvaluatedHypothesis>  $survivingHypotheses
     * @param  array<string, EvaluatedCondition>  $evaluatedConditionsById
     * @return array{
     *     discriminatingConditionIds: list<string>,
     *     conflictResolutionConditionIds: list<string>,
     *     nonDiscriminatingUndeterminedConditionIds: list<string>,
     * }
     */
    public static function classifyConditionsForPerturb(
        array $survivingHypotheses,
        array $evaluatedConditionsById,
    ): array {
        $conflictResolutionIds = [];
        $unknownCandidateIds = [];

        foreach ($evaluatedConditionsById as $ec) {
            $cid = $ec->condition->id;
            if ($ec->evaluatedState === ConditionEvaluationState::Conflict) {
                $conflictResolutionIds[] = $cid;
            } elseif ($ec->evaluatedState === ConditionEvaluationState::Unknown) {
                $unknownCandidateIds['id:'.$cid] = $cid;
            }
        }

        // Also include unknown condition IDs referenced by surviving hypotheses even if not defined in conditions.
        foreach ($survivingHypotheses as $sh) {
            foreach ($sh->undeterminedConditionIds as $cid) {
                if (! isset($evaluatedConditionsById[$cid]) || $evaluatedConditionsById[$cid]->evaluatedState === ConditionEvaluationState::Unknown) {
                    $unknownCandidateIds['id:'.$cid] = $cid;
                }
            }
        }

        $discriminating = [];
        $nonDiscriminating = [];

        $sortedUnknowns = array_values($unknownCandidateIds);
        sort($sortedUnknowns, SORT_STRING);

        $survivingKnown = array_values(array_filter(
            $survivingHypotheses,
            static fn (EvaluatedHypothesis $eh): bool => $eh->hypothesis->kind !== HypothesisKind::OtherUnidentified,
        ));

        foreach ($sortedUnknowns as $cid) {
            if (count($survivingKnown) < 2) {
                // With <2 surviving known hypotheses, check whether condition distinguishes the sole known hypothesis from open-world OtherUnidentified.
                if (count($survivingKnown) === 1 && count($survivingHypotheses) >= 2) {
                    $satStatus = self::counterfactualHypothesisStatus($survivingKnown[0]->hypothesis, $evaluatedConditionsById, $cid, ConditionEvaluationState::Satisfied);
                    $unsatStatus = self::counterfactualHypothesisStatus($survivingKnown[0]->hypothesis, $evaluatedConditionsById, $cid, ConditionEvaluationState::Unsatisfied);
                    if ($satStatus !== $unsatStatus) {
                        $discriminating[] = $cid;

                        continue;
                    }
                }
                $nonDiscriminating[] = $cid;

                continue;
            }

            // Counterfactually compare how each surviving known hypothesis reacts to SAT vs UNSAT for $cid.
            $reactions = [];
            $anyChanges = false;
            foreach ($survivingKnown as $sh) {
                $satStatus = self::counterfactualHypothesisStatus($sh->hypothesis, $evaluatedConditionsById, $cid, ConditionEvaluationState::Satisfied);
                $unsatStatus = self::counterfactualHypothesisStatus($sh->hypothesis, $evaluatedConditionsById, $cid, ConditionEvaluationState::Unsatisfied);
                if ($satStatus !== $unsatStatus) {
                    $anyChanges = true;
                }
                $reactions["{$satStatus->value}->{$unsatStatus->value}"] = true;
            }

            // Discriminates if at least one hypothesis reacts to $cid AND surviving hypotheses react differently!
            if ($anyChanges && count($reactions) > 1) {
                $discriminating[] = $cid;
            } else {
                $nonDiscriminating[] = $cid;
            }
        }

        sort($conflictResolutionIds, SORT_STRING);
        sort($discriminating, SORT_STRING);
        sort($nonDiscriminating, SORT_STRING);

        return [
            'discriminatingConditionIds' => $discriminating,
            'conflictResolutionConditionIds' => $conflictResolutionIds,
            'nonDiscriminatingUndeterminedConditionIds' => $nonDiscriminating,
        ];
    }

    /**
     * @param  array<string, EvaluatedCondition>  $baseEvaluated
     */
    private static function counterfactualHypothesisStatus(
        DiagnosticHypothesis $hyp,
        array $baseEvaluated,
        string $overrideCondId,
        ConditionEvaluationState $overrideState,
    ): HypothesisEvaluationStatus {
        $probeMap = $baseEvaluated;
        $baseFact = $baseEvaluated[$overrideCondId]->condition ?? new ConditionFact(
            $overrideCondId,
            'Counterfactual probe condition',
            DeficiencyCategory::InformationState,
            ConditionFact::STATUS_UNDETERMINED,
        );
        $probeMap[$overrideCondId] = new EvaluatedCondition(
            condition: $baseFact,
            evaluatedState: $overrideState,
            applicableSupportingEvidenceIds: $overrideState === ConditionEvaluationState::Satisfied ? ['__probe_sup__'] : [],
            applicableContradictingEvidenceIds: $overrideState === ConditionEvaluationState::Unsatisfied ? ['__probe_con__'] : [],
        );

        return self::evaluateHypothesis($hyp, $probeMap)->status;
    }
}

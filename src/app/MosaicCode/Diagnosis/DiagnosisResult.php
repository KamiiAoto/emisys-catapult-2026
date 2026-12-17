<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

use App\MosaicCode\Graph\CoverageClaim;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\CoverageVerdict;
use App\MosaicCode\Graph\FileAnalysisStatus;
use App\MosaicCode\Graph\GraphCoverageConsistencyChecker;
use App\MosaicCode\Graph\GraphDiagnostic;
use App\MosaicCode\Graph\GraphScopeValidator;
use App\MosaicCode\Graph\GraphValidator;
use App\MosaicCode\Graph\RelationCoverageStatus;
use App\MosaicCode\Graph\TargetScopeStatus;
use App\MosaicCode\Graph\Traversal\RelationScopeCoverageStatus;
use App\MosaicCode\Graph\Traversal\TraversalOutcome;
use App\MosaicCode\Graph\Traversal\TraversalResult;
use InvalidArgumentException;
use LogicException;

/**
 * Immutable, sealed SDA diagnosis result produced exclusively via `DiagnosisResult::execute()`
 * (invoked by `StructuralDeficiencyDiagnoser::diagnose()`), organized into 6 explicit stages
 * (G3-P01-F1 / Section 3):
 *
 *  Stage 1: Target, snapshot, DVB integrity/scope/coverage, and location-hash validation
 *  Stage 2: Evidence & Wayfarer traversal applicability verification
 *  Stage 3: Four-valued condition evaluation (SAT / UNSAT / UNKNOWN / CONFLICT)
 *  Stage 4: Open-world hypothesis evaluation (Kleene conjunction, sufficient refuters, OtherUnidentified)
 *  Stage 5: Deficiency classification, non-circular resolution gate, and priority status selection
 *  Stage 6: Downstream Structure Atlas / Perturb projection (`toAtlasPerturbSummary()`)
 */
final readonly class DiagnosisResult
{
    private const SUBSTANTIVE_RESOLUTION_EVIDENCE_KINDS = [
        DiagnosisEvidence::KIND_SPECIFICATION => true,
        DiagnosisEvidence::KIND_CLIENT_ANSWER => true,
        DiagnosisEvidence::KIND_VERIFICATION_RECORD => true,
        DiagnosisEvidence::KIND_RESOLUTION_ATTESTATION => true,
    ];

    /**
     * @param  list<DeficiencyCategory>  $confirmedDeficiencies
     * @param  list<DeficiencyCategory>  $suspectedDeficiencies
     * @param  list<DeficiencyCategory>  $candidateDeficiencies
     * @param  list<ConditionFact>  $knownConditions
     * @param  list<ConditionFact>  $unsatisfiedConditions
     * @param  list<ConditionFact>  $undeterminedConditions
     * @param  list<ConditionFact>  $conflictedConditions
     * @param  list<EvaluatedCondition>  $evaluatedConditions
     * @param  list<EvaluatedHypothesis>  $evaluatedHypotheses
     * @param  list<string>  $survivingHypothesisIds
     * @param  list<string>  $survivingKnownHypothesisIds
     * @param  list<string>  $discriminatingConditionIds
     * @param  list<string>  $conflictResolutionConditionIds
     * @param  list<string>  $nonDiscriminatingUndeterminedConditionIds
     * @param  list<string>  $analysisCoverageGaps
     * @param  list<string>  $explorationGaps
     * @param  list<string>  $evidenceGaps
     * @param  list<GraphDiagnostic>  $diagnostics
     */
    private function __construct(
        public DiagnosisTarget $target,
        public DiagnosisStatus $status,
        public DiagnosisSubjectBinding $binding,
        public DiagnosisAssurance $assurance,
        public DiagnosisLifecycleState $lifecycle,
        public array $confirmedDeficiencies,
        public array $suspectedDeficiencies,
        public array $candidateDeficiencies,
        public array $knownConditions,
        public array $unsatisfiedConditions,
        public array $undeterminedConditions,
        public array $conflictedConditions,
        public array $evaluatedConditions,
        public array $evaluatedHypotheses,
        public array $survivingHypothesisIds,
        public array $survivingKnownHypothesisIds,
        public array $discriminatingConditionIds,
        public array $conflictResolutionConditionIds,
        public array $nonDiscriminatingUndeterminedConditionIds,
        public array $analysisCoverageGaps,
        public array $explorationGaps,
        public array $evidenceGaps,
        public array $diagnostics,
    ) {}

    /**
     * Sole public factory executing the complete 6-stage SDA pipeline and post-condition invariants.
     */
    public static function execute(
        mixed $input,
        ?GraphValidator $graphValidator = null,
    ): self {
        if (! $input instanceof DiagnosisInput) {
            throw new InvalidArgumentException('input must be an instance of DiagnosisInput.');
        }

        $validator = $graphValidator ?? new GraphValidator;
        $graph = $input->graph;
        $target = $input->target;

        // =====================================================================
        // STAGE 1: Target, Snapshot, DVB, and Input Integrity Validation
        // =====================================================================
        /** @var list<GraphDiagnostic> $diagnostics */
        $diagnostics = [];

        // 1A. Level A: Fresh GraphValidator integrity check.
        $rawRefViolations = $validator->validate($graph);
        foreach ($rawRefViolations as $v) {
            $diagnostics[] = new GraphDiagnostic(
                $v['code'],
                $v['path'],
                "Input graph integrity violation '{$v['code']}' at '{$v['path']}'.",
            );
        }
        $inputGraphIntegrityPassed = $rawRefViolations === [];

        // 1B. Target snapshot consistency.
        if (! $target->snapshot->equals($graph->snapshot)) {
            $diagnostics[] = new GraphDiagnostic(
                'target_snapshot_mismatch',
                'target.snapshot',
                'DiagnosisTarget snapshot does not match GraphResult snapshot.',
            );
        }
        if ($target->structureRef !== null && ! $target->structureRef->snapshot->equals($graph->snapshot)) {
            $diagnostics[] = new GraphDiagnostic(
                'target_structure_snapshot_mismatch',
                'target.structureRef.snapshot',
                'DiagnosisTarget structureRef snapshot does not match GraphResult snapshot.',
            );
        }
        if ($target->focusLocation !== null && ! $target->focusLocation->snapshot->equals($graph->snapshot)) {
            $diagnostics[] = new GraphDiagnostic(
                'target_location_snapshot_mismatch',
                'target.focusLocation.snapshot',
                'DiagnosisTarget focusLocation snapshot does not match GraphResult snapshot.',
            );
        }

        // 1C. DVB verificationReport, coverageReport, and manifest consistency (CE-G3-R1-04a).
        if ($input->verificationReport !== null) {
            $vReport = $input->verificationReport;
            $vSubject = $vReport->subject;
            if (! $vSubject->matchesGraph($graph)) {
                $diagnostics[] = new GraphDiagnostic(
                    'stale_verification_report',
                    'input.verificationReport',
                    'GraphVerificationReport subject binding does not match GraphResult.',
                );
            }
            if ($input->coverageReport !== null && ! $vSubject->matchesCoverage($input->coverageReport)) {
                $diagnostics[] = new GraphDiagnostic(
                    'stale_verification_coverage_binding',
                    'input.coverageReport',
                    'GraphVerificationReport subject binding does not match CoverageReport.',
                );
            }
            if ($input->manifest !== null && ! $vSubject->matchesManifest($input->manifest)) {
                $diagnostics[] = new GraphDiagnostic(
                    'stale_verification_manifest_binding',
                    'input.manifest',
                    'GraphVerificationReport subject binding does not match AnalysisTargetManifest.',
                );
            }
            if (! $vReport->referenceIntegrityPassed) {
                $diagnostics[] = new GraphDiagnostic(
                    'verification_report_reference_integrity_failed',
                    'input.verificationReport',
                    'Attached GraphVerificationReport reports failed reference integrity.',
                );
            }
            foreach ($vReport->scopeAndRangeViolations as $diag) {
                $diagnostics[] = $diag;
            }
            foreach ($vReport->coverageViolations as $diag) {
                $diagnostics[] = $diag;
            }
        }

        if ($input->coverageReport !== null) {
            $covCheck = GraphCoverageConsistencyChecker::check(
                graph: $graph,
                coverageReport: $input->coverageReport,
                recordExpectedSnapshot: $graph->snapshot,
                recordSnapshotOwnerLabel: 'graph',
                checkSourceRangeHashAgainstCoverage: true,
            );
            foreach ($covCheck['coverageViolations'] as $diag) {
                $diagnostics[] = $diag;
            }
        }

        if ($input->manifest !== null) {
            if (! $input->manifest->snapshot->equals($graph->snapshot)) {
                $diagnostics[] = new GraphDiagnostic(
                    'manifest_snapshot_mismatch',
                    'input.manifest.snapshot',
                    'AnalysisTargetManifest snapshot does not match GraphResult snapshot.',
                );
            } elseif ($input->verificationReport === null && $inputGraphIntegrityPassed) {
                $probeCov = $input->coverageReport ?? new CoverageReport($graph->snapshot, CoverageClaim::Unestablished, [], []);
                $scopeCheck = (new GraphScopeValidator)->validate($graph, $input->manifest, $probeCov);
                foreach ($scopeCheck->scopeAndRangeViolations as $diag) {
                    $diagnostics[] = $diag;
                }
                if ($input->coverageReport !== null) {
                    foreach ($scopeCheck->coverageViolations as $diag) {
                        $diagnostics[] = $diag;
                    }
                }
            }
        }

        // 1D. Fixed file hashes & line counts from manifest/coverage for target & evidence freshness (CE-G3-R1-04b).
        /** @var array<string, string> $fileHashByPath */
        $fileHashByPath = [];
        /** @var array<string, int> $fileLineCountByPath */
        $fileLineCountByPath = [];
        if ($input->manifest !== null) {
            foreach ($input->manifest->files as $mf) {
                $fileHashByPath[$mf->logicalPath] = $mf->contentSha256;
                $fileLineCountByPath[$mf->logicalPath] = $mf->lineCount;
            }
        }
        if ($input->coverageReport !== null) {
            foreach ($input->coverageReport->fileRecords as $fr) {
                $fileHashByPath[$fr->logicalPath] = $fr->contentSha256;
            }
        }

        $targetLocationHashUnverified = false;
        if ($target->focusLocation !== null && $target->focusLocation->snapshot->equals($graph->snapshot)) {
            $tPath = $target->focusLocation->path;
            if (isset($fileHashByPath[$tPath])) {
                if ($target->focusLocation->contentSha256 !== null) {
                    if (! hash_equals($fileHashByPath[$tPath], $target->focusLocation->contentSha256)) {
                        $diagnostics[] = new GraphDiagnostic(
                            'target_content_hash_mismatch',
                            'target.focusLocation',
                            "DiagnosisTarget contentSha256 does not match snapshot file '{$tPath}'.",
                        );
                    }
                } else {
                    $targetLocationHashUnverified = true;
                }
            } elseif ($target->focusLocation->contentSha256 === null) {
                $targetLocationHashUnverified = true;
            }
            if (isset($fileLineCountByPath[$tPath]) && $fileLineCountByPath[$tPath] > 0 && $target->focusLocation->endLine > $fileLineCountByPath[$tPath]) {
                $diagnostics[] = new GraphDiagnostic(
                    'target_line_range_out_of_bounds',
                    'target.focusLocation',
                    "DiagnosisTarget endLine {$target->focusLocation->endLine} exceeds file '{$tPath}' line count {$fileLineCountByPath[$tPath]}.",
                );
            }
        }

        // CE-G3-R2-04b: Reconcile DiagnosisTarget structureRef against target StructureNode's SourceRange!
        if (
            $target->structureRef !== null
            && $target->focusLocation !== null
            && $target->targetGranularity !== DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE
            && $target->structureRef->snapshot->equals($graph->snapshot)
            && $target->focusLocation->snapshot->equals($graph->snapshot)
        ) {
            foreach ($graph->nodes as $gNode) {
                if ($gNode->reference->nodeId === $target->structureRef->nodeId && $gNode->source !== null) {
                    if ($target->focusLocation->path !== $gNode->source->path) {
                        $diagnostics[] = new GraphDiagnostic(
                            'target_location_node_file_mismatch',
                            'target.focusLocation',
                            "DiagnosisTarget focusLocation file '{$target->focusLocation->path}' does not match StructureNode '{$target->structureRef->nodeId}' file '{$gNode->source->path}'.",
                        );
                    } elseif (
                        $target->focusLocation->startLine < $gNode->source->startLine
                        || $target->focusLocation->endLine > $gNode->source->endLine
                    ) {
                        $diagnostics[] = new GraphDiagnostic(
                            'target_location_outside_node_range',
                            'target.focusLocation',
                            "DiagnosisTarget focusLocation lines {$target->focusLocation->startLine}-{$target->focusLocation->endLine} fall outside StructureNode '{$target->structureRef->nodeId}' lines {$gNode->source->startLine}-{$gNode->source->endLine}.",
                        );
                    } elseif (
                        $gNode->source->contentSha256 !== null
                        && $target->focusLocation->contentSha256 !== null
                        && ! hash_equals($gNode->source->contentSha256, $target->focusLocation->contentSha256)
                    ) {
                        $diagnostics[] = new GraphDiagnostic(
                            'target_location_node_hash_mismatch',
                            'target.focusLocation',
                            "DiagnosisTarget focusLocation contentSha256 does not match StructureNode '{$target->structureRef->nodeId}' source hash.",
                        );
                    }
                    break;
                }
            }
        }

        // 1E. Attached Wayfarer TraversalResult full graph + analysis-evidence binding check (CE-G3-R2-01a).
        $expectedTravInput = $input->toTraversalInput();
        foreach ($input->traversalResults as $tr) {
            $stableId = 't:'.substr($tr->binding->queryDigest, 0, 12);
            if (! $tr->binding->matchesGraph($graph)) {
                $diagnostics[] = new GraphDiagnostic(
                    'stale_traversal_result',
                    "traversalResults.{$stableId}",
                    "Attached TraversalResult '{$stableId}' does not match the current GraphResult or SnapshotId.",
                );
            } elseif (! $tr->binding->matchesInput($expectedTravInput)) {
                $diagnostics[] = new GraphDiagnostic(
                    'traversal_analysis_evidence_mismatch',
                    "traversalResults.{$stableId}",
                    "Attached TraversalResult '{$stableId}' was computed over different analysis evidence (verificationReport/coverageReport/manifest/unresolvedReferences/sourceAnalysisTruncated) than this DiagnosisInput.",
                );
            }
            if ($tr->outcome === TraversalOutcome::InvalidInput) {
                $diagnostics[] = new GraphDiagnostic(
                    'invalid_traversal_result',
                    "traversalResults.{$stableId}",
                    "Attached TraversalResult '{$stableId}' has InvalidInput outcome.",
                );
            }
        }

        // 1F. TraversalRequirement uniqueness & snapshot consistency.
        /** @var array<string, true> $reqIdSet */
        $reqIdSet = [];
        foreach ($input->traversalRequirements as $req) {
            if (isset($reqIdSet[$req->id])) {
                $diagnostics[] = new GraphDiagnostic(
                    'duplicate_traversal_requirement_id',
                    "traversalRequirements.{$req->id}",
                    "Duplicate TraversalRequirement ID '{$req->id}'.",
                );
            }
            $reqIdSet[$req->id] = true;
            if ($req->expectedStart !== null && ! $req->expectedStart->snapshot->equals($graph->snapshot)) {
                $diagnostics[] = new GraphDiagnostic(
                    'traversal_requirement_snapshot_mismatch',
                    "traversalRequirements.{$req->id}.expectedStart",
                    "TraversalRequirement '{$req->id}' expectedStart belongs to a different SnapshotId.",
                );
            }
            if ($req->expectedTarget !== null && ! $req->expectedTarget->snapshot->equals($graph->snapshot)) {
                $diagnostics[] = new GraphDiagnostic(
                    'traversal_requirement_snapshot_mismatch',
                    "traversalRequirements.{$req->id}.expectedTarget",
                    "TraversalRequirement '{$req->id}' expectedTarget belongs to a different SnapshotId.",
                );
            }
        }

        // 1G. Evidence uniqueness, snapshot binding, and file-hash freshness.
        /** @var array<string, DiagnosisEvidence> $evidenceById */
        $evidenceById = [];
        foreach ($input->evidences as $ev) {
            if (isset($evidenceById[$ev->id])) {
                $diagnostics[] = new GraphDiagnostic(
                    'duplicate_evidence_id',
                    "evidences.{$ev->id}",
                    "Duplicate DiagnosisEvidence ID '{$ev->id}'.",
                );

                continue;
            }
            $evidenceById[$ev->id] = $ev;

            if ($ev->boundSnapshot !== null && ! $ev->boundSnapshot->equals($graph->snapshot)) {
                $diagnostics[] = new GraphDiagnostic(
                    'stale_diagnosis_evidence',
                    "evidences.{$ev->id}.boundSnapshot",
                    "DiagnosisEvidence '{$ev->id}' is bound to a different SnapshotId.",
                );
            }
            if ($ev->location !== null) {
                if (! $ev->location->snapshot->equals($graph->snapshot)) {
                    $diagnostics[] = new GraphDiagnostic(
                        'stale_evidence_location',
                        "evidences.{$ev->id}.location",
                        "DiagnosisEvidence '{$ev->id}' location belongs to a different SnapshotId.",
                    );
                } elseif (
                    $ev->location->contentSha256 !== null
                    && isset($fileHashByPath[$ev->location->path])
                    && ! hash_equals($fileHashByPath[$ev->location->path], $ev->location->contentSha256)
                ) {
                    $diagnostics[] = new GraphDiagnostic(
                        'evidence_content_hash_mismatch',
                        "evidences.{$ev->id}.location",
                        "DiagnosisEvidence '{$ev->id}' contentSha256 does not match snapshot file '{$ev->location->path}'.",
                    );
                }
            }
        }

        // 1H. Condition uniqueness & referenced evidence validation.
        /** @var array<string, ConditionFact> $conditionById */
        $conditionById = [];
        foreach ($input->conditions as $cond) {
            if (isset($conditionById[$cond->id])) {
                $diagnostics[] = new GraphDiagnostic(
                    'duplicate_condition_id',
                    "conditions.{$cond->id}",
                    "Duplicate ConditionFact ID '{$cond->id}'.",
                );

                continue;
            }
            $conditionById[$cond->id] = $cond;

            foreach ($cond->supportingEvidenceIds as $eid) {
                if (! isset($evidenceById[$eid])) {
                    $diagnostics[] = new GraphDiagnostic(
                        'missing_referenced_evidence',
                        "conditions.{$cond->id}.supportingEvidenceIds",
                        "Condition '{$cond->id}' references unknown evidence ID '{$eid}'.",
                    );
                }
            }
            foreach ($cond->contradictingEvidenceIds as $eid) {
                if (! isset($evidenceById[$eid])) {
                    $diagnostics[] = new GraphDiagnostic(
                        'missing_referenced_evidence',
                        "conditions.{$cond->id}.contradictingEvidenceIds",
                        "Condition '{$cond->id}' references unknown evidence ID '{$eid}'.",
                    );
                }
            }
        }

        foreach ($input->requiredResolutionConditionIds as $cid) {
            if (! isset($conditionById[$cid])) {
                $diagnostics[] = new GraphDiagnostic(
                    'missing_resolution_condition',
                    'requiredResolutionConditionIds',
                    "Required resolution condition '{$cid}' is not defined in conditions.",
                );
            }
        }

        // 1I. Hypothesis uniqueness + open-world OtherUnidentified preservation (CE-G3-R1-03c).
        $hypotheses = $input->hypotheses !== [] ? $input->hypotheses : DiagnosticHypothesis::defaultOpenWorldStarterSet();
        /** @var array<string, true> $hypIdSet */
        $hypIdSet = [];
        $hasOtherUnidentified = false;
        foreach ($hypotheses as $hyp) {
            if (isset($hypIdSet[$hyp->id])) {
                $diagnostics[] = new GraphDiagnostic(
                    'duplicate_hypothesis_id',
                    "hypotheses.{$hyp->id}",
                    "Duplicate DiagnosticHypothesis ID '{$hyp->id}'.",
                );
            }
            $hypIdSet[$hyp->id] = true;
            if ($hyp->kind === HypothesisKind::OtherUnidentified) {
                $hasOtherUnidentified = true;
            }
        }
        $openWorldSentinelAutoAdded = false;
        if (! $hasOtherUnidentified) {
            // Reserve every input ID, including hypotheses that will be refuted.
            $sentinelId = 'hyp.other_unidentified';
            if (isset($hypIdSet[$sentinelId])) {
                $fallback = $sentinelId.'.open_world';
                $sentinelId = $fallback;
                $suffix = 0;
                while (isset($hypIdSet[$sentinelId])) {
                    $sentinelId = $fallback.'.'.(++$suffix);
                }
            }

            $hypotheses[] = new DiagnosticHypothesis(
                id: $sentinelId,
                kind: HypothesisKind::OtherUnidentified,
                summary: 'Other unidentified open-world interpretation (auto-preserved open-world sentinel).',
                impliedDeficiencies: [],
            );
            $openWorldSentinelAutoAdded = true;
        }

        // Sort diagnostics deterministically (order-invariance).
        usort(
            $diagnostics,
            static fn (GraphDiagnostic $a, GraphDiagnostic $b): int => strcmp($a->code, $b->code)
                ?: strcmp($a->path, $b->path)
                ?: strcmp($a->message, $b->message),
        );

        $subjectValid = $diagnostics === [];
        $binding = DiagnosisSubjectBinding::create($input, $subjectValid);

        // Stage 1 failure early exit -> InvalidInput (never uses invalid data as positive basis).
        if ($diagnostics !== []) {
            $sourceSummary = self::summarizeSourceCoverage($input);
            $assurance = new DiagnosisAssurance(
                inputGraphIntegrityPassed: $inputGraphIntegrityPassed,
                sourceAnalysisVerdict: $sourceSummary['sourceVerdict'],
                sourceAnalysisCompleteForDeclaredScope: false,
                requiredRelationCoverageVerdict: $sourceSummary['sourceVerdict'],
                requiredRelationScopeCovered: false,
                explorationCompletedWithinDeclaredContract: false,
                directNodeRepresentationAvailable: false,
                guaranteesAndLimitations: self::buildAssuranceNotes(
                    target: $target,
                    status: DiagnosisStatus::InvalidInput,
                    sourceVerdict: $sourceSummary['sourceVerdict'],
                    sourceComplete: false,
                    explorationStatus: DiagnosisAssurance::EXPLORATION_NOT_REQUIRED,
                    directNodeAvailable: false,
                ),
                explorationStatus: DiagnosisAssurance::EXPLORATION_NOT_REQUIRED,
            );

            return self::finalizeAndAssert(
                target: $target,
                status: DiagnosisStatus::InvalidInput,
                binding: $binding,
                assurance: $assurance,
                lifecycle: $input->lifecycle,
                confirmedDeficiencies: [],
                suspectedDeficiencies: [],
                candidateDeficiencies: [],
                knownConditions: [],
                unsatisfiedConditions: [],
                undeterminedConditions: [],
                conflictedConditions: [],
                evaluatedConditions: [],
                evaluatedHypotheses: [],
                survivingHypothesisIds: [],
                survivingKnownHypothesisIds: [],
                discriminatingConditionIds: [],
                conflictResolutionConditionIds: [],
                nonDiscriminatingUndeterminedConditionIds: [],
                analysisCoverageGaps: $sourceSummary['coverageGaps'],
                explorationGaps: [],
                evidenceGaps: ['invalid_or_stale_diagnosis_input'],
                diagnostics: $diagnostics,
            );
        }

        // =====================================================================
        // STAGE 2: Evidence & Wayfarer Traversal Applicability Verification
        // =====================================================================
        $evApp = DiagnosisEvaluators::evaluateEvidenceApplicability($input, $evidenceById);
        $travApp = DiagnosisEvaluators::evaluateTraversalApplicability($input);

        $covInfo = self::summarizeCoverageAndExploration(
            input: $input,
            integrityPassed: true,
            applicableTraversals: $travApp['applicable'],
            unmetRequirementIds: $travApp['unmetRequirementIds'],
            inapplicableTraversalNotes: $travApp['inapplicableNotes'],
        );

        // Stage 1/2 target existence vs out-of-scope file check (CE-G3-R1-04d).
        /** @var array<string, true> $graphNodeIds */
        $graphNodeIds = [];
        foreach ($graph->nodes as $n) {
            $graphNodeIds[$n->reference->nodeId] = true;
        }
        $targetFileStatus = self::classifyTargetFileScope($input);
        $outOfScopeOrUnanalyzedFile = $target->targetGranularity === DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE
            || $targetFileStatus === 'excluded_or_unanalyzed';
        $nodeMissing = $target->structureRef !== null && ! isset($graphNodeIds[$target->structureRef->nodeId]);
        $directNodeAvailable = $target->structureRef !== null
            && $target->targetGranularity === DiagnosisTarget::GRANULARITY_EXACT_NODE
            && ! $nodeMissing
            && ! $outOfScopeOrUnanalyzedFile;

        if ($nodeMissing && ! $outOfScopeOrUnanalyzedFile) {
            $diag = [
                new GraphDiagnostic(
                    'missing_diagnosis_target_node',
                    'target.structureRef',
                    "Target StructureRef '{$target->structureRef->nodeId}' does not exist in GraphResult.",
                ),
            ];
            $assurance = new DiagnosisAssurance(
                inputGraphIntegrityPassed: true,
                sourceAnalysisVerdict: $covInfo['sourceVerdict'],
                sourceAnalysisCompleteForDeclaredScope: $covInfo['sourceComplete'],
                requiredRelationCoverageVerdict: $covInfo['relationVerdict'],
                requiredRelationScopeCovered: $covInfo['relationCovered'],
                explorationCompletedWithinDeclaredContract: $covInfo['explorationComplete'],
                directNodeRepresentationAvailable: false,
                guaranteesAndLimitations: self::buildAssuranceNotes($target, DiagnosisStatus::TargetNotFound, $covInfo['sourceVerdict'], $covInfo['sourceComplete'], $covInfo['explorationStatus'], false, $covInfo['resultsTruncated'], $covInfo['sourceAnalysisTruncated'], $covInfo['explorationRequirementsSatisfied']),
                explorationStatus: $covInfo['explorationStatus'],
                resultsTruncated: $covInfo['resultsTruncated'],
                sourceAnalysisTruncated: $covInfo['sourceAnalysisTruncated'],
                allReturnedResultsComplete: $covInfo['allReturnedResultsComplete'],
                explorationRequirementsSatisfied: $covInfo['explorationRequirementsSatisfied'],
            );

            return self::finalizeAndAssert(
                target: $target,
                status: DiagnosisStatus::TargetNotFound,
                binding: $binding,
                assurance: $assurance,
                lifecycle: $input->lifecycle,
                confirmedDeficiencies: [],
                suspectedDeficiencies: [],
                candidateDeficiencies: [],
                knownConditions: [],
                unsatisfiedConditions: [],
                undeterminedConditions: [],
                conflictedConditions: [],
                evaluatedConditions: [],
                evaluatedHypotheses: [],
                survivingHypothesisIds: [],
                survivingKnownHypothesisIds: [],
                discriminatingConditionIds: [],
                conflictResolutionConditionIds: [],
                nonDiscriminatingUndeterminedConditionIds: [],
                analysisCoverageGaps: $covInfo['coverageGaps'],
                explorationGaps: $covInfo['explorationGaps'],
                evidenceGaps: ['diagnosis_target_absent_from_graph'],
                diagnostics: $diag,
            );
        }

        if ($target->structureRef === null && ! $outOfScopeOrUnanalyzedFile && $targetFileStatus === 'not_found') {
            $diag = [
                new GraphDiagnostic(
                    'target_file_not_found_in_scope',
                    'target.focusLocation',
                    'Target file path is not present in GraphResult, CoverageReport, or AnalysisTargetManifest.',
                ),
            ];
            $assurance = new DiagnosisAssurance(
                inputGraphIntegrityPassed: true,
                sourceAnalysisVerdict: $covInfo['sourceVerdict'],
                sourceAnalysisCompleteForDeclaredScope: $covInfo['sourceComplete'],
                requiredRelationCoverageVerdict: $covInfo['relationVerdict'],
                requiredRelationScopeCovered: $covInfo['relationCovered'],
                explorationCompletedWithinDeclaredContract: $covInfo['explorationComplete'],
                directNodeRepresentationAvailable: false,
                guaranteesAndLimitations: self::buildAssuranceNotes($target, DiagnosisStatus::TargetNotFound, $covInfo['sourceVerdict'], $covInfo['sourceComplete'], $covInfo['explorationStatus'], false, $covInfo['resultsTruncated'], $covInfo['sourceAnalysisTruncated'], $covInfo['explorationRequirementsSatisfied']),
                explorationStatus: $covInfo['explorationStatus'],
                resultsTruncated: $covInfo['resultsTruncated'],
                sourceAnalysisTruncated: $covInfo['sourceAnalysisTruncated'],
                allReturnedResultsComplete: $covInfo['allReturnedResultsComplete'],
                explorationRequirementsSatisfied: $covInfo['explorationRequirementsSatisfied'],
            );

            return self::finalizeAndAssert(
                target: $target,
                status: DiagnosisStatus::TargetNotFound,
                binding: $binding,
                assurance: $assurance,
                lifecycle: $input->lifecycle,
                confirmedDeficiencies: [],
                suspectedDeficiencies: [],
                candidateDeficiencies: [],
                knownConditions: [],
                unsatisfiedConditions: [],
                undeterminedConditions: [],
                conflictedConditions: [],
                evaluatedConditions: [],
                evaluatedHypotheses: [],
                survivingHypothesisIds: [],
                survivingKnownHypothesisIds: [],
                discriminatingConditionIds: [],
                conflictResolutionConditionIds: [],
                nonDiscriminatingUndeterminedConditionIds: [],
                analysisCoverageGaps: $covInfo['coverageGaps'],
                explorationGaps: $covInfo['explorationGaps'],
                evidenceGaps: ['target_file_not_found'],
                diagnostics: $diag,
            );
        }

        // =====================================================================
        // STAGE 3: Four-Valued Condition Evaluation (SAT / UNSAT / UNKNOWN / CONFLICT)
        // =====================================================================
        $sortedConditions = array_values($conditionById);
        usort($sortedConditions, static fn (ConditionFact $a, ConditionFact $b): int => strcmp($a->id, $b->id));

        $condEval = DiagnosisEvaluators::evaluateConditions(
            $sortedConditions,
            $evApp['applicableById'],
            $evApp['effectiveConditionScopeById'],
            $evApp['positiveUseIneligibleIds'],
        );
        $evaluatedConditionsById = $condEval['evaluatedById'];
        $evaluatedConditions = array_values($evaluatedConditionsById);
        $knownConditions = $condEval['knownConditions'];
        $unsatisfiedConditions = $condEval['unsatisfiedConditions'];
        $undeterminedConditions = $condEval['undeterminedConditions'];
        $conflictedConditions = $condEval['conflictedConditions'];

        // =====================================================================
        // STAGE 4: Open-World Hypothesis Evaluation
        // =====================================================================
        $sortedHypotheses = $hypotheses;
        usort($sortedHypotheses, static fn (DiagnosticHypothesis $a, DiagnosticHypothesis $b): int => strcmp($a->id, $b->id));

        /** @var list<EvaluatedHypothesis> $evaluatedHypotheses */
        $evaluatedHypotheses = [];
        /** @var list<EvaluatedHypothesis> $survivingHypotheses */
        $survivingHypotheses = [];
        /** @var list<EvaluatedHypothesis> $survivingKnownHypotheses */
        $survivingKnownHypotheses = [];
        $hasConflictedHypothesis = false;
        $hasSupportedDeficiencyHypothesis = false;

        foreach ($sortedHypotheses as $hyp) {
            $eval = DiagnosisEvaluators::evaluateHypothesis($hyp, $evaluatedConditionsById);
            $evaluatedHypotheses[] = $eval;
            if ($eval->status === HypothesisEvaluationStatus::Conflicted) {
                $hasConflictedHypothesis = true;
            } elseif ($eval->status === HypothesisEvaluationStatus::Supported || $eval->status === HypothesisEvaluationStatus::Undetermined) {
                $survivingHypotheses[] = $eval;
                if ($hyp->kind !== HypothesisKind::OtherUnidentified) {
                    $survivingKnownHypotheses[] = $eval;
                }
                if ($eval->status === HypothesisEvaluationStatus::Supported && $hyp->impliedDeficiencies !== []) {
                    $hasSupportedDeficiencyHypothesis = true;
                }
            }
        }

        $survivingIds = array_map(static fn (EvaluatedHypothesis $e): string => $e->hypothesis->id, $survivingHypotheses);
        $survivingKnownIds = array_map(static fn (EvaluatedHypothesis $e): string => $e->hypothesis->id, $survivingKnownHypotheses);

        // =====================================================================
        // STAGE 5: Deficiency Categorization, Resolution Gate, & Priority Status
        // =====================================================================
        // 5A. Separate confirmed (evidence-backed UNSAT), candidate (asserted/implied), and suspected deficiencies.
        /** @var array<string, DeficiencyCategory> $confirmedDefMap */
        $confirmedDefMap = [];
        foreach ($unsatisfiedConditions as $uCond) {
            $confirmedDefMap[$uCond->category->value] = $uCond->category;
        }
        ksort($confirmedDefMap, SORT_STRING);
        $confirmedDeficiencies = array_values($confirmedDefMap);

        /** @var array<string, DeficiencyCategory> $candidateDefMap */
        $candidateDefMap = [];
        foreach ($sortedConditions as $cond) {
            if ($cond->status === ConditionFact::STATUS_KNOWN_UNSATISFIED || $cond->status === ConditionFact::STATUS_UNDETERMINED) {
                $candidateDefMap[$cond->category->value] = $cond->category;
            }
        }
        foreach ($survivingHypotheses as $sh) {
            foreach ($sh->hypothesis->impliedDeficiencies as $cat) {
                $candidateDefMap[$cat->value] = $cat;
            }
        }
        ksort($candidateDefMap, SORT_STRING);
        $candidateDeficiencies = array_values($candidateDefMap);

        /** @var array<string, DeficiencyCategory> $suspectedDefMap */
        $suspectedDefMap = [];
        foreach ($undeterminedConditions as $undCond) {
            if (! isset($confirmedDefMap[$undCond->category->value])) {
                $suspectedDefMap[$undCond->category->value] = $undCond->category;
            }
        }
        foreach ($survivingHypotheses as $sh) {
            foreach ($sh->hypothesis->impliedDeficiencies as $cat) {
                if (! isset($confirmedDefMap[$cat->value])) {
                    $suspectedDefMap[$cat->value] = $cat;
                }
            }
        }
        ksort($suspectedDefMap, SORT_STRING);
        $suspectedDeficiencies = array_values($suspectedDefMap);

        // 5B. Gaps aggregation.
        $coverageGaps = $covInfo['coverageGaps'];
        if ($outOfScopeOrUnanalyzedFile) {
            $coverageGaps[] = 'target_file_excluded_or_unanalyzed_in_php_scope';
            $coverageGaps = array_values(array_unique($coverageGaps));
            sort($coverageGaps, SORT_STRING);
        }

        $evidenceGaps = self::collectEvidenceGaps(
            input: $input,
            evaluatedConditionsById: $evaluatedConditionsById,
            extraGaps: [...$evApp['gaps'], ...$condEval['gaps'], ...$travApp['inapplicableNotes']],
            targetLocationHashUnverified: $targetLocationHashUnverified,
            allKnownHypothesesRefuted: $survivingKnownHypotheses === [] && ! $hasConflictedHypothesis && $conflictedConditions === [],
            openWorldSentinelAutoAdded: $openWorldSentinelAutoAdded,
        );

        // 5C. Strict epistemic priority order (Section 10):
        // InvalidInput > TargetNotFound > Conflict > HoldExplorationLimits > HoldCoverage
        // > Resolved > DeficiencyConfirmed > SingleCandidateOpenWorld > DeficiencySuspectedUnconfirmed > MultipleHypothesesOpen
        $explorationHold = $covInfo['hasExplorationHold'];
        $coverageHold = $outOfScopeOrUnanalyzedFile || $covInfo['hasCoverageHold'];

        $resolutionCheck = self::evaluateExplicitResolutionGate(
            input: $input,
            evaluatedConditionsById: $evaluatedConditionsById,
            applicableEvidenceById: $evApp['applicableById'],
            allEvidenceById: $evidenceById,
            unsatisfiedConditions: $unsatisfiedConditions,
            undeterminedConditions: $undeterminedConditions,
            conflictedConditions: $conflictedConditions,
            hasSupportedDeficiencyHypothesis: $hasSupportedDeficiencyHypothesis,
            outOfScopeOrUnanalyzedFile: $outOfScopeOrUnanalyzedFile,
            targetFileStatus: $targetFileStatus,
            sourceVerdict: $covInfo['sourceVerdict'],
            sourceComplete: $covInfo['sourceComplete'],
            relationCovered: $covInfo['relationCovered'],
            applicableTraversals: $travApp['applicable'],
            unmetRequirementIds: $travApp['unmetRequirementIds'],
            targetLocationHashUnverified: $targetLocationHashUnverified,
            sourceAnalysisTruncated: $covInfo['sourceAnalysisTruncated'],
        );
        if ($resolutionCheck['notes'] !== []) {
            $evidenceGaps = array_values(array_unique([...$evidenceGaps, ...$resolutionCheck['notes']]));
            sort($evidenceGaps, SORT_STRING);
        }

        if ($conflictedConditions !== [] || $hasConflictedHypothesis) {
            $status = DiagnosisStatus::Conflict;
        } elseif ($explorationHold) {
            $status = DiagnosisStatus::HoldExplorationLimits;
        } elseif ($coverageHold) {
            $status = DiagnosisStatus::HoldCoverage;
        } elseif ($resolutionCheck['satisfied']) {
            $status = DiagnosisStatus::Resolved;
            $suspectedDeficiencies = [];
        } elseif ($confirmedDeficiencies !== []) {
            $status = DiagnosisStatus::DeficiencyConfirmed;
        } elseif (count($survivingKnownHypotheses) === 1) {
            $status = DiagnosisStatus::SingleCandidateOpenWorld;
        } elseif (
            ($input->lifecycle->markerPresent || $input->lifecycle->placeholderCandidatePresent || $input->lifecycle->markerRemovedSincePriorSnapshot)
            && $suspectedDeficiencies !== []
        ) {
            $status = DiagnosisStatus::DeficiencySuspectedUnconfirmed;
        } else {
            $status = DiagnosisStatus::MultipleHypothesesOpen;
        }

        // =====================================================================
        // STAGE 6: Counterfactual Discriminator Classification & Result Sealing
        // =====================================================================
        $perturbRoles = DiagnosisEvaluators::classifyConditionsForPerturb($survivingHypotheses, $evaluatedConditionsById);

        $assurance = new DiagnosisAssurance(
            inputGraphIntegrityPassed: true,
            sourceAnalysisVerdict: $covInfo['sourceVerdict'],
            sourceAnalysisCompleteForDeclaredScope: $covInfo['sourceComplete'],
            requiredRelationCoverageVerdict: $covInfo['relationVerdict'],
            requiredRelationScopeCovered: $covInfo['relationCovered'],
            explorationCompletedWithinDeclaredContract: $covInfo['explorationComplete'],
            directNodeRepresentationAvailable: $directNodeAvailable,
            guaranteesAndLimitations: self::buildAssuranceNotes($target, $status, $covInfo['sourceVerdict'], $covInfo['sourceComplete'], $covInfo['explorationStatus'], $directNodeAvailable, $covInfo['resultsTruncated'], $covInfo['sourceAnalysisTruncated'], $covInfo['explorationRequirementsSatisfied']),
            explorationStatus: $covInfo['explorationStatus'],
            resultsTruncated: $covInfo['resultsTruncated'],
            sourceAnalysisTruncated: $covInfo['sourceAnalysisTruncated'],
            allReturnedResultsComplete: $covInfo['allReturnedResultsComplete'],
            explorationRequirementsSatisfied: $covInfo['explorationRequirementsSatisfied'],
        );

        // Emit informational diagnostics for inapplicable traversals so callers never lose visibility (Section 4).
        $nonFatalDiagnostics = [];
        foreach ($travApp['inapplicableNotes'] as $note) {
            $nonFatalDiagnostics[] = new GraphDiagnostic(
                'inapplicable_traversal_ignored',
                'input.traversalResults',
                "Ignored inapplicable traversal: {$note}.",
            );
        }

        return self::finalizeAndAssert(
            target: $target,
            status: $status,
            binding: $binding,
            assurance: $assurance,
            lifecycle: $input->lifecycle,
            confirmedDeficiencies: $confirmedDeficiencies,
            suspectedDeficiencies: $suspectedDeficiencies,
            candidateDeficiencies: $candidateDeficiencies,
            knownConditions: $knownConditions,
            unsatisfiedConditions: $unsatisfiedConditions,
            undeterminedConditions: $undeterminedConditions,
            conflictedConditions: $conflictedConditions,
            evaluatedConditions: $evaluatedConditions,
            evaluatedHypotheses: $evaluatedHypotheses,
            survivingHypothesisIds: $survivingIds,
            survivingKnownHypothesisIds: $survivingKnownIds,
            discriminatingConditionIds: $perturbRoles['discriminatingConditionIds'],
            conflictResolutionConditionIds: $perturbRoles['conflictResolutionConditionIds'],
            nonDiscriminatingUndeterminedConditionIds: $perturbRoles['nonDiscriminatingUndeterminedConditionIds'],
            analysisCoverageGaps: $coverageGaps,
            explorationGaps: $covInfo['explorationGaps'],
            evidenceGaps: $evidenceGaps,
            diagnostics: $nonFatalDiagnostics,
        );
    }

    /**
     * Structured Stage 6 projection tailored for downstream Structure Atlas / Perturb consumers
     * (CE-G3-R1-05a, CE-G3-R1-05b / Section 8).
     *
     * Retains complete subject binding, assurance/open-world limits, per-condition evaluated states
     * with applicable evidence IDs and polarity, per-hypothesis evaluation statuses and condition maps,
     * unresolved conflicts, gaps, and counterfactual discriminating conditions.
     *
     * @return array<string, mixed>
     */
    public function toAtlasPerturbSummary(): array
    {
        return [
            'target' => $this->target->toArray(),
            'applicable_scope' => $this->target->scopeDescription,
            'binding' => $this->binding->toArray(),
            'assurance' => $this->assurance->toArray(),
            'status' => $this->status->value,
            'confirmed_deficiencies' => array_map(static fn (DeficiencyCategory $c): string => $c->value, $this->confirmedDeficiencies),
            'suspected_deficiencies' => array_map(static fn (DeficiencyCategory $c): string => $c->value, $this->suspectedDeficiencies),
            'candidate_deficiencies' => array_map(static fn (DeficiencyCategory $c): string => $c->value, $this->candidateDeficiencies),
            'known_condition_ids' => array_map(static fn (ConditionFact $c): string => $c->id, $this->knownConditions),
            'unsatisfied_condition_ids' => array_map(static fn (ConditionFact $c): string => $c->id, $this->unsatisfiedConditions),
            'undetermined_condition_ids' => array_map(static fn (ConditionFact $c): string => $c->id, $this->undeterminedConditions),
            'conflicted_condition_ids' => array_map(static fn (ConditionFact $c): string => $c->id, $this->conflictedConditions),
            'conditions' => array_map(static fn (EvaluatedCondition $ec): array => $ec->toArray(), $this->evaluatedConditions),
            'evaluated_hypotheses' => array_map(static fn (EvaluatedHypothesis $eh): array => $eh->toArray(), $this->evaluatedHypotheses),
            'surviving_hypothesis_ids' => $this->survivingHypothesisIds,
            'surviving_known_hypothesis_ids' => $this->survivingKnownHypothesisIds,
            'discriminating_condition_ids' => $this->discriminatingConditionIds,
            'conflict_resolution_condition_ids' => $this->conflictResolutionConditionIds,
            'non_discriminating_undetermined_condition_ids' => $this->nonDiscriminatingUndeterminedConditionIds,
            'discriminating_analysis_scope' => 'single_condition_counterfactual_only_does_not_preclude_multi_condition_joint_discrimination',
            'open_world_sentinel_protected' => true,
            'gaps' => [
                'analysis_coverage_gaps' => $this->analysisCoverageGaps,
                'exploration_gaps' => $this->explorationGaps,
                'evidence_gaps' => $this->evidenceGaps,
            ],
            'diagnostics' => array_map(static fn (GraphDiagnostic $d): array => $d->toArray(), $this->diagnostics),
            'projection_disclaimer' => 'Downstream summary projection bound to DiagnosisResult; must not be treated as standalone verified evidence detached from the original DiagnosisResult and DiagnosisSubjectBinding.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'target' => $this->target->toArray(),
            'status' => $this->status->value,
            'binding' => $this->binding->toArray(),
            'assurance' => $this->assurance->toArray(),
            'lifecycle' => $this->lifecycle->toArray(),
            'deficiencies' => [
                'confirmed' => array_map(static fn (DeficiencyCategory $c): string => $c->value, $this->confirmedDeficiencies),
                'suspected' => array_map(static fn (DeficiencyCategory $c): string => $c->value, $this->suspectedDeficiencies),
                'candidate' => array_map(static fn (DeficiencyCategory $c): string => $c->value, $this->candidateDeficiencies),
            ],
            'conditions' => [
                'evaluated' => array_map(static fn (EvaluatedCondition $ec): array => $ec->toArray(), $this->evaluatedConditions),
                'known_satisfied' => array_map(static fn (ConditionFact $c): array => $c->toArray(), $this->knownConditions),
                'known_unsatisfied' => array_map(static fn (ConditionFact $c): array => $c->toArray(), $this->unsatisfiedConditions),
                'undetermined' => array_map(static fn (ConditionFact $c): array => $c->toArray(), $this->undeterminedConditions),
                'conflicted' => array_map(static fn (ConditionFact $c): array => $c->toArray(), $this->conflictedConditions),
            ],
            'hypotheses' => [
                'evaluated' => array_map(static fn (EvaluatedHypothesis $e): array => $e->toArray(), $this->evaluatedHypotheses),
                'surviving_ids' => $this->survivingHypothesisIds,
                'surviving_known_ids' => $this->survivingKnownHypothesisIds,
                'discriminating_condition_ids' => $this->discriminatingConditionIds,
                'conflict_resolution_condition_ids' => $this->conflictResolutionConditionIds,
                'non_discriminating_undetermined_condition_ids' => $this->nonDiscriminatingUndeterminedConditionIds,
            ],
            'gaps' => [
                'analysis_coverage_gaps' => $this->analysisCoverageGaps,
                'exploration_gaps' => $this->explorationGaps,
                'evidence_gaps' => $this->evidenceGaps,
            ],
            'diagnostics' => array_map(static fn (GraphDiagnostic $d): array => $d->toArray(), $this->diagnostics),
        ];
    }

    /**
     * @return array{sourceVerdict: CoverageVerdict, sourceComplete: bool, coverageGaps: list<string>}
     */
    private static function summarizeSourceCoverage(DiagnosisInput $input): array
    {
        if ($input->verificationReport !== null) {
            $sourceVerdict = $input->verificationReport->coverageVerdict;
            $sourceComplete = $input->verificationReport->declaredScopeCoveragePassed
                && $sourceVerdict === CoverageVerdict::DeclaredScopeCovered;
        } elseif ($input->coverageReport !== null) {
            $cov = $input->coverageReport;
            if ($cov->claimedStatus === CoverageClaim::Failed) {
                $sourceVerdict = CoverageVerdict::Failed;
            } elseif ($cov->claimedStatus === CoverageClaim::Partial || $cov->unresolvedReferenceCount > 0 || $cov->truncated) {
                $sourceVerdict = CoverageVerdict::Partial;
            } else {
                $sourceVerdict = CoverageVerdict::Unestablished;
            }
            $sourceComplete = false;
        } else {
            $sourceVerdict = CoverageVerdict::Unestablished;
            $sourceComplete = false;
        }

        $coverageGaps = $sourceComplete ? [] : ["source_analysis_verdict:{$sourceVerdict->value}"];

        return [
            'sourceVerdict' => $sourceVerdict,
            'sourceComplete' => $sourceComplete,
            'coverageGaps' => $coverageGaps,
        ];
    }

    /**
     * @param  list<array{stableId: string, result: TraversalResult, requireCompleteResultSet: bool}>  $applicableTraversals
     * @param  list<string>  $unmetRequirementIds
     * @param  list<string>  $inapplicableTraversalNotes
     * @return array{
     *     sourceVerdict: CoverageVerdict,
     *     sourceComplete: bool,
     *     relationVerdict: CoverageVerdict,
     *     relationCovered: bool,
     *     explorationStatus: string,
     *     explorationComplete: bool,
     *     allReturnedResultsComplete: bool,
     *     explorationRequirementsSatisfied: bool,
     *     resultsTruncated: bool,
     *     sourceAnalysisTruncated: bool,
     *     hasExplorationHold: bool,
     *     hasCoverageHold: bool,
     *     coverageGaps: list<string>,
     *     explorationGaps: list<string>,
     * }
     */
    private static function summarizeCoverageAndExploration(
        DiagnosisInput $input,
        bool $integrityPassed,
        array $applicableTraversals,
        array $unmetRequirementIds,
        array $inapplicableTraversalNotes,
    ): array {
        $src = self::summarizeSourceCoverage($input);
        $sourceVerdict = $src['sourceVerdict'];
        $sourceComplete = $src['sourceComplete'];
        $coverageGaps = $src['coverageGaps'];
        $explorationGaps = [];

        $hasExplorationTruncation = false;
        $hasResultsTruncation = false;
        $hasRequiredCompleteResultsViolation = false;
        $hasUnestablishedExistenceEvidence = false;
        $sourceAnalysisTruncated = $input->sourceAnalysisTruncated || ($input->coverageReport !== null && $input->coverageReport->truncated);
        $hasCoverageHold = false;
        $hasApplicableTraversals = $applicableTraversals !== [];

        $relationCovered = $sourceComplete && $integrityPassed && $hasApplicableTraversals && $unmetRequirementIds === [];
        $relationVerdict = $hasApplicableTraversals ? CoverageVerdict::DeclaredScopeCovered : $sourceVerdict;

        foreach ($applicableTraversals as $entry) {
            $stableId = $entry['stableId'];
            $tr = $entry['result'];

            if ($tr->limitsReport->sourceAnalysisTruncated) {
                $sourceAnalysisTruncated = true;
            }

            if ($tr->outcome === TraversalOutcome::TruncatedByLimits || $tr->limitsReport->explorationTruncated || ! $tr->subgraph->inducedEdgeSetComplete) {
                $hasExplorationTruncation = true;
                $explorationGaps[] = "{$stableId}:truncated_or_incomplete_induced_edges";
            }

            // CE-G3-R2-01b & CE-G3-R3-03 / INV-F3-05: Separate Wayfarer execution completion (A),
            // full result retrieval (B), and SDA exploration requirement satisfaction (C).
            if ($tr->limitsReport->resultsTruncated) {
                $hasResultsTruncation = true;
                $explorationGaps[] = "{$stableId}:results_truncated_returned_subset_only";
                if ($tr->limitsReport->returnedResultCount === 0) {
                    $explorationGaps[] = "{$stableId}:results_truncated_zero_items_returned";
                }
                if ($entry['requireCompleteResultSet']) {
                    $hasRequiredCompleteResultsViolation = true;
                    $explorationGaps[] = "{$stableId}:results_truncated_violates_complete_result_set_requirement";
                } else {
                    // For existence-only queries (including maxResults=0), verify Wayfarer's confirmed
                    // outcome / shortest distance / lower-bound contract rather than judging solely by returned count.
                    $existenceConfirmed = ($tr->outcome === TraversalOutcome::Found && ($tr->limitsReport->matchedResultCountLowerBound > 0 || $tr->observedShortestDistance !== null))
                        || $tr->outcome === TraversalOutcome::NotFoundInObservedGraph;
                    if (! $existenceConfirmed) {
                        $hasUnestablishedExistenceEvidence = true;
                        $explorationGaps[] = "{$stableId}:results_truncated_without_confirmed_existence_evidence";
                    }
                }
            }

            if ($tr->outcome === TraversalOutcome::UndeterminedDueToPartialSource) {
                $hasCoverageHold = true;
                $coverageGaps[] = "{$stableId}:undetermined_due_to_partial_source";
            }

            foreach ($tr->assurance->queryRelationCoverage as $relName => $relStatus) {
                if (
                    $relStatus === RelationScopeCoverageStatus::OutOfDeclaredScope
                    || $relStatus === RelationScopeCoverageStatus::Unanalyzed
                ) {
                    $hasCoverageHold = true;
                    $coverageGaps[] = "{$stableId}:{$relName}={$relStatus->value}";
                } elseif ($relStatus !== RelationScopeCoverageStatus::CoveredForDeclaredScope) {
                    $coverageGaps[] = "{$stableId}:{$relName}={$relStatus->value}";
                    if ($input->requireCompleteExploration) {
                        $hasCoverageHold = true;
                    }
                }
            }

            if (! $tr->assurance->queryRelationScopeCovered) {
                $relationCovered = false;
                $qVerdict = $tr->assurance->queryScopeCoverageVerdict;
                if ($qVerdict === CoverageVerdict::Failed) {
                    $relationVerdict = CoverageVerdict::Failed;
                } elseif ($qVerdict === CoverageVerdict::Partial && $relationVerdict !== CoverageVerdict::Failed) {
                    $relationVerdict = CoverageVerdict::Partial;
                } elseif ($relationVerdict === CoverageVerdict::DeclaredScopeCovered) {
                    $relationVerdict = $qVerdict;
                }
            }
        }

        if ($sourceAnalysisTruncated) {
            $coverageGaps[] = 'source_analysis_truncated';
        }

        foreach ($unmetRequirementIds as $reqId) {
            $explorationGaps[] = "unmet_traversal_requirement:{$reqId}";
        }

        // CE-G3-R1-04e, CE-G3-R2-01b & CE-G3-R3-03 / INV-F3-05:
        // (A) $explorationStatus reflects Wayfarer execution status (not_required/not_executed/completed/truncated).
        // (B) $allReturnedResultsComplete reflects full result projection retrieval without maxResults truncation.
        // (C) $explorationRequirementsSatisfied (= $explorationComplete) is strictly FALSE whenever any
        //     HoldExplorationLimits condition holds (including requireCompleteResultSet=true violation!).
        if ($hasExplorationTruncation) {
            $explorationStatus = DiagnosisAssurance::EXPLORATION_TRUNCATED;
            $allReturnedResultsComplete = false;
            $explorationRequirementsSatisfied = false;
            $hasExplorationHold = true;
        } elseif ($unmetRequirementIds !== [] || ($input->requireCompleteExploration && ! $hasApplicableTraversals)) {
            $explorationStatus = DiagnosisAssurance::EXPLORATION_NOT_EXECUTED;
            $allReturnedResultsComplete = false;
            $explorationRequirementsSatisfied = false;
            $hasExplorationHold = true;
        } elseif ($hasApplicableTraversals && $integrityPassed) {
            $explorationStatus = DiagnosisAssurance::EXPLORATION_COMPLETED;
            $allReturnedResultsComplete = ! $hasResultsTruncation;
            $hasExplorationHold = $hasRequiredCompleteResultsViolation || $hasUnestablishedExistenceEvidence;
            $explorationRequirementsSatisfied = ! $hasExplorationHold;
        } else {
            $explorationStatus = DiagnosisAssurance::EXPLORATION_NOT_REQUIRED;
            $allReturnedResultsComplete = false;
            $explorationRequirementsSatisfied = false;
            $hasExplorationHold = false;
        }

        if ($inapplicableTraversalNotes !== [] && ! $hasApplicableTraversals) {
            $relationCovered = false;
        }

        $coverageGaps = array_values(array_unique($coverageGaps));
        sort($coverageGaps, SORT_STRING);
        $explorationGaps = array_values(array_unique($explorationGaps));
        sort($explorationGaps, SORT_STRING);

        return [
            'sourceVerdict' => $sourceVerdict,
            'sourceComplete' => $sourceComplete,
            'relationVerdict' => $relationVerdict,
            'relationCovered' => $relationCovered,
            'explorationStatus' => $explorationStatus,
            'explorationComplete' => $explorationRequirementsSatisfied,
            'allReturnedResultsComplete' => $allReturnedResultsComplete,
            'explorationRequirementsSatisfied' => $explorationRequirementsSatisfied,
            'resultsTruncated' => $hasResultsTruncation,
            'sourceAnalysisTruncated' => $sourceAnalysisTruncated,
            'hasExplorationHold' => $hasExplorationHold,
            'hasCoverageHold' => $hasCoverageHold,
            'coverageGaps' => $coverageGaps,
            'explorationGaps' => $explorationGaps,
        ];
    }

    /**
     * @return 'parsed'|'excluded_or_unanalyzed'|'not_found'|'unknown'
     */
    private static function classifyTargetFileScope(DiagnosisInput $input): string
    {
        $path = $input->target->focusLocation?->path;
        if ($path === null) {
            return 'unknown';
        }

        if ($input->coverageReport !== null) {
            foreach ($input->coverageReport->fileRecords as $rec) {
                if ($rec->logicalPath === $path) {
                    return $rec->status === FileAnalysisStatus::Parsed ? 'parsed' : 'excluded_or_unanalyzed';
                }
            }
        }

        if ($input->manifest !== null) {
            foreach ($input->manifest->files as $mf) {
                if ($mf->logicalPath === $path) {
                    return $mf->scopeStatus === TargetScopeStatus::InScope ? 'parsed' : 'excluded_or_unanalyzed';
                }
            }
        }

        foreach ($input->graph->nodes as $n) {
            if ($n->source !== null && $n->source->path === $path) {
                return 'parsed';
            }
        }

        return 'not_found';
    }

    /**
     * Stage 5 non-circular explicit resolution gate (CE-G3-R1-02a, 02b, 04c / CE-G3-R2-02a, 04a / CE-G3-R3-02, 04 / INV-F3-03, 04).
     *
     * @param  array<string, EvaluatedCondition>  $evaluatedConditionsById
     * @param  array<string, DiagnosisEvidence>  $applicableEvidenceById
     * @param  array<string, DiagnosisEvidence>  $allEvidenceById
     * @param  list<ConditionFact>  $unsatisfiedConditions
     * @param  list<ConditionFact>  $undeterminedConditions
     * @param  list<ConditionFact>  $conflictedConditions
     * @param  list<array{stableId: string, result: TraversalResult, requireCompleteResultSet: bool}>  $applicableTraversals
     * @param  list<string>  $unmetRequirementIds
     * @return array{satisfied: bool, notes: list<string>}
     */
    private static function evaluateExplicitResolutionGate(
        DiagnosisInput $input,
        array $evaluatedConditionsById,
        array $applicableEvidenceById,
        array $allEvidenceById,
        array $unsatisfiedConditions,
        array $undeterminedConditions,
        array $conflictedConditions,
        bool $hasSupportedDeficiencyHypothesis,
        bool $outOfScopeOrUnanalyzedFile,
        string $targetFileStatus,
        CoverageVerdict $sourceVerdict,
        bool $sourceComplete,
        bool $relationCovered,
        array $applicableTraversals,
        array $unmetRequirementIds,
        bool $targetLocationHashUnverified,
        bool $sourceAnalysisTruncated,
    ): array {
        $notes = [];
        $claimAttempted = $input->lifecycle->explicitResolutionCriteriaMet;

        if (! $claimAttempted || ! $input->lifecycle->fixVerified) {
            return ['satisfied' => false, 'notes' => $notes];
        }

        if ($input->requiredResolutionConditionIds === []) {
            $notes[] = 'resolution_blocked_no_required_resolution_conditions_declared';

            return ['satisfied' => false, 'notes' => $notes];
        }

        // Surface any non-passing verification record cited on a required resolution condition BEFORE
        // short-circuiting on Stage-3 Conflict/Unknown so diagnostics remain transparent (INV-F3-03 / CE-G3-R3-04).
        $hasNonPassingVerificationOnResolutionCondition = false;
        foreach ($input->requiredResolutionConditionIds as $cid) {
            $ec = $evaluatedConditionsById[$cid] ?? null;
            if ($ec === null) {
                continue;
            }
            foreach ($ec->condition->supportingEvidenceIds as $eid) {
                $ev = $allEvidenceById[$eid] ?? null;
                if ($ev !== null && $ev->kind === DiagnosisEvidence::KIND_VERIFICATION_RECORD && ! $ev->isPassingVerificationRecord()) {
                    $notes[] = "resolution_blocked_non_passing_verification_record:{$eid}";
                    $hasNonPassingVerificationOnResolutionCondition = true;
                }
            }
        }
        if ($hasNonPassingVerificationOnResolutionCondition) {
            return ['satisfied' => false, 'notes' => $notes];
        }

        if ($unsatisfiedConditions !== [] || $undeterminedConditions !== [] || $conflictedConditions !== []) {
            $notes[] = 'resolution_blocked_by_active_unsatisfied_undetermined_or_conflicted_conditions';

            return ['satisfied' => false, 'notes' => $notes];
        }

        // CE-G3-R1-02a: Never silently wipe out a Supported deficiency-implying hypothesis!
        if ($hasSupportedDeficiencyHypothesis) {
            $notes[] = 'resolution_blocked_by_supported_deficiency_hypothesis';

            return ['satisfied' => false, 'notes' => $notes];
        }

        // Marker removal gate when explicitly required by diagnosis contract (Section 5.5).
        if ($input->lifecycle->markerPresent) {
            if ($input->requireMarkerRemovalForResolution) {
                $notes[] = 'resolution_blocked_marker_still_present';

                return ['satisfied' => false, 'notes' => $notes];
            }
            $notes[] = 'marker_still_present_at_resolution';
        }

        // CE-G3-R1-04c, CE-G3-R2-04a & CE-G3-R3-02 / INV-F3-04:
        // Under requireCoverageForResolution=true, conservatively require verified DeclaredScopeCovered
        // (never treating Partial with Unanalyzed/Partial relations as sufficient), non-truncated extraction,
        // Parsed target file with verified content hash, AND verified coverage of every required relation type
        // (blocking OutOfDeclaredScope / Unanalyzed / Partial / unmet requirements even under DeclaredScopeCovered).
        if ($input->requireCoverageForResolution) {
            if ($outOfScopeOrUnanalyzedFile || $input->coverageReport === null || $sourceVerdict === CoverageVerdict::Unestablished || $sourceVerdict === CoverageVerdict::Failed) {
                $notes[] = 'resolution_blocked_required_coverage_unestablished_or_failed';

                return ['satisfied' => false, 'notes' => $notes];
            }
            if ($input->verificationReport === null) {
                $notes[] = 'resolution_blocked_required_coverage_unverified';

                return ['satisfied' => false, 'notes' => $notes];
            }
            if ($sourceAnalysisTruncated || $input->coverageReport->truncated) {
                $notes[] = 'resolution_blocked_source_extraction_truncated';

                return ['satisfied' => false, 'notes' => $notes];
            }
            if ($input->target->focusLocation !== null && $targetFileStatus !== 'parsed') {
                $notes[] = 'resolution_blocked_target_file_not_parsed_in_coverage';

                return ['satisfied' => false, 'notes' => $notes];
            }
            if ($targetLocationHashUnverified) {
                $notes[] = 'resolution_blocked_target_location_hash_unverified';

                return ['satisfied' => false, 'notes' => $notes];
            }
            if ($unmetRequirementIds !== []) {
                $notes[] = 'resolution_blocked_unmet_traversal_requirement';

                return ['satisfied' => false, 'notes' => $notes];
            }
            if ($sourceVerdict !== CoverageVerdict::DeclaredScopeCovered || ! $sourceComplete) {
                $notes[] = 'resolution_blocked_required_coverage_partial_or_incomplete';
                foreach ($input->coverageReport->relationRecords as $relRec) {
                    if ($relRec->status !== RelationCoverageStatus::CoveredForDeclaredScope) {
                        $notes[] = "resolution_blocked_relation_coverage_incomplete:{$relRec->relationType->name}={$relRec->status->value}";
                    }
                }

                return ['satisfied' => false, 'notes' => $notes];
            }
            if ($applicableTraversals !== [] && ! $relationCovered) {
                $notes[] = 'resolution_blocked_required_relation_scope_not_covered';

                return ['satisfied' => false, 'notes' => $notes];
            }
            if ($input->traversalRequirements !== []) {
                $declaredRels = [];
                if ($input->manifest !== null) {
                    foreach ($input->manifest->declaredRelationTypes as $rt) {
                        $declaredRels[$rt->name] = true;
                    }
                }
                $relStatusByName = [];
                foreach ($input->coverageReport->relationRecords as $relRec) {
                    $relStatusByName[$relRec->relationType->name] = $relRec->status;
                }
                foreach ($input->traversalRequirements as $req) {
                    foreach ($req->requiredRelationTypes as $rt) {
                        if ($input->manifest !== null && ! isset($declaredRels[$rt->name])) {
                            $notes[] = "resolution_blocked_required_relation_out_of_declared_scope:{$rt->name}";

                            return ['satisfied' => false, 'notes' => $notes];
                        }
                        if (($relStatusByName[$rt->name] ?? null) !== RelationCoverageStatus::CoveredForDeclaredScope) {
                            $notes[] = "resolution_blocked_required_relation_not_covered:{$rt->name}";

                            return ['satisfied' => false, 'notes' => $notes];
                        }
                    }
                }
            }
        }

        // CE-G3-R2-02a & CE-G3-R3-04: ONLY evidence directly cited by requiredResolutionConditionIds (already verified
        // for target/condition/snapshot/effective-scope/outcome applicability in Stages 2 & 3) may satisfy resolution!
        $hasCurrentSnapshotVerificationRecord = false;
        foreach ($input->requiredResolutionConditionIds as $cid) {
            $ec = $evaluatedConditionsById[$cid] ?? null;
            if ($ec === null || $ec->evaluatedState !== ConditionEvaluationState::Satisfied || $ec->applicableSupportingEvidenceIds === []) {
                $notes[] = "resolution_blocked_condition_not_evidenced_sat:{$cid}";

                return ['satisfied' => false, 'notes' => $notes];
            }

            $hasSubstantive = false;
            foreach ($ec->applicableSupportingEvidenceIds as $eid) {
                $ev = $applicableEvidenceById[$eid] ?? null;
                if ($ev === null) {
                    continue;
                }
                if ($ev->kind === DiagnosisEvidence::KIND_VERIFICATION_RECORD) {
                    if ($ev->isPassingVerificationRecord()) {
                        if (! self::isVerificationLocationEligibleForPositiveUse($ev, $input)) {
                            $notes[] = "resolution_blocked_ineligible_verification_record_location:{$eid}";

                            continue;
                        }
                        $hasSubstantive = true;
                        if ($ev->boundSnapshot !== null && $ev->boundSnapshot->equals($input->graph->snapshot)) {
                            $hasCurrentSnapshotVerificationRecord = true;
                        }
                    } else {
                        $notes[] = "resolution_blocked_non_passing_verification_record:{$eid}";

                        return ['satisfied' => false, 'notes' => $notes];
                    }
                } elseif (isset(self::SUBSTANTIVE_RESOLUTION_EVIDENCE_KINDS[$ev->kind])) {
                    $hasSubstantive = true;
                }
            }
            if (! $hasSubstantive) {
                $notes[] = "resolution_blocked_lacks_substantive_evidence:{$cid}";

                return ['satisfied' => false, 'notes' => $notes];
            }
        }

        if ($input->requireCodeFixVerificationForResolution && ! $hasCurrentSnapshotVerificationRecord) {
            $notes[] = 'resolution_blocked_missing_current_snapshot_verification_record_on_resolution_condition';

            return ['satisfied' => false, 'notes' => $notes];
        }

        return ['satisfied' => true, 'notes' => $notes];
    }

    /**
     * HX01-B: Defense-in-depth check ensuring a passing verification_record with a physical
     * location satisfies applicable manifest range and known-hash constraints before positive resolution.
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

    /**
     * @param  array<string, EvaluatedCondition>  $evaluatedConditionsById
     * @param  list<string>  $extraGaps
     * @return list<string>
     */
    private static function collectEvidenceGaps(
        DiagnosisInput $input,
        array $evaluatedConditionsById,
        array $extraGaps,
        bool $targetLocationHashUnverified,
        bool $allKnownHypothesesRefuted,
        bool $openWorldSentinelAutoAdded,
    ): array {
        $gaps = $extraGaps;

        if ($input->evidences === []) {
            $gaps[] = 'no_explicit_diagnosis_evidence_supplied';
        }
        if ($targetLocationHashUnverified) {
            $gaps[] = 'target_location_content_hash_unverified';
        }
        if ($allKnownHypothesesRefuted) {
            $gaps[] = 'all_declared_known_hypotheses_refuted_open_world_only';
        }
        if ($openWorldSentinelAutoAdded) {
            $gaps[] = 'open_world_other_unidentified_sentinel_preserved';
        }
        foreach ($evaluatedConditionsById as $ec) {
            if ($ec->evaluatedState === ConditionEvaluationState::Unknown) {
                $gaps[] = "undetermined_condition:{$ec->condition->id}";
            } elseif ($ec->evaluatedState === ConditionEvaluationState::Unsatisfied) {
                $gaps[] = "unsatisfied_condition:{$ec->condition->id}";
            }
        }
        if ($input->lifecycle->explicitResolutionCriteriaMet && ! $input->lifecycle->fixVerified) {
            $gaps[] = 'resolution_claimed_without_verified_fix';
        }
        if ($input->target->kariCode !== null && ! $input->target->kariBindingEstablished) {
            $gaps[] = 'kari_to_node_formal_binding_not_established_g2_pending';
        }

        $gaps = array_values(array_unique($gaps));
        sort($gaps, SORT_STRING);

        return $gaps;
    }

    /**
     * @return list<string>
     */
    private static function buildAssuranceNotes(
        DiagnosisTarget $target,
        DiagnosisStatus $status,
        CoverageVerdict $sourceVerdict,
        bool $sourceComplete,
        string $explorationStatus,
        bool $directNodeAvailable,
        bool $resultsTruncated = false,
        bool $sourceAnalysisTruncated = false,
        bool $explorationRequirementsSatisfied = false,
    ): array {
        $notes = [
            'SDA never directly observes client intent (real_code_intent_proven=false) and never proves real-code relation completeness (level_d=false).',
            'Candidate hypotheses are exemplary and non-exhaustive under open-world semantics (open_world_hypotheses_exhaustive=false).',
            'External authenticity of client answers or approval records is outside SDA cryptographic binding; Resolved denotes internal satisfaction of declared resolution criteria under supplied evidence.',
        ];

        if ($resultsTruncated) {
            $notes[] = 'Attached Wayfarer traversal returned a truncated subset of matched paths (level_c_results_truncated=true, level_c_all_returned_results_complete=false); returned paths are NOT exhaustive.';
        }

        if ($sourceAnalysisTruncated) {
            $notes[] = 'Source extraction was truncated (level_c_source_analysis_truncated=true); declared scope coverage is incomplete.';
        }

        if (! $directNodeAvailable) {
            $notes[] = "Target granularity is '{$target->targetGranularity}'; exact G1 graph node is not directly modeled and enclosing structure/SourceRange evidence is used without fabricating nodes.";
        }

        if ($target->kariCode !== null && ! $target->kariBindingEstablished) {
            $notes[] = "KARI label '{$target->kariCode}' is a fixed/fixture reference; formal G2 (#37) KARI-to-node binding is not established.";
        }

        if ($status === DiagnosisStatus::SingleCandidateOpenWorld) {
            $notes[] = 'Only one declared known candidate hypothesis survives, but open-world OtherUnidentified remains open and forbids closed-world proof.';
        }

        if ($status === DiagnosisStatus::HoldCoverage) {
            $notes[] = 'Diagnosis held due to incomplete source analysis coverage, out-of-scope file, or unanalyzed relation type.';
        }

        if ($status === DiagnosisStatus::HoldExplorationLimits) {
            if ($explorationStatus === DiagnosisAssurance::EXPLORATION_COMPLETED && $resultsTruncated && ! $explorationRequirementsSatisfied) {
                $notes[] = 'Diagnosis held because Wayfarer exploration executed to completion (level_c_exploration_status=completed) but returned results were truncated (level_c_results_truncated=true), failing declared SDA exploration requirements (level_c_exploration_requirements_satisfied=false).';
            } else {
                $notes[] = "Diagnosis held because required Wayfarer exploration status is '{$explorationStatus}' and SDA exploration requirements are not satisfied.";
            }
        }

        if ($explorationStatus === DiagnosisAssurance::EXPLORATION_NOT_REQUIRED) {
            $notes[] = 'No Wayfarer traversal was required or applied for this diagnosis (level_c_exploration_status=not_required).';
        }

        if (! $sourceComplete) {
            $notes[] = "Overall source analysis coverage is '{$sourceVerdict->value}'; absence in observed graph does not prove absence in real code.";
        }

        return $notes;
    }

    /**
     * @param  list<DeficiencyCategory>  $confirmedDeficiencies
     * @param  list<DeficiencyCategory>  $suspectedDeficiencies
     * @param  list<DeficiencyCategory>  $candidateDeficiencies
     * @param  list<ConditionFact>  $knownConditions
     * @param  list<ConditionFact>  $unsatisfiedConditions
     * @param  list<ConditionFact>  $undeterminedConditions
     * @param  list<ConditionFact>  $conflictedConditions
     * @param  list<EvaluatedCondition>  $evaluatedConditions
     * @param  list<EvaluatedHypothesis>  $evaluatedHypotheses
     * @param  list<string>  $survivingHypothesisIds
     * @param  list<string>  $survivingKnownHypothesisIds
     * @param  list<string>  $discriminatingConditionIds
     * @param  list<string>  $conflictResolutionConditionIds
     * @param  list<string>  $nonDiscriminatingUndeterminedConditionIds
     * @param  list<string>  $analysisCoverageGaps
     * @param  list<string>  $explorationGaps
     * @param  list<string>  $evidenceGaps
     * @param  list<GraphDiagnostic>  $diagnostics
     */
    private static function finalizeAndAssert(
        DiagnosisTarget $target,
        DiagnosisStatus $status,
        DiagnosisSubjectBinding $binding,
        DiagnosisAssurance $assurance,
        DiagnosisLifecycleState $lifecycle,
        array $confirmedDeficiencies,
        array $suspectedDeficiencies,
        array $candidateDeficiencies,
        array $knownConditions,
        array $unsatisfiedConditions,
        array $undeterminedConditions,
        array $conflictedConditions,
        array $evaluatedConditions,
        array $evaluatedHypotheses,
        array $survivingHypothesisIds,
        array $survivingKnownHypothesisIds,
        array $discriminatingConditionIds,
        array $conflictResolutionConditionIds,
        array $nonDiscriminatingUndeterminedConditionIds,
        array $analysisCoverageGaps,
        array $explorationGaps,
        array $evidenceGaps,
        array $diagnostics,
    ): self {
        if ($status === DiagnosisStatus::InvalidInput) {
            if ($diagnostics === [] || $binding->subjectValid) {
                throw new LogicException('InvalidInput diagnosis must carry diagnostics and subjectValid=false.');
            }
        }

        if ($status === DiagnosisStatus::Resolved) {
            if (! $lifecycle->fixVerified || ! $lifecycle->explicitResolutionCriteriaMet) {
                throw new LogicException('Resolved diagnosis requires fixVerified=true and explicitResolutionCriteriaMet=true.');
            }
            if ($confirmedDeficiencies !== [] || $suspectedDeficiencies !== [] || $conflictedConditions !== []) {
                throw new LogicException('Resolved diagnosis cannot carry active deficiencies or conflicts.');
            }
        }

        if ($status === DiagnosisStatus::HoldExplorationLimits) {
            if ($assurance->explorationCompletedWithinDeclaredContract || $assurance->explorationRequirementsSatisfied) {
                throw new LogicException('HoldExplorationLimits diagnosis cannot report satisfied exploration contract requirements (INV-F3-05).');
            }
        }

        if ($assurance->resultsTruncated && $assurance->allReturnedResultsComplete) {
            throw new LogicException('Assurance cannot report allReturnedResultsComplete=true when resultsTruncated=true (INV-F3-05).');
        }

        if ($assurance->realCodeIntentProven || $assurance->realCodeRelationCompletenessProven || $assurance->openWorldHypothesesExhaustive) {
            throw new LogicException('Open-world epistemic invariants violated.');
        }

        return new self(
            target: $target,
            status: $status,
            binding: $binding,
            assurance: $assurance,
            lifecycle: $lifecycle,
            confirmedDeficiencies: $confirmedDeficiencies,
            suspectedDeficiencies: $suspectedDeficiencies,
            candidateDeficiencies: $candidateDeficiencies,
            knownConditions: $knownConditions,
            unsatisfiedConditions: $unsatisfiedConditions,
            undeterminedConditions: $undeterminedConditions,
            conflictedConditions: $conflictedConditions,
            evaluatedConditions: $evaluatedConditions,
            evaluatedHypotheses: $evaluatedHypotheses,
            survivingHypothesisIds: $survivingHypothesisIds,
            survivingKnownHypothesisIds: $survivingKnownHypothesisIds,
            discriminatingConditionIds: $discriminatingConditionIds,
            conflictResolutionConditionIds: $conflictResolutionConditionIds,
            nonDiscriminatingUndeterminedConditionIds: $nonDiscriminatingUndeterminedConditionIds,
            analysisCoverageGaps: $analysisCoverageGaps,
            explorationGaps: $explorationGaps,
            evidenceGaps: $evidenceGaps,
            diagnostics: $diagnostics,
        );
    }
}

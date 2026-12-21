<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Graph\CoverageClaim;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\RelationCoverageStatus;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use InvalidArgumentException;

/**
 * Sealed, immutable result of evaluating a single AtlasPatternRule (G3-P02-F1 / INV-ATLAS-01, 02, 03, 07).
 *
 * Produced EXCLUSIVELY via `AtlasPatternEvaluation::evaluate()` (delegated by `AtlasApplicabilityEvaluator`)
 * so callers cannot forge `ELIGIBLE_FOR_REVIEW` evaluations for unaccepted/unmatched rules or bypass
 * target/location/scope/graph/coverage checks.
 *
 * Invariant (SA-01): `adopted` is ALWAYS `false`. Pattern evaluation NEVER adopts knowledge.
 */
final readonly class AtlasPatternEvaluation
{
    public AtlasRuleIdentity $ruleIdentity;

    public string $ruleId;

    public string $ruleVersion;

    public string $ruleContentDigest;

    public AtlasApplicabilityStatus $applicabilityStatus;

    public AtlasEvaluationState $sa01State;

    public ?string $derivedConditionId;

    /** @var list<bool> */
    public array $guardValues;

    /** @var list<bool> */
    public array $exceptionValues;

    /** @var list<string> */
    public array $missingKeys;

    public bool $missingGuard;

    public bool $missingException;

    public string $scope;

    public SnapshotId $snapshot;

    public string $targetId;

    public bool $mappingEstablished;

    public bool $ruleAccepted;

    /** Always false: pattern applicability evaluation NEVER adopts a rule (SA-01 invariant). */
    public bool $adopted;

    /** @var list<string> */
    public array $matchedFeatureOrigins;

    /** @var list<string> */
    public array $applicabilityNotes;

    public ?string $syntacticVsBehavioralWarning;

    public string $evaluationDigest;

    public ?DiagnosisTarget $target;

    public bool $requiresBehavioralObservation;

    /** @var list<string> */
    public array $requiredAuditKeys;

    /**
     * @param  list<bool>  $guardValues
     * @param  list<bool>  $exceptionValues
     * @param  list<string>  $missingKeys
     * @param  list<string>  $matchedFeatureOrigins
     * @param  list<string>  $applicabilityNotes
     */
    private function __construct(
        AtlasPatternRule $rule,
        ?DiagnosisTarget $target,
        AtlasRuleIdentity $ruleIdentity,
        AtlasApplicabilityStatus $applicabilityStatus,
        AtlasEvaluationState $sa01State,
        ?string $derivedConditionId,
        array $guardValues,
        array $exceptionValues,
        array $missingKeys,
        bool $missingGuard,
        bool $missingException,
        string $scope,
        SnapshotId $snapshot,
        string $targetId,
        bool $mappingEstablished,
        bool $ruleAccepted,
        array $matchedFeatureOrigins = [],
        array $applicabilityNotes = [],
        ?string $syntacticVsBehavioralWarning = null,
    ) {
        $this->ruleIdentity = $ruleIdentity;
        $this->target = $target;
        $this->requiresBehavioralObservation = $rule->requiresBehavioralObservation;
        $this->requiredAuditKeys = $rule->resolutionBasis->requiredAuditKeys;
        $this->ruleId = $ruleIdentity->ruleId;
        $this->ruleVersion = $ruleIdentity->ruleVersion;
        $this->ruleContentDigest = $ruleIdentity->contentDigest;
        $this->applicabilityStatus = $applicabilityStatus;
        $this->sa01State = $sa01State;
        $this->derivedConditionId = $derivedConditionId;

        $gVals = array_values(array_unique($guardValues, SORT_REGULAR));
        sort($gVals);
        $this->guardValues = $gVals;

        $eVals = array_values(array_unique($exceptionValues, SORT_REGULAR));
        sort($eVals);
        $this->exceptionValues = $eVals;

        $mKeys = array_values(array_unique($missingKeys));
        sort($mKeys, SORT_STRING);
        $this->missingKeys = $mKeys;

        $this->missingGuard = $missingGuard;
        $this->missingException = $missingException;
        $this->scope = $scope;
        $this->snapshot = $snapshot;
        $this->targetId = $targetId;
        $this->mappingEstablished = $mappingEstablished;
        $this->ruleAccepted = $ruleAccepted;
        $this->adopted = false;

        $origins = array_values(array_unique($matchedFeatureOrigins));
        sort($origins, SORT_STRING);
        $this->matchedFeatureOrigins = $origins;

        $notes = array_values(array_unique($applicabilityNotes));
        sort($notes, SORT_STRING);
        $this->applicabilityNotes = $notes;

        $this->syntacticVsBehavioralWarning = $syntacticVsBehavioralWarning;

        $payload = json_encode([
            'rule_identity' => $this->ruleIdentity->toArray(),
            'applicability_status' => $this->applicabilityStatus->value,
            'sa01_state' => $this->sa01State->value,
            'derived_condition_id' => $this->derivedConditionId,
            'guard_values' => $this->guardValues,
            'exception_values' => $this->exceptionValues,
            'scope' => $this->scope,
            'snapshot' => [
                'project_id' => $this->snapshot->projectId,
                'import_id' => $this->snapshot->importId,
                'run_id' => $this->snapshot->runId,
                'revision' => $this->snapshot->revision,
                'root_path' => $this->snapshot->rootPath,
            ],
            'target_id' => $this->targetId,
            'subject' => self::subject($this->target),
            'mapping_established' => $this->mappingEstablished,
            'rule_accepted' => $this->ruleAccepted,
            'syntactic_only' => $this->syntacticVsBehavioralWarning !== null,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->evaluationDigest = hash('sha256', $payload);
    }

    /**
     * Sole public factory evaluating a rule under strict runtime types and full INV-ATLAS-01/02/07 checks.
     *
     * @param  mixed  $features  list<AtlasFeatureObservation>
     * @param  mixed  $facts  list<AtlasFactRecord>
     */
    public static function evaluate(
        mixed $rule,
        mixed $features,
        mixed $facts,
        mixed $mappingEstablished,
        mixed $scope,
        mixed $snapshot,
        mixed $targetId,
        mixed $target = null,
        mixed $graph = null,
        mixed $coverageReport = null,
        mixed $sourceAnalysisTruncated = false,
    ): self {
        if (! $rule instanceof AtlasPatternRule) {
            throw new InvalidArgumentException('rule must be an instance of AtlasPatternRule.');
        }

        $mapping = GraphInput::strictBool($mappingEstablished, 'mappingEstablished');
        $cleanScope = GraphInput::nonBlankString($scope, 'scope');
        if (! $snapshot instanceof SnapshotId) {
            throw new InvalidArgumentException('snapshot must be an instance of SnapshotId.');
        }
        $cleanTargetId = GraphInput::nonBlankString($targetId, 'targetId');

        if ($target !== null && ! $target instanceof DiagnosisTarget) {
            throw new InvalidArgumentException('target must be a DiagnosisTarget or null.');
        }
        if ($graph !== null && ! $graph instanceof GraphResult) {
            throw new InvalidArgumentException('graph must be a GraphResult or null.');
        }
        if ($coverageReport !== null && ! $coverageReport instanceof CoverageReport) {
            throw new InvalidArgumentException('coverageReport must be a CoverageReport or null.');
        }
        $truncated = GraphInput::strictBool($sourceAnalysisTruncated, 'sourceAnalysisTruncated');

        $featureList = self::validateFeatureList($features);
        $factList = self::validateFactList($facts);
        $identity = $rule->identity();

        // 1. Pre-evaluation applicability gate (rule scope, target snapshot/granularity/nodeType, coverage)
        $applicabilityNotes = [];
        $applicability = self::checkApplicability(
            rule: $rule,
            scope: $cleanScope,
            snapshot: $snapshot,
            target: $target,
            graph: $graph,
            coverageReport: $coverageReport,
            sourceAnalysisTruncated: $truncated,
            notes: $applicabilityNotes,
        );

        if ($applicability !== AtlasApplicabilityStatus::Applicable) {
            return new self(
                rule: $rule,
                target: $target,
                ruleIdentity: $identity,
                applicabilityStatus: $applicability,
                sa01State: AtlasEvaluationState::NoMatch,
                derivedConditionId: null,
                guardValues: [],
                exceptionValues: [],
                missingKeys: [],
                missingGuard: false,
                missingException: false,
                scope: $cleanScope,
                snapshot: $snapshot,
                targetId: $cleanTargetId,
                mappingEstablished: $mapping,
                ruleAccepted: $rule->accepted,
                matchedFeatureOrigins: [],
                applicabilityNotes: $applicabilityNotes,
            );
        }

        // 2. Match pattern feature ONLY from observed, target-bound, location-aligned, graph-grounded observations (CE-01 / INV-ATLAS-01)
        $matchedOrigins = [];
        $matchedSyntacticOnly = false;
        $matchedNonSyntactic = false;
        foreach ($featureList as $feat) {
            if ($feat->featureKey !== $rule->patternFeatureKey) {
                continue;
            }
            if (! self::observationApplies($feat, $rule, $snapshot, $cleanTargetId, $target, $graph, $applicabilityNotes)) {
                continue;
            }

            $matchedOrigins[] = $feat->origin->value;
            if ($feat->syntacticOnly) {
                $matchedSyntacticOnly = true;
            } else {
                $matchedNonSyntactic = true;
            }
        }

        if ($matchedOrigins === []) {
            return new self(
                rule: $rule,
                target: $target,
                ruleIdentity: $identity,
                applicabilityStatus: AtlasApplicabilityStatus::Applicable,
                sa01State: AtlasEvaluationState::NoMatch,
                derivedConditionId: null,
                guardValues: [],
                exceptionValues: [],
                missingKeys: [],
                missingGuard: false,
                missingException: false,
                scope: $cleanScope,
                snapshot: $snapshot,
                targetId: $cleanTargetId,
                mappingEstablished: $mapping,
                ruleAccepted: $rule->accepted,
                matchedFeatureOrigins: [],
                applicabilityNotes: $applicabilityNotes,
            );
        }

        // 3. Independent SA-01 evidence extraction for guard and exception
        $guardVals = self::extractBooleanEvidence($factList, $rule->guardKey, $cleanScope, $snapshot, $cleanTargetId);
        $exceptionVals = self::extractBooleanEvidence($factList, $rule->exceptionKey, $cleanScope, $snapshot, $cleanTargetId);

        // 4. Exact SA-01 6-state evaluation priority:
        //    CONFLICT -> EXCLUDED -> NEEDS_EVIDENCE -> CANDIDATE_ONLY -> ELIGIBLE_FOR_REVIEW
        if (count($guardVals) === 2 || count($exceptionVals) === 2) {
            $state = AtlasEvaluationState::Conflict;
        } elseif ($guardVals === [false] || $exceptionVals === [true]) {
            $state = AtlasEvaluationState::Excluded;
        } elseif ($guardVals !== [true] || $exceptionVals !== [false]) {
            $state = AtlasEvaluationState::NeedsEvidence;
        } elseif (! $rule->accepted || ! $mapping) {
            $state = AtlasEvaluationState::CandidateOnly;
        } else {
            $state = AtlasEvaluationState::EligibleForReview;
        }

        $missingKeys = [];
        $missingGuard = $guardVals === [];
        $missingException = $exceptionVals === [];
        if ($missingGuard) {
            $missingKeys[] = $rule->guardKey;
        }
        if ($missingException) {
            $missingKeys[] = $rule->exceptionKey;
        }

        $syntacticWarning = null;
        if ($rule->requiresBehavioralObservation && $matchedSyntacticOnly && ! $matchedNonSyntactic) {
            $syntacticWarning = 'Feature observation is syntactic-only; syntactic reference does not establish behavioral or semantic dependency (SA-01 x-x+y invariant).';
        }

        return new self(
            rule: $rule,
            target: $target,
            ruleIdentity: $identity,
            applicabilityStatus: AtlasApplicabilityStatus::Applicable,
            sa01State: $state,
            derivedConditionId: $rule->derivedConditionId,
            guardValues: $guardVals,
            exceptionValues: $exceptionVals,
            missingKeys: $missingKeys,
            missingGuard: $missingGuard,
            missingException: $missingException,
            scope: $cleanScope,
            snapshot: $snapshot,
            targetId: $cleanTargetId,
            mappingEstablished: $mapping,
            ruleAccepted: $rule->accepted,
            matchedFeatureOrigins: $matchedOrigins,
            applicabilityNotes: $applicabilityNotes,
            syntacticVsBehavioralWarning: $syntacticWarning,
        );
    }

    public function ruleCompositeKey(): string
    {
        return $this->ruleIdentity->compositeKey();
    }

    public function matchesRule(AtlasPatternRule $rule): bool
    {
        return $this->ruleIdentity->equals($rule->identity());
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
            'applicability_status' => $this->applicabilityStatus->value,
            'sa01_state' => $this->sa01State->value,
            'derived_condition_id' => $this->derivedConditionId,
            'guard_values' => $this->guardValues,
            'exception_values' => $this->exceptionValues,
            'missing_keys' => $this->missingKeys,
            'missing_guard' => $this->missingGuard,
            'missing_exception' => $this->missingException,
            'scope' => $this->scope,
            'snapshot_revision' => $this->snapshot->revision,
            'target_id' => $this->targetId,
            'subject' => self::subject($this->target),
            'mapping_established' => $this->mappingEstablished,
            'rule_accepted' => $this->ruleAccepted,
            'adopted' => $this->adopted,
            'matched_feature_origins' => $this->matchedFeatureOrigins,
            'applicability_notes' => $this->applicabilityNotes,
            'syntactic_vs_behavioral_warning' => $this->syntacticVsBehavioralWarning,
            'evaluation_digest' => $this->evaluationDigest,
        ];
    }

    /**
     * @param  list<string>  $notes
     */
    private static function checkApplicability(
        AtlasPatternRule $rule,
        string $scope,
        SnapshotId $snapshot,
        ?DiagnosisTarget $target,
        ?GraphResult $graph,
        ?CoverageReport $coverageReport,
        bool $sourceAnalysisTruncated,
        array &$notes,
    ): AtlasApplicabilityStatus {
        // CE-01: Enforce rule applicableScope binding
        if ($rule->applicableScope !== $scope) {
            $notes[] = 'rule_applicable_scope_mismatch:'.$rule->applicableScope.'!='.$scope;

            return AtlasApplicabilityStatus::NotApplicableOutOfScope;
        }

        if ($target === null && $rule->requiredGranularities !== []) {
            $notes[] = 'missing_target_for_required_granularity';

            return AtlasApplicabilityStatus::HoldInsufficientCoverage;
        }

        if ($target !== null) {
            if (! self::hasConsistentTargetReferences($target, $snapshot)) {
                $notes[] = 'target_snapshot_or_nested_reference_mismatch';

                return AtlasApplicabilityStatus::InvalidInput;
            }

            if ($target->targetGranularity === DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE) {
                $notes[] = 'target_out_of_scope_file';

                return AtlasApplicabilityStatus::NotApplicableOutOfScope;
            }

            if (
                $rule->requiredGranularities !== []
                && ! in_array($target->targetGranularity, $rule->requiredGranularities, true)
            ) {
                $notes[] = 'target_granularity_not_supported_by_rule:'.$target->targetGranularity;

                return AtlasApplicabilityStatus::NotApplicableGranularityUnmodeled;
            }
        }

        if ($graph !== null && ! $graph->snapshot->equals($snapshot)) {
            $notes[] = 'graph_snapshot_mismatch';

            return AtlasApplicabilityStatus::InvalidInput;
        }

        if ($coverageReport !== null && ! $coverageReport->snapshot->equals($snapshot)) {
            $notes[] = 'coverage_report_snapshot_mismatch';

            return AtlasApplicabilityStatus::InvalidInput;
        }

        $reference = $target?->structureRef;
        if ($reference === null && $rule->requiredNodeTypes !== []) {
            $notes[] = 'missing_target_structure_ref_for_required_node_types';

            return AtlasApplicabilityStatus::HoldInsufficientCoverage;
        }
        if ($reference !== null) {
            if ($graph === null) {
                $notes[] = 'missing_graph_for_target_structure_ref';

                return AtlasApplicabilityStatus::HoldInsufficientCoverage;
            }
            $node = AtlasReferenceValidation::currentNode($graph, $reference->nodeId);
            if ($node === null) {
                $notes[] = 'target_structure_ref_missing_in_graph:'.$reference->nodeId;

                return AtlasApplicabilityStatus::InvalidInput;
            }
            if ($target->focusLocation !== null && $node->source !== null
                && ! AtlasReferenceValidation::contains($node->source, $target->focusLocation)) {
                $notes[] = 'target_focus_does_not_match_graph_node:'.$reference->nodeId;

                return AtlasApplicabilityStatus::InvalidInput;
            }
            if ($rule->requiredNodeTypes !== [] && ! in_array($node->type, $rule->requiredNodeTypes, true)) {
                $notes[] = 'target_node_type_not_in_rule_scope:'.$node->type->name;

                return AtlasApplicabilityStatus::NotApplicableGranularityUnmodeled;
            }
        }

        // Coverage checks apply whenever rule declares required relation types or source analysis failed/truncated.
        if ($sourceAnalysisTruncated && $rule->requiredRelationTypes !== []) {
            $notes[] = 'source_analysis_truncated_for_relation_dependent_rule';

            return AtlasApplicabilityStatus::HoldInsufficientCoverage;
        }

        // CE-01: NEVER silently pass requiredRelationTypes when coverageReport is null!
        if ($rule->requiredRelationTypes !== [] && $coverageReport === null) {
            $notes[] = 'missing_coverage_report_for_required_relation_types';

            return AtlasApplicabilityStatus::HoldInsufficientCoverage;
        }

        if ($coverageReport !== null) {
            if ($coverageReport->claimedStatus === CoverageClaim::Failed || $coverageReport->claimedStatus === CoverageClaim::Unestablished) {
                $notes[] = 'coverage_claim_insufficient:'.$coverageReport->claimedStatus->value;

                return AtlasApplicabilityStatus::HoldInsufficientCoverage;
            }

            if ($rule->requiredRelationTypes !== []) {
                $relations = AtlasReferenceValidation::relationCoverage($snapshot, $coverageReport, $graph);
                if ($relations === null) {
                    $notes[] = 'inconsistent_relation_coverage';

                    return AtlasApplicabilityStatus::InvalidInput;
                }
                if ($coverageReport->truncated) {
                    $notes[] = 'coverage_report_truncated_for_relation_dependent_rule';

                    return AtlasApplicabilityStatus::HoldInsufficientCoverage;
                }
                foreach ($rule->requiredRelationTypes as $relType) {
                    $status = $relations[$relType->name]->status ?? null;
                    if ($status !== RelationCoverageStatus::CoveredForDeclaredScope) {
                        $statusLabel = $status instanceof RelationCoverageStatus ? $status->value : 'missing';
                        $notes[] = 'required_relation_not_covered:'.$relType->name.':'.$statusLabel;

                        return AtlasApplicabilityStatus::HoldInsufficientCoverage;
                    }
                }
            }
        }

        return AtlasApplicabilityStatus::Applicable;
    }

    public static function hasConsistentTargetReferences(DiagnosisTarget $target, SnapshotId $snapshot): bool
    {
        return AtlasReferenceValidation::targetIsCurrent($target, $snapshot);
    }

    public static function targetMatchesGraph(DiagnosisTarget $target, GraphResult $graph): bool
    {
        if (! self::hasConsistentTargetReferences($target, $graph->snapshot)) {
            return false;
        }
        if ($target->structureRef === null) {
            return true;
        }

        $node = AtlasReferenceValidation::currentNode($graph, $target->structureRef->nodeId);

        return $node !== null && ($target->focusLocation === null || $node->source === null
            || AtlasReferenceValidation::contains($node->source, $target->focusLocation));
    }

    /** @return array<string, mixed>|null */
    public static function subject(?DiagnosisTarget $target): ?array
    {
        if ($target === null) {
            return null;
        }

        $subject = $target->toArray();
        unset($subject['scope_description']);
        $subject['structure_snapshot'] = $target->structureRef === null ? null : get_object_vars($target->structureRef->snapshot);
        $subject['focus_snapshot'] = $target->focusLocation === null ? null : get_object_vars($target->focusLocation->snapshot);

        return $subject;
    }

    /** @param list<string> $applicabilityNotes */
    public static function observationApplies(
        AtlasFeatureObservation $feat,
        AtlasPatternRule $rule,
        SnapshotId $snapshot,
        string $cleanTargetId,
        ?DiagnosisTarget $target,
        ?GraphResult $graph,
        array &$applicabilityNotes,
    ): bool {
        if (! $feat->snapshot->equals($snapshot)) {
            $applicabilityNotes[] = 'ignored_cross_snapshot_feature:'.$feat->featureKey;

            return false;
        }
        if (! $feat->origin->isObservedForPatternMatch()) {
            $applicabilityNotes[] = 'ignored_non_observed_feature_origin:'.$feat->origin->value;

            return false;
        }

        if (($graph !== null && ! $graph->snapshot->equals($snapshot))
            || ($target !== null && (! self::hasConsistentTargetReferences($target, $snapshot)
                || $target->targetGranularity === DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE
                || ($graph !== null && ! self::targetMatchesGraph($target, $graph))))) {
            $applicabilityNotes[] = 'ignored_feature_for_inconsistent_target:'.$feat->featureKey;

            return false;
        }

        // Target node binding check
        if ($feat->targetNodeId !== null) {
            if ($target !== null && $target->structureRef !== null) {
                if ($feat->targetNodeId !== $target->structureRef->nodeId) {
                    $applicabilityNotes[] = 'ignored_mismatched_feature_target_node:'.$feat->targetNodeId;

                    return false;
                }
            } elseif ($feat->targetNodeId !== $cleanTargetId) {
                $applicabilityNotes[] = 'ignored_mismatched_feature_target_id:'.$feat->targetNodeId;

                return false;
            }
        }

        // Location alignment check for code/structure observations (distinct from external spec documents)
        $isCodeOrStructureOrigin = $feat->origin === FeatureOrigin::MosaicObservedStructure
            || $feat->origin === FeatureOrigin::WayfarerConfirmedRelation
            || $feat->origin === FeatureOrigin::FixedSourceLocalObservation;

        if ($isCodeOrStructureOrigin && $feat->focusLocation !== null && $target !== null && $target->focusLocation !== null) {
            $fLoc = $feat->focusLocation;
            $tLoc = $target->focusLocation;
            if ($fLoc->path !== $tLoc->path) {
                $applicabilityNotes[] = 'ignored_mismatched_feature_location_file:'.$fLoc->path;

                return false;
            }
            if ($fLoc->endLine < $tLoc->startLine || $fLoc->startLine > $tLoc->endLine) {
                $applicabilityNotes[] = 'ignored_mismatched_feature_location_lines:'.$fLoc->startLine.'-'.$fLoc->endLine;

                return false;
            }
            if (
                $fLoc->contentSha256 !== null
                && $tLoc->contentSha256 !== null
                && ! hash_equals($tLoc->contentSha256, $fLoc->contentSha256)
            ) {
                $applicabilityNotes[] = 'ignored_mismatched_feature_location_hash:'.$fLoc->path;

                return false;
            }
        }

        if ($feat->origin === FeatureOrigin::FixedSourceLocalObservation) {
            $nodeId = $feat->targetNodeId ?? $target?->structureRef?->nodeId;
            $node = $nodeId !== null && $graph !== null ? AtlasReferenceValidation::currentNode($graph, $nodeId) : null;
            $location = $feat->focusLocation;
            if (($nodeId !== null && $node === null)
                || ($location !== null && $graph !== null && ! AtlasReferenceValidation::locationMatchesGraphFiles($location, $graph))
                || ($location !== null && $node?->source !== null && ! AtlasReferenceValidation::contains($node->source, $location))) {
                $applicabilityNotes[] = 'ignored_fixed_source_feature_location_mismatch:'.$feat->featureKey;

                return false;
            }
        }

        // Graph grounding check for MosaicObservedStructure / WayfarerConfirmedRelation (CE-01)
        if ($feat->origin === FeatureOrigin::MosaicObservedStructure) {
            if ($graph === null) {
                $applicabilityNotes[] = 'ignored_unverified_mosaic_feature_without_graph:'.$feat->featureKey;

                return false;
            }
            $nodeIdToVerify = $feat->targetNodeId ?? $target?->structureRef?->nodeId;
            if ($nodeIdToVerify === null) {
                $applicabilityNotes[] = 'ignored_mosaic_feature_missing_node_binding:'.$feat->featureKey;

                return false;
            }
            $node = AtlasReferenceValidation::currentNode($graph, $nodeIdToVerify);
            if ($node === null) {
                $applicabilityNotes[] = 'ignored_mosaic_feature_node_absent_in_graph:'.$nodeIdToVerify;

                return false;
            }
            if (
                isset($feat->attributes['structure_type'])
                && $feat->attributes['structure_type'] !== $node->type->name
            ) {
                $applicabilityNotes[] = 'ignored_mosaic_feature_structure_type_mismatch:'.$feat->attributes['structure_type'];

                return false;
            }
            if ($feat->focusLocation !== null && $node->source !== null
                && ! AtlasReferenceValidation::contains($node->source, $feat->focusLocation)) {
                $applicabilityNotes[] = 'ignored_mosaic_feature_location_mismatch:'.$nodeIdToVerify;

                return false;
            }
        } elseif ($feat->origin === FeatureOrigin::WayfarerConfirmedRelation) {
            if ($graph === null) {
                $applicabilityNotes[] = 'ignored_unverified_wayfarer_feature_without_graph:'.$feat->featureKey;

                return false;
            }
            if (! AtlasReferenceValidation::graphReferencesAreValid($graph)) {
                $applicabilityNotes[] = 'ignored_wayfarer_feature_with_invalid_graph:'.$feat->featureKey;

                return false;
            }
            $nodeIdToVerify = $feat->targetNodeId ?? $target?->structureRef?->nodeId;
            foreach ($graph->edges as $edge) {
                if (($edge->source->nodeId === $nodeIdToVerify || $edge->target->nodeId === $nodeIdToVerify)
                    && $edge->source->snapshot->equals($snapshot)
                    && $edge->target->snapshot->equals($snapshot)
                    && ($edge->type !== RelationType::Calls || $edge->site !== null)
                    && ($edge->site === null || AtlasReferenceValidation::locationMatchesGraphFiles($edge->site, $graph))
                    && ($feat->attributes['edge_id'] ?? $edge->id) === $edge->id
                    && ($feat->attributes['relation_type'] ?? $edge->type->name) === $edge->type->name
                    && ($rule->requiredRelationTypes === [] || in_array($edge->type, $rule->requiredRelationTypes, true))) {
                    return true;
                }
            }
            $applicabilityNotes[] = 'ignored_wayfarer_feature_without_matching_edge:'.$feat->featureKey;

            return false;
        }

        return true;
    }

    /**
     * Exact SA-01 boolean evidence extraction: returns sorted unique bool values (`[]`, `[false]`, `[true]`, `[false, true]`).
     *
     * @param  list<AtlasFactRecord>  $facts
     * @return list<bool>
     */
    private static function extractBooleanEvidence(
        array $facts,
        string $key,
        string $scope,
        SnapshotId $snapshot,
        string $targetId,
    ): array {
        $hasFalse = false;
        $hasTrue = false;

        foreach ($facts as $fact) {
            if (! $fact->isEligibleFor($key, $scope, $snapshot, $targetId)) {
                continue;
            }
            if ($fact->value) {
                $hasTrue = true;
            } else {
                $hasFalse = true;
            }
        }

        $out = [];
        if ($hasFalse) {
            $out[] = false;
        }
        if ($hasTrue) {
            $out[] = true;
        }

        return $out;
    }

    /**
     * @return list<AtlasFeatureObservation>
     */
    private static function validateFeatureList(mixed $features): array
    {
        if (! is_array($features) || ! array_is_list($features)) {
            throw new InvalidArgumentException('features must be a list of AtlasFeatureObservation.');
        }
        $out = [];
        foreach ($features as $i => $item) {
            if (! $item instanceof AtlasFeatureObservation) {
                throw new InvalidArgumentException("features[{$i}] must be an AtlasFeatureObservation.");
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @return list<AtlasFactRecord>
     */
    private static function validateFactList(mixed $facts): array
    {
        if (! is_array($facts) || ! array_is_list($facts)) {
            throw new InvalidArgumentException('facts must be a list of AtlasFactRecord.');
        }
        $out = [];
        foreach ($facts as $i => $item) {
            if (! $item instanceof AtlasFactRecord) {
                throw new InvalidArgumentException("facts[{$i}] must be an AtlasFactRecord.");
            }
            $out[] = $item;
        }

        return $out;
    }
}

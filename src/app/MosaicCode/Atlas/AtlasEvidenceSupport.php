<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Diagnosis\ConditionEvaluationState;
use App\MosaicCode\Diagnosis\DiagnosisEvaluators;
use App\MosaicCode\Diagnosis\DiagnosisEvidence;
use App\MosaicCode\Diagnosis\DiagnosisInput;
use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\TargetScopeStatus;

/**
 * Positive evidence per condition, computed from the same applicability rules as SDA.
 */
final readonly class AtlasEvidenceSupport
{
    /**
     * @param  array<string, array<string, true>>  $presentKinds
     * @param  array<string, true>  $verifiedLocalConditions
     */
    private function __construct(
        private DiagnosisTarget $target,
        public array $presentKinds,
        private array $verifiedLocalConditions,
    ) {}

    public static function evaluate(DiagnosisInput $input): self
    {
        $snapshot = $input->graph->snapshot;
        if (! AtlasPatternEvaluation::targetMatchesGraph($input->target, $input->graph)
            || ($input->manifest !== null && ! $input->manifest->snapshot->equals($snapshot))
            || ($input->coverageReport !== null && ! $input->coverageReport->snapshot->equals($snapshot))) {
            return new self($input->target, [], []);
        }

        $conditionIds = [];
        foreach ($input->conditions as $condition) {
            if (isset($conditionIds[$condition->id])) {
                return new self($input->target, [], []);
            }
            $conditionIds[$condition->id] = true;
        }

        // Keep SDA stage-one integrity separate from Atlas eligibility for positive use.
        $fileHashes = [];
        foreach ($input->manifest->files ?? [] as $file) {
            $fileHashes[$file->logicalPath] = $file->contentSha256;
        }
        foreach ($input->coverageReport->fileRecords ?? [] as $record) {
            $fileHashes[$record->logicalPath] = $record->contentSha256;
        }

        $evidenceById = [];
        $eligible = [];
        $seen = [];
        foreach ($input->evidences as $evidence) {
            if (isset($seen[$evidence->id])) {
                return new self($input->target, [], []);
            }
            $seen[$evidence->id] = true;
            $location = $evidence->location;
            if (! AtlasNamespaceGuard::isReserved($evidence->id)
                && ($evidence->boundSnapshot === null || $evidence->boundSnapshot->equals($snapshot))
                && ($location === null || ($location->snapshot->equals($snapshot)
                    && ($location->contentSha256 === null || ! isset($fileHashes[$location->path])
                        || hash_equals($fileHashes[$location->path], $location->contentSha256))))
                && ! in_array($evidence->attributes['atlas_origin'] ?? null, [
                    FeatureOrigin::AtlasInferredCandidate->value, FeatureOrigin::UnanalyzedOrUnknown->value,
                ], true)) {
                $evidenceById[$evidence->id] = $evidence;
                if (($evidence->kind !== DiagnosisEvidence::KIND_VERIFICATION_RECORD || $evidence->isPassingVerificationRecord())
                    && ($location === null || AtlasReferenceValidation::evidenceLocationAgrees($location, $snapshot, $input->manifest, $input->coverageReport))
                    && ! self::contradictsCodeHash($evidence, $input)) {
                    $eligible[$evidence->id] = true;
                }
            }
        }
        $application = DiagnosisEvaluators::evaluateEvidenceApplicability($input, $evidenceById);
        $conditions = DiagnosisEvaluators::evaluateConditions(
            $input->conditions,
            $application['applicableById'],
            $application['effectiveConditionScopeById'],
            $application['positiveUseIneligibleIds'],
        );
        $kinds = [];
        $local = [];
        $focus = $input->target->focusLocation;
        $targetId = $input->target->structureRef?->nodeId;
        $focusVerified = self::hasCurrentFocus($input->target, $snapshot, $input->manifest)
            && ($targetId === null || ($input->manifest !== null && self::nodeInManifest($input->graph, $targetId, $input->manifest)));

        foreach ($conditions['evaluatedById'] as $evaluation) {
            $condition = $evaluation->condition;
            if (AtlasNamespaceGuard::isReserved($condition->id)) {
                continue;
            }
            // SDA preserves both polarities for diagnosis. Only unopposed IDs count toward a required kind.
            $positiveEvidenceIds = array_diff(
                $evaluation->applicableSupportingEvidenceIds,
                $evaluation->applicableContradictingEvidenceIds,
            );
            foreach ($positiveEvidenceIds as $id) {
                $evidence = $application['applicableById'][$id];
                // SDA already established the bidirectional link and its effective scope.
                if (! isset($eligible[$id])
                    || ($evidence->crossSnapshotPolicy === DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD
                        && ! isset($eligible[$evidence->reverificationEvidenceId]))) {
                    continue;
                }
                $kinds[$condition->id][$evidence->kind] = true;
                $location = $evidence->location;
                if ($focusVerified && $evaluation->evaluatedState === ConditionEvaluationState::Satisfied
                    && $evidence->isPassingVerificationRecord() && $evidence->boundSnapshot?->equals($snapshot)
                    && $focus !== null && $location !== null && $location->snapshot->equals($focus->snapshot)
                    && $location->path === $focus->path && $location->contentSha256 !== null
                    && $location->contentSha256 === $focus->contentSha256
                    && $location->startLine <= $focus->endLine && $location->endLine >= $focus->startLine) {
                    $local[$condition->id] = true;
                }
            }
        }

        return new self($input->target, $kinds, $local);
    }

    public function verifiesLocalCondition(DiagnosisTarget $target, string $conditionId): bool
    {
        return AtlasPatternEvaluation::subject($target) === AtlasPatternEvaluation::subject($this->target)
            && isset($this->verifiedLocalConditions[$conditionId]);
    }

    public static function hasCurrentFocus(DiagnosisTarget $target, SnapshotId $snapshot, ?AnalysisTargetManifest $manifest): bool
    {
        return AtlasReferenceValidation::hasCurrentFocus($target, $snapshot, $manifest);
    }

    private static function nodeInManifest(GraphResult $graph, string $id, AnalysisTargetManifest $manifest): bool
    {
        $node = AtlasReferenceValidation::currentNode($graph, $id);
        if ($node === null || ! $manifest->snapshot->equals($graph->snapshot)) {
            return false;
        }

        return $node->source === null
            ? $node->type === StructureType::File
            : self::rangeInManifest($node->source, $manifest);
    }

    private static function rangeInManifest(SourceRange $range, AnalysisTargetManifest $manifest): bool
    {
        $entries = array_filter($manifest->files, static fn ($file) => $file->logicalPath === $range->path);

        return count($entries) === 1 && reset($entries)->scopeStatus === TargetScopeStatus::InScope
            && AtlasReferenceValidation::evidenceLocationAgrees($range, $manifest->snapshot, $manifest, null);
    }

    private static function contradictsCodeHash(DiagnosisEvidence $evidence, DiagnosisInput $input): bool
    {
        $location = $evidence->location;
        $focus = $input->target->focusLocation;
        $id = $input->target->structureRef?->nodeId;
        if ($evidence->kind !== DiagnosisEvidence::KIND_CODE_OBSERVATION || $location?->contentSha256 === null
            || $id === null || $evidence->targetNodeId !== $id || $focus === null || $location->path !== $focus->path
            || $location->endLine < $focus->startLine || $location->startLine > $focus->endLine) {
            return false;
        }

        $known = [$focus, AtlasReferenceValidation::currentNode($input->graph, $id)?->source];
        foreach ($input->graph->nodes as $node) {
            if ($node->type === StructureType::File && $node->reference->snapshot->equals($input->graph->snapshot)) {
                $known[] = $node->source;
            }
        }
        foreach ($known as $source) {
            if ($source?->contentSha256 !== null && $source->path === $location->path
                && $source->snapshot->equals($location->snapshot) && ! hash_equals($source->contentSha256, $location->contentSha256)) {
                return true;
            }
        }

        return false;
    }
}

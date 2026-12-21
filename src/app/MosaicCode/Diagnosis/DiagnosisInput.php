<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\Extractor\PhpGraphExtractionResult;
use App\MosaicCode\Graph\Extractor\UnresolvedReference;
use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphVerificationReport;
use App\MosaicCode\Graph\Traversal\TraversalInput;
use App\MosaicCode\Graph\Traversal\TraversalResult;
use InvalidArgumentException;

/**
 * Validated input envelope for Structural Deficiency Analysis (G3-P01-F1 / Sections 4, 5, 9).
 *
 * All public construction paths (`__construct` and `fromExtractionResult`) accept `mixed`
 * parameters and enforce strict runtime types so non-`strict_types` callers cannot bypass
 * validation via PHP implicit type coercion (CE-G3-R1-06b).
 */
final readonly class DiagnosisInput
{
    public DiagnosisTarget $target;

    public GraphResult $graph;

    public ?GraphVerificationReport $verificationReport;

    public ?CoverageReport $coverageReport;

    public ?AnalysisTargetManifest $manifest;

    /** @var list<TraversalResult> */
    public array $traversalResults;

    /** @var list<ConditionFact> */
    public array $conditions;

    /** @var list<DiagnosisEvidence> */
    public array $evidences;

    /** @var list<DiagnosticHypothesis> */
    public array $hypotheses;

    public DiagnosisLifecycleState $lifecycle;

    /** @var list<string> */
    public array $requiredResolutionConditionIds;

    public bool $requireCoverageForResolution;

    public bool $requireCompleteExploration;

    /** @var list<TraversalRequirement> */
    public array $traversalRequirements;

    public bool $requireCodeFixVerificationForResolution;

    public bool $requireMarkerRemovalForResolution;

    /** @var list<UnresolvedReference> */
    public array $unresolvedReferences;

    public bool $sourceAnalysisTruncated;

    /**
     * @param  list<TraversalResult>  $traversalResults
     * @param  list<ConditionFact>  $conditions
     * @param  list<DiagnosisEvidence>  $evidences
     * @param  list<DiagnosticHypothesis>  $hypotheses
     * @param  list<string>  $requiredResolutionConditionIds
     * @param  list<TraversalRequirement>  $traversalRequirements
     * @param  list<UnresolvedReference>  $unresolvedReferences
     */
    public function __construct(
        mixed $target,
        mixed $graph,
        mixed $verificationReport = null,
        mixed $coverageReport = null,
        mixed $manifest = null,
        mixed $traversalResults = [],
        mixed $conditions = [],
        mixed $evidences = [],
        mixed $hypotheses = [],
        mixed $lifecycle = new DiagnosisLifecycleState,
        mixed $requiredResolutionConditionIds = [],
        mixed $requireCoverageForResolution = true,
        mixed $requireCompleteExploration = false,
        mixed $traversalRequirements = [],
        mixed $requireCodeFixVerificationForResolution = true,
        mixed $requireMarkerRemovalForResolution = false,
        mixed $unresolvedReferences = [],
        mixed $sourceAnalysisTruncated = false,
    ) {
        if (! $target instanceof DiagnosisTarget) {
            throw new InvalidArgumentException('target must be an instance of DiagnosisTarget.');
        }

        if (! $graph instanceof GraphResult) {
            throw new InvalidArgumentException('graph must be an instance of GraphResult.');
        }

        if ($verificationReport !== null && ! $verificationReport instanceof GraphVerificationReport) {
            throw new InvalidArgumentException('verificationReport must be an instance of GraphVerificationReport or null.');
        }

        if ($coverageReport !== null && ! $coverageReport instanceof CoverageReport) {
            throw new InvalidArgumentException('coverageReport must be an instance of CoverageReport or null.');
        }

        if ($manifest !== null && ! $manifest instanceof AnalysisTargetManifest) {
            throw new InvalidArgumentException('manifest must be an instance of AnalysisTargetManifest or null.');
        }

        if (! $lifecycle instanceof DiagnosisLifecycleState) {
            throw new InvalidArgumentException('lifecycle must be an instance of DiagnosisLifecycleState.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($traversalResults) || ! array_is_list($traversalResults)) {
            throw new InvalidArgumentException('traversalResults must be a list of TraversalResult.');
        }
        foreach ($traversalResults as $idx => $tr) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime guard for untyped/coercive callers despite PHPDoc)
            if (! $tr instanceof TraversalResult) {
                throw new InvalidArgumentException("traversalResults.{$idx} must be an instance of TraversalResult.");
            }
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($conditions) || ! array_is_list($conditions)) {
            throw new InvalidArgumentException('conditions must be a list of ConditionFact.');
        }
        foreach ($conditions as $idx => $c) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime guard for untyped/coercive callers despite PHPDoc)
            if (! $c instanceof ConditionFact) {
                throw new InvalidArgumentException("conditions.{$idx} must be an instance of ConditionFact.");
            }
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($evidences) || ! array_is_list($evidences)) {
            throw new InvalidArgumentException('evidences must be a list of DiagnosisEvidence.');
        }
        foreach ($evidences as $idx => $ev) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime guard for untyped/coercive callers despite PHPDoc)
            if (! $ev instanceof DiagnosisEvidence) {
                throw new InvalidArgumentException("evidences.{$idx} must be an instance of DiagnosisEvidence.");
            }
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($hypotheses) || ! array_is_list($hypotheses)) {
            throw new InvalidArgumentException('hypotheses must be a list of DiagnosticHypothesis.');
        }
        foreach ($hypotheses as $idx => $h) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime guard for untyped/coercive callers despite PHPDoc)
            if (! $h instanceof DiagnosticHypothesis) {
                throw new InvalidArgumentException("hypotheses.{$idx} must be an instance of DiagnosticHypothesis.");
            }
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($requiredResolutionConditionIds) || ! array_is_list($requiredResolutionConditionIds)) {
            throw new InvalidArgumentException('requiredResolutionConditionIds must be a list of non-blank strings.');
        }
        /** @var array<string, string> $reqSet */
        $reqSet = [];
        foreach ($requiredResolutionConditionIds as $idx => $cid) {
            $id = GraphInput::nonBlankString($cid, "requiredResolutionConditionIds.{$idx}");
            $reqSet['id:'.$id] = $id;
        }
        $reqIds = array_values($reqSet);
        sort($reqIds, SORT_STRING);

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($traversalRequirements) || ! array_is_list($traversalRequirements)) {
            throw new InvalidArgumentException('traversalRequirements must be a list of TraversalRequirement.');
        }
        foreach ($traversalRequirements as $idx => $req) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime guard for untyped/coercive callers despite PHPDoc)
            if (! $req instanceof TraversalRequirement) {
                throw new InvalidArgumentException("traversalRequirements.{$idx} must be an instance of TraversalRequirement.");
            }
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($unresolvedReferences) || ! array_is_list($unresolvedReferences)) {
            throw new InvalidArgumentException('unresolvedReferences must be a list of UnresolvedReference.');
        }
        foreach ($unresolvedReferences as $idx => $uref) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime guard for untyped/coercive callers despite PHPDoc)
            if (! $uref instanceof UnresolvedReference) {
                throw new InvalidArgumentException("unresolvedReferences.{$idx} must be an instance of UnresolvedReference.");
            }
        }

        $this->target = $target;
        $this->graph = $graph;
        $this->verificationReport = $verificationReport;
        $this->coverageReport = $coverageReport;
        $this->manifest = $manifest;
        $this->traversalResults = $traversalResults;
        $this->conditions = $conditions;
        $this->evidences = $evidences;
        $this->hypotheses = $hypotheses;
        $this->lifecycle = $lifecycle;
        $this->requiredResolutionConditionIds = $reqIds;
        $this->requireCoverageForResolution = GraphInput::strictBool($requireCoverageForResolution, 'requireCoverageForResolution');
        $this->requireCompleteExploration = GraphInput::strictBool($requireCompleteExploration, 'requireCompleteExploration');
        $this->traversalRequirements = $traversalRequirements;
        $this->requireCodeFixVerificationForResolution = GraphInput::strictBool($requireCodeFixVerificationForResolution, 'requireCodeFixVerificationForResolution');
        $this->requireMarkerRemovalForResolution = GraphInput::strictBool($requireMarkerRemovalForResolution, 'requireMarkerRemovalForResolution');
        $this->unresolvedReferences = $unresolvedReferences;
        $this->sourceAnalysisTruncated = GraphInput::strictBool($sourceAnalysisTruncated, 'sourceAnalysisTruncated');
    }

    /**
     * Build the exact Wayfarer TraversalInput corresponding to this DiagnosisInput's analysis evidence
     * so TraversalSubjectBinding::matchesInput() can be reused directly without custom digests (CE-G3-R2-01a).
     */
    public function toTraversalInput(): TraversalInput
    {
        return new TraversalInput(
            graph: $this->graph,
            verificationReport: $this->verificationReport,
            coverageReport: $this->coverageReport,
            manifest: $this->manifest,
            unresolvedReferences: $this->unresolvedReferences,
            sourceAnalysisTruncated: $this->sourceAnalysisTruncated,
        );
    }

    /**
     * Convenience constructor wiring directly from G1-E01-F2 PhpGraphExtractionResult.
     * Accepts `mixed` parameters and enforces strict runtime types to block coercive callers (CE-G3-R1-06b).
     *
     * @param  list<TraversalResult>  $traversalResults
     * @param  list<ConditionFact>  $conditions
     * @param  list<DiagnosisEvidence>  $evidences
     * @param  list<DiagnosticHypothesis>  $hypotheses
     * @param  list<string>  $requiredResolutionConditionIds
     * @param  list<TraversalRequirement>  $traversalRequirements
     */
    public static function fromExtractionResult(
        mixed $target,
        mixed $extractionResult,
        mixed $traversalResults = [],
        mixed $conditions = [],
        mixed $evidences = [],
        mixed $hypotheses = [],
        mixed $lifecycle = new DiagnosisLifecycleState,
        mixed $requiredResolutionConditionIds = [],
        mixed $requireCoverageForResolution = true,
        mixed $requireCompleteExploration = false,
        mixed $traversalRequirements = [],
        mixed $requireCodeFixVerificationForResolution = true,
        mixed $requireMarkerRemovalForResolution = false,
    ): self {
        if (! $extractionResult instanceof PhpGraphExtractionResult) {
            throw new InvalidArgumentException('extractionResult must be an instance of PhpGraphExtractionResult.');
        }

        return new self(
            target: $target,
            graph: $extractionResult->graph,
            verificationReport: $extractionResult->verificationReport,
            coverageReport: $extractionResult->coverageReport,
            manifest: $extractionResult->manifest,
            traversalResults: $traversalResults,
            conditions: $conditions,
            evidences: $evidences,
            hypotheses: $hypotheses,
            lifecycle: $lifecycle,
            requiredResolutionConditionIds: $requiredResolutionConditionIds,
            requireCoverageForResolution: $requireCoverageForResolution,
            requireCompleteExploration: $requireCompleteExploration,
            traversalRequirements: $traversalRequirements,
            requireCodeFixVerificationForResolution: $requireCodeFixVerificationForResolution,
            requireMarkerRemovalForResolution: $requireMarkerRemovalForResolution,
            unresolvedReferences: $extractionResult->unresolvedReferences,
            sourceAnalysisTruncated: $extractionResult->truncated,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Traversal;

use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\Extractor\PhpGraphExtractionResult;
use App\MosaicCode\Graph\Extractor\UnresolvedReference;
use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphVerificationReport;
use InvalidArgumentException;

/**
 * Validated input envelope pairing a GraphResult with its optional DVB verification report,
 * CoverageReport, AnalysisTargetManifest, and source-level UnresolvedReferences (G1-P03-F1).
 */
final readonly class TraversalInput
{
    public GraphResult $graph;

    public ?GraphVerificationReport $verificationReport;

    public ?CoverageReport $coverageReport;

    public ?AnalysisTargetManifest $manifest;

    /** @var list<UnresolvedReference> */
    public array $unresolvedReferences;

    public bool $explicitSourceAnalysisTruncated;

    public bool $sourceAnalysisTruncated;

    /**
     * @param  list<UnresolvedReference>  $unresolvedReferences
     */
    public function __construct(
        mixed $graph,
        mixed $verificationReport = null,
        mixed $coverageReport = null,
        mixed $manifest = null,
        mixed $unresolvedReferences = [],
        mixed $sourceAnalysisTruncated = false,
    ) {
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

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($unresolvedReferences) || ! array_is_list($unresolvedReferences)) {
            throw new InvalidArgumentException('unresolvedReferences must be a list of UnresolvedReference.');
        }

        foreach ($unresolvedReferences as $idx => $ref) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime element guard for untyped/coercive callers despite PHPDoc)
            if (! $ref instanceof UnresolvedReference) {
                throw new InvalidArgumentException("unresolvedReferences.{$idx} must be an instance of UnresolvedReference.");
            }
        }

        $explicitTruncated = GraphInput::strictBool($sourceAnalysisTruncated, 'sourceAnalysisTruncated');

        $this->graph = $graph;
        $this->verificationReport = $verificationReport;
        $this->coverageReport = $coverageReport;
        $this->manifest = $manifest;
        $this->unresolvedReferences = $unresolvedReferences;
        $this->explicitSourceAnalysisTruncated = $explicitTruncated;
        $this->sourceAnalysisTruncated = $explicitTruncated || ($coverageReport !== null && $coverageReport->truncated);
    }

    public static function fromExtractionResult(PhpGraphExtractionResult $result): self
    {
        return new self(
            graph: $result->graph,
            verificationReport: $result->verificationReport,
            coverageReport: $result->coverageReport,
            manifest: $result->manifest,
            unresolvedReferences: $result->unresolvedReferences,
            sourceAnalysisTruncated: $result->truncated || $result->coverageReport->truncated,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\FileCoverageRecord;
use App\MosaicCode\Graph\GraphCoverageConsistencyChecker;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphScopeValidator;
use App\MosaicCode\Graph\GraphValidator;
use App\MosaicCode\Graph\ManifestFileEntry;
use App\MosaicCode\Graph\RelationCoverageRecord;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureNode;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\TargetScopeStatus;

/** @internal Validates the references needed by Atlas before a public result can use them. */
final class AtlasReferenceValidation
{
    public static function targetIsCurrent(DiagnosisTarget $target, SnapshotId $snapshot): bool
    {
        return $target->snapshot->equals($snapshot)
            && ($target->structureRef === null || $target->structureRef->snapshot->equals($snapshot))
            && ($target->focusLocation === null || $target->focusLocation->snapshot->equals($snapshot));
    }

    public static function currentNode(GraphResult $graph, string $nodeId): ?StructureNode
    {
        $match = null;
        foreach ($graph->nodes as $node) {
            if ($node->reference->nodeId !== $nodeId) {
                continue;
            }
            if ($match !== null || ! $node->reference->snapshot->equals($graph->snapshot)
                || ($node->source !== null && ! $node->source->snapshot->equals($graph->snapshot))) {
                return null;
            }
            $match = $node;
        }

        return $match;
    }

    public static function contains(SourceRange $outer, SourceRange $inner): bool
    {
        return $outer->snapshot->equals($inner->snapshot) && $outer->path === $inner->path
            && $inner->startLine >= $outer->startLine && $inner->endLine <= $outer->endLine
            && ($outer->contentSha256 === null || $inner->contentSha256 === null
                || hash_equals($outer->contentSha256, $inner->contentSha256));
    }

    public static function graphReferencesAreValid(GraphResult $graph): bool
    {
        return (new GraphValidator)->validate($graph) === [];
    }

    /** @return array<string, RelationCoverageRecord>|null */
    public static function relationCoverage(SnapshotId $snapshot, CoverageReport $coverage, ?GraphResult $graph): ?array
    {
        $check = GraphCoverageConsistencyChecker::check(
            $graph ?? new GraphResult($snapshot, [], []),
            $coverage,
            $snapshot,
            'Atlas subject',
            true,
        );

        if ($check['referenceViolations'] !== [] || $check['coverageViolations'] !== []) {
            return null;
        }

        return $check['relationCoverageByName'];
    }

    public static function coverageMatchesRequest(AtlasDiagnosisRequest $request): bool
    {
        $coverage = $request->coverageReport;
        if ($coverage === null) {
            return true;
        }
        $report = $request->verificationReport;
        if ($report === null && $request->manifest !== null) {
            $report = (new GraphScopeValidator)->validate($request->graph, $request->manifest, $coverage);
        }

        return $report === null || ($report->subject->matchesGraph($request->graph)
            && $report->subject->matchesCoverage($coverage)
            && ($request->manifest === null || $report->subject->matchesManifest($request->manifest))
            && $report->referenceIntegrityPassed && $report->scopeAndRangeViolations === []
            && $report->coverageViolations === []);
    }

    public static function locationMatchesGraphFiles(SourceRange $location, GraphResult $graph): bool
    {
        if (! $location->snapshot->equals($graph->snapshot)) {
            return false;
        }
        foreach ($graph->nodes as $node) {
            if ($node->type === StructureType::File && $node->source?->path === $location->path
                && ! self::contains($node->source, $location)) {
                return false;
            }
        }

        return true;
    }

    public static function hasCurrentFocus(DiagnosisTarget $target, SnapshotId $snapshot, ?AnalysisTargetManifest $manifest): bool
    {
        $focus = $target->focusLocation;
        if ($focus?->contentSha256 === null || $manifest === null || ! $manifest->snapshot->equals($snapshot)
            || ! self::targetIsCurrent($target, $snapshot)) {
            return false;
        }

        $entries = array_filter($manifest->files, static fn (ManifestFileEntry $file): bool => $file->logicalPath === $focus->path);
        if (count($entries) !== 1) {
            return false;
        }
        $file = reset($entries);

        return $file->snapshot->equals($snapshot) && $file->scopeStatus === TargetScopeStatus::InScope
            && self::locationAgreesWithFile($focus, $file);
    }

    /**
     * Mirrors the integrity checks on known file content before Atlas uses SDA's applicability stage.
     * Location-less evidence and references to external files absent from the source inventory remain eligible
     * for their own applicability checks.
     */
    public static function evidenceLocationAgrees(
        SourceRange $location,
        SnapshotId $snapshot,
        ?AnalysisTargetManifest $manifest,
        ?CoverageReport $coverage,
    ): bool {
        if (! $location->snapshot->equals($snapshot)
            || ($manifest !== null && ! $manifest->snapshot->equals($snapshot))
            || ($coverage !== null && ! $coverage->snapshot->equals($snapshot))) {
            return false;
        }

        foreach ($manifest->files ?? [] as $file) {
            if ($file->logicalPath === $location->path && ! self::locationAgreesWithFile($location, $file)) {
                return false;
            }
        }
        foreach ($coverage->fileRecords ?? [] as $file) {
            if ($file->logicalPath === $location->path && ! self::locationAgreesWithFile($location, $file)) {
                return false;
            }
        }

        return true;
    }

    private static function locationAgreesWithFile(SourceRange $location, ManifestFileEntry|FileCoverageRecord $file): bool
    {
        return $location->snapshot->equals($file->snapshot)
            && ($location->contentSha256 === null || hash_equals($file->contentSha256, $location->contentSha256))
            && (! $file instanceof ManifestFileEntry || $location->endLine <= $file->lineCount);
    }
}

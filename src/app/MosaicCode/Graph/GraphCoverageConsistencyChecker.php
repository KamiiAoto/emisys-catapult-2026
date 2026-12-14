<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

/**
 * Shared manifest-independent internal consistency checks between GraphResult and CoverageReport (G1-P02-B-F2).
 *
 * Used by both GraphVerificationReport::verify() and FixtureComparisonResult::compare() so that
 * manifest-independent rules cannot drift between direct fixture comparison and full scope validation.
 *
 * @internal
 */
final class GraphCoverageConsistencyChecker
{
    /**
     * @return array{
     *     referenceViolations: list<GraphDiagnostic>,
     *     coverageViolations: list<GraphDiagnostic>,
     *     fileCoverageByPath: array<string, FileCoverageRecord>,
     *     relationCoverageByName: array<string, RelationCoverageRecord>,
     *     hasFailedFile: bool,
     *     hasIncompleteFile: bool,
     *     hasFailedRelation: bool,
     *     hasIncompleteRelation: bool,
     *     parsedFileCount: int,
     * }
     */
    public static function check(
        GraphResult $graph,
        CoverageReport $coverageReport,
        SnapshotId $recordExpectedSnapshot,
        string $recordSnapshotOwnerLabel,
        bool $checkSourceRangeHashAgainstCoverage,
    ): array {
        // 1. Level A: Internal graph reference integrity via GraphValidator.
        $referenceViolations = [];
        foreach ((new GraphValidator)->validate($graph) as $raw) {
            $referenceViolations[] = new GraphDiagnostic(
                $raw['code'],
                $raw['path'],
                "Graph reference violation '{$raw['code']}' at '{$raw['path']}'.",
            );
        }

        // 2. CoverageReport snapshot and per-file / per-relation internal consistency.
        $coverageViolations = [];

        if (! $graph->snapshot->equals($coverageReport->snapshot)) {
            $coverageViolations[] = new GraphDiagnostic(
                'coverage_snapshot_mismatch',
                'coverage.snapshot',
                'CoverageReport snapshot does not match GraphResult snapshot.',
            );
        }

        /** @var array<string, FileCoverageRecord> $fileCoverageByPath */
        $fileCoverageByPath = [];
        $hasFailedFile = false;
        $hasIncompleteFile = false;
        $parsedFileCount = 0;

        foreach ($coverageReport->fileRecords as $index => $record) {
            $recPath = "coverage.fileRecords.$index";

            if (! $recordExpectedSnapshot->equals($record->snapshot)) {
                $coverageViolations[] = new GraphDiagnostic(
                    'coverage_file_snapshot_mismatch',
                    "$recPath.snapshot",
                    "FileCoverageRecord snapshot does not match {$recordSnapshotOwnerLabel} snapshot for '{$record->logicalPath}'.",
                );
            }

            $exactKey = 'p:'.$record->logicalPath;
            if (isset($fileCoverageByPath[$exactKey])) {
                $coverageViolations[] = new GraphDiagnostic(
                    'duplicate_file_coverage_record',
                    "$recPath.logicalPath",
                    "Duplicate FileCoverageRecord for '{$record->logicalPath}'.",
                );

                continue;
            }
            $fileCoverageByPath[$exactKey] = $record;

            if ($record->status === FileAnalysisStatus::Parsed) {
                $parsedFileCount++;
            } elseif ($record->status === FileAnalysisStatus::Failed) {
                $hasFailedFile = true;
                if ($coverageReport->claimedStatus === CoverageClaim::CompleteForDeclaredScope) {
                    $coverageViolations[] = new GraphDiagnostic(
                        'incomplete_file_coverage_for_complete_claim',
                        "$recPath.status",
                        "File '{$record->logicalPath}' failed analysis, contradicting CompleteForDeclaredScope claim.",
                    );
                }
            } elseif ($record->status === FileAnalysisStatus::Unanalyzed || $record->status === FileAnalysisStatus::Unsupported) {
                $hasIncompleteFile = true;
                if ($coverageReport->claimedStatus === CoverageClaim::CompleteForDeclaredScope) {
                    $coverageViolations[] = new GraphDiagnostic(
                        'incomplete_file_coverage_for_complete_claim',
                        "$recPath.status",
                        "File '{$record->logicalPath}' has status '{$record->status->value}', contradicting CompleteForDeclaredScope claim.",
                    );
                }
            }
        }

        // 3. Graph SourceRange vs explicitly recorded FileCoverageRecord consistency.
        foreach ($graph->nodes as $index => $node) {
            if ($node->source === null) {
                continue;
            }
            $exactKey = 'p:'.$node->source->path;
            if (! isset($fileCoverageByPath[$exactKey])) {
                continue;
            }

            $record = $fileCoverageByPath[$exactKey];
            if ($record->status !== FileAnalysisStatus::Parsed) {
                $coverageViolations[] = new GraphDiagnostic(
                    'graph_references_unparsed_file',
                    "nodes.$index.source",
                    "Node references '{$node->source->path}' whose coverage status is '{$record->status->value}'.",
                );
            }

            if (
                $checkSourceRangeHashAgainstCoverage
                && $node->source->contentSha256 !== null
                && ! hash_equals($record->contentSha256, $node->source->contentSha256)
            ) {
                $coverageViolations[] = new GraphDiagnostic(
                    'content_hash_mismatch',
                    "nodes.$index.source",
                    "SourceRange contentSha256 does not match FileCoverageRecord contentSha256 for '{$node->source->path}'.",
                );
            }
        }

        foreach ($graph->edges as $index => $edge) {
            if ($edge->site === null) {
                continue;
            }
            $exactKey = 'p:'.$edge->site->path;
            if (! isset($fileCoverageByPath[$exactKey])) {
                continue;
            }

            $record = $fileCoverageByPath[$exactKey];
            if ($record->status !== FileAnalysisStatus::Parsed) {
                $coverageViolations[] = new GraphDiagnostic(
                    'graph_references_unparsed_file',
                    "edges.$index.site",
                    "Edge site references '{$edge->site->path}' whose coverage status is '{$record->status->value}'.",
                );
            }

            if (
                $checkSourceRangeHashAgainstCoverage
                && $edge->site->contentSha256 !== null
                && ! hash_equals($record->contentSha256, $edge->site->contentSha256)
            ) {
                $coverageViolations[] = new GraphDiagnostic(
                    'content_hash_mismatch',
                    "edges.$index.site",
                    "SourceRange contentSha256 does not match FileCoverageRecord contentSha256 for '{$edge->site->path}'.",
                );
            }
        }

        // 4. Per-relation coverage internal consistency.
        /** @var array<string, RelationCoverageRecord> $relationCoverageByName */
        $relationCoverageByName = [];
        $hasFailedRelation = false;
        $hasIncompleteRelation = false;

        foreach ($coverageReport->relationRecords as $index => $record) {
            $recPath = "coverage.relationRecords.$index";
            $relName = $record->relationType->name;

            if (! $recordExpectedSnapshot->equals($record->snapshot)) {
                $coverageViolations[] = new GraphDiagnostic(
                    'coverage_relation_snapshot_mismatch',
                    "$recPath.snapshot",
                    "RelationCoverageRecord snapshot does not match {$recordSnapshotOwnerLabel} snapshot for '{$relName}'.",
                );
            }

            if (isset($relationCoverageByName[$relName])) {
                $coverageViolations[] = new GraphDiagnostic(
                    'duplicate_relation_coverage_record',
                    "$recPath.relationType",
                    "Duplicate RelationCoverageRecord for '{$relName}'.",
                );

                continue;
            }
            $relationCoverageByName[$relName] = $record;

            if (
                $record->status === RelationCoverageStatus::CoveredForDeclaredScope
                && ($record->unresolvedReferenceCount > 0 || $record->truncated)
            ) {
                $coverageViolations[] = new GraphDiagnostic(
                    'contradictory_relation_coverage_claim',
                    "$recPath.status",
                    "Relation '{$relName}' cannot be CoveredForDeclaredScope while unresolvedReferenceCount > 0 or truncated is true.",
                );
            }

            if ($record->status === RelationCoverageStatus::Failed) {
                $hasFailedRelation = true;
            } elseif ($record->status !== RelationCoverageStatus::CoveredForDeclaredScope) {
                $hasIncompleteRelation = true;
            }

            if (
                $coverageReport->claimedStatus === CoverageClaim::CompleteForDeclaredScope
                && $record->status !== RelationCoverageStatus::CoveredForDeclaredScope
            ) {
                $coverageViolations[] = new GraphDiagnostic(
                    'incomplete_relation_coverage_for_complete_claim',
                    "$recPath.status",
                    "Relation '{$relName}' has status '{$record->status->value}', contradicting CompleteForDeclaredScope claim.",
                );
            }
        }

        // 5. Top-level unresolved/truncated contradiction against CompleteForDeclaredScope.
        if (
            $coverageReport->claimedStatus === CoverageClaim::CompleteForDeclaredScope
            && ($coverageReport->unresolvedReferenceCount > 0 || $coverageReport->truncated)
        ) {
            $coverageViolations[] = new GraphDiagnostic(
                'unresolved_or_truncated_complete_claim',
                'coverage.claimedStatus',
                'Cannot certify CompleteForDeclaredScope while unresolvedReferenceCount > 0 or truncated is true.',
            );
        }

        return [
            'referenceViolations' => $referenceViolations,
            'coverageViolations' => $coverageViolations,
            'fileCoverageByPath' => $fileCoverageByPath,
            'relationCoverageByName' => $relationCoverageByName,
            'hasFailedFile' => $hasFailedFile,
            'hasIncompleteFile' => $hasIncompleteFile,
            'hasFailedRelation' => $hasFailedRelation,
            'hasIncompleteRelation' => $hasIncompleteRelation,
            'parsedFileCount' => $parsedFileCount,
        ];
    }
}

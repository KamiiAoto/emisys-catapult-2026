<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use InvalidArgumentException;

/**
 * Producer-submitted coverage report for a graph extraction run.
 *
 * Claims in this report are unverified inputs until reconciled by GraphScopeValidator
 * against both GraphResult and an independent AnalysisTargetManifest.
 */
final readonly class CoverageReport
{
    public SnapshotId $snapshot;

    public CoverageClaim $claimedStatus;

    /** @var list<FileCoverageRecord> */
    public array $fileRecords;

    /** @var list<RelationCoverageRecord> */
    public array $relationRecords;

    public int $unresolvedReferenceCount;

    public bool $truncated;

    /** @var list<string> */
    public array $diagnostics;

    /**
     * @param  list<FileCoverageRecord>  $fileRecords
     * @param  list<RelationCoverageRecord>  $relationRecords
     * @param  list<string>  $diagnostics
     */
    public function __construct(
        mixed $snapshot,
        mixed $claimedStatus,
        mixed $fileRecords,
        mixed $relationRecords,
        mixed $unresolvedReferenceCount = 0,
        mixed $truncated = false,
        mixed $diagnostics = [],
    ) {
        if (! $snapshot instanceof SnapshotId) {
            throw new InvalidArgumentException('snapshot must be an instance of SnapshotId.');
        }

        if (! $claimedStatus instanceof CoverageClaim) {
            throw new InvalidArgumentException('claimedStatus must be an instance of CoverageClaim.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($fileRecords) || ! array_is_list($fileRecords)) {
            throw new InvalidArgumentException('fileRecords must be a list of FileCoverageRecord instances.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($relationRecords) || ! array_is_list($relationRecords)) {
            throw new InvalidArgumentException('relationRecords must be a list of RelationCoverageRecord instances.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($diagnostics) || ! array_is_list($diagnostics)) {
            throw new InvalidArgumentException('diagnostics must be a list of non-blank strings.');
        }

        $files = [];
        foreach ($fileRecords as $record) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime element type guard for untyped/coercive callers despite PHPDoc)
            if (! $record instanceof FileCoverageRecord) {
                throw new InvalidArgumentException('Each file coverage record must be a FileCoverageRecord.');
            }
            $files[] = $record;
        }

        $relations = [];
        foreach ($relationRecords as $record) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime element type guard for untyped/coercive callers despite PHPDoc)
            if (! $record instanceof RelationCoverageRecord) {
                throw new InvalidArgumentException('Each relation coverage record must be a RelationCoverageRecord.');
            }
            $relations[] = $record;
        }

        $diagList = [];
        foreach ($diagnostics as $index => $entry) {
            $diagList[] = GraphInput::nonBlankString($entry, "diagnostics.$index");
        }

        $this->snapshot = $snapshot;
        $this->claimedStatus = $claimedStatus;
        $this->fileRecords = $files;
        $this->relationRecords = $relations;
        $this->unresolvedReferenceCount = GraphInput::nonNegativeInt($unresolvedReferenceCount, 'unresolvedReferenceCount');
        $this->truncated = GraphInput::strictBool($truncated, 'truncated');
        $this->diagnostics = $diagList;
    }
}

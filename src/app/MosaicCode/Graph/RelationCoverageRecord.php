<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use InvalidArgumentException;

/**
 * Per-relation-type analysis coverage record submitted for validation.
 */
final readonly class RelationCoverageRecord
{
    public SnapshotId $snapshot;

    public RelationType $relationType;

    public RelationCoverageStatus $status;

    public int $unresolvedReferenceCount;

    public bool $truncated;

    public function __construct(
        mixed $snapshot,
        mixed $relationType,
        mixed $status,
        mixed $unresolvedReferenceCount = 0,
        mixed $truncated = false,
    ) {
        if (! $snapshot instanceof SnapshotId) {
            throw new InvalidArgumentException('snapshot must be an instance of SnapshotId.');
        }

        if (! $relationType instanceof RelationType) {
            throw new InvalidArgumentException('relationType must be an instance of RelationType.');
        }

        if (! $status instanceof RelationCoverageStatus) {
            throw new InvalidArgumentException('status must be an instance of RelationCoverageStatus.');
        }

        $this->snapshot = $snapshot;
        $this->relationType = $relationType;
        $this->status = $status;
        $this->unresolvedReferenceCount = GraphInput::nonNegativeInt($unresolvedReferenceCount, 'unresolvedReferenceCount');
        $this->truncated = GraphInput::strictBool($truncated, 'truncated');
    }
}

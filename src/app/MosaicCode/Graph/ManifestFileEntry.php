<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use InvalidArgumentException;

/**
 * Fixed source-file declaration in an AnalysisTargetManifest (G1-P02-B).
 *
 * Pre-agreement internal DTO for synthetic fixtures (not a finalized DB/API/ingestion schema).
 * `contentSha256` is always computed over raw unmodified source bytes (no EOL/BOM normalization).
 */
final readonly class ManifestFileEntry
{
    public SnapshotId $snapshot;

    public string $logicalPath;

    public string $contentSha256;

    public int $lineCount;

    public TargetScopeStatus $scopeStatus;

    public ?string $exclusionReason;

    public PathIdentityStatus $pathIdentityStatus;

    public function __construct(
        mixed $snapshot,
        mixed $logicalPath,
        mixed $contentSha256,
        mixed $lineCount,
        mixed $scopeStatus = TargetScopeStatus::InScope,
        mixed $exclusionReason = null,
        mixed $pathIdentityStatus = PathIdentityStatus::LogicalFixtureOnly,
    ) {
        if (! $snapshot instanceof SnapshotId) {
            throw new InvalidArgumentException('snapshot must be an instance of SnapshotId.');
        }

        if (! $scopeStatus instanceof TargetScopeStatus) {
            throw new InvalidArgumentException('scopeStatus must be an instance of TargetScopeStatus.');
        }

        if (! $pathIdentityStatus instanceof PathIdentityStatus) {
            throw new InvalidArgumentException('pathIdentityStatus must be an instance of PathIdentityStatus.');
        }

        $this->snapshot = $snapshot;
        $this->logicalPath = GraphInput::relativePath($logicalPath, 'logicalPath');
        $this->contentSha256 = GraphInput::sha256Hex($contentSha256, 'contentSha256');
        $this->lineCount = GraphInput::nonNegativeInt($lineCount, 'lineCount');
        $this->scopeStatus = $scopeStatus;
        $this->pathIdentityStatus = $pathIdentityStatus;

        if ($scopeStatus === TargetScopeStatus::ExcludedOutOfScope) {
            $this->exclusionReason = GraphInput::nonBlankString($exclusionReason, 'exclusionReason');
        } else {
            if ($exclusionReason !== null) {
                throw new InvalidArgumentException('exclusionReason must be null when scopeStatus is InScope.');
            }
            $this->exclusionReason = null;
        }
    }

    /**
     * Build a manifest entry directly from raw source bytes without mutating or normalizing them.
     *
     * Hashing is performed strictly over `$rawBytes` as-is; lineCount follows GraphInput::countLines().
     */
    public static function fromRawContent(
        mixed $snapshot,
        mixed $logicalPath,
        mixed $rawBytes,
        mixed $scopeStatus = TargetScopeStatus::InScope,
        mixed $exclusionReason = null,
        mixed $pathIdentityStatus = PathIdentityStatus::LogicalFixtureOnly,
    ): self {
        if (! is_string($rawBytes)) {
            throw new InvalidArgumentException('rawBytes must be a string.');
        }

        return new self(
            snapshot: $snapshot,
            logicalPath: $logicalPath,
            contentSha256: hash('sha256', $rawBytes),
            lineCount: GraphInput::countLines($rawBytes),
            scopeStatus: $scopeStatus,
            exclusionReason: $exclusionReason,
            pathIdentityStatus: $pathIdentityStatus,
        );
    }
}

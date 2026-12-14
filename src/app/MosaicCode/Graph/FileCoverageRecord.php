<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use InvalidArgumentException;

/**
 * Per-file analysis coverage record submitted for validation against AnalysisTargetManifest.
 */
final readonly class FileCoverageRecord
{
    public SnapshotId $snapshot;

    public string $logicalPath;

    public string $contentSha256;

    public FileAnalysisStatus $status;

    public ?string $diagnosticReason;

    public function __construct(
        mixed $snapshot,
        mixed $logicalPath,
        mixed $contentSha256,
        mixed $status,
        mixed $diagnosticReason = null,
    ) {
        if (! $snapshot instanceof SnapshotId) {
            throw new InvalidArgumentException('snapshot must be an instance of SnapshotId.');
        }

        if (! $status instanceof FileAnalysisStatus) {
            throw new InvalidArgumentException('status must be an instance of FileAnalysisStatus.');
        }

        $this->snapshot = $snapshot;
        $this->logicalPath = GraphInput::relativePath($logicalPath, 'logicalPath');
        $this->contentSha256 = GraphInput::sha256Hex($contentSha256, 'contentSha256');
        $this->status = $status;

        if ($status === FileAnalysisStatus::Parsed) {
            $this->diagnosticReason = $diagnosticReason === null
                ? null
                : GraphInput::nonBlankString($diagnosticReason, 'diagnosticReason');
        } else {
            $this->diagnosticReason = GraphInput::nonBlankString($diagnosticReason, 'diagnosticReason');
        }
    }
}

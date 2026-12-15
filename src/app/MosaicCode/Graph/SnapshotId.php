<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

final readonly class SnapshotId
{
    public string $projectId;

    public string $importId;

    public string $runId;

    public string $revision;

    public string $rootPath;

    /**
     * The revision is an opaque source-version identifier. For Git fixtures it can be a commit SHA.
     * The root path is relative to the revision root, with "." denoting the whole tree.
     */
    public function __construct(
        mixed $projectId,
        mixed $importId,
        mixed $runId,
        mixed $revision,
        mixed $rootPath,
    ) {
        $this->projectId = GraphInput::nonBlankString($projectId, 'projectId');
        $this->importId = GraphInput::nonBlankString($importId, 'importId');
        $this->runId = GraphInput::nonBlankString($runId, 'runId');
        $this->revision = GraphInput::nonBlankString($revision, 'revision');
        $this->rootPath = $rootPath === '.' ? '.' : GraphInput::relativePath($rootPath, 'rootPath');
    }

    public function equals(self $other): bool
    {
        return $this->projectId === $other->projectId
            && $this->importId === $other->importId
            && $this->runId === $other->runId
            && $this->revision === $other->revision
            && $this->rootPath === $other->rootPath;
    }
}

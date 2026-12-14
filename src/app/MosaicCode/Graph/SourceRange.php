<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use InvalidArgumentException;

final readonly class SourceRange
{
    public string $path;

    public int $startLine;

    public int $endLine;

    public ?string $contentSha256;

    /**
     * Path relative to the snapshot root, with one-based, inclusive line numbers.
     * Optional contentSha256 binds this range to the exact raw-byte SHA-256 of the source file.
     */
    public function __construct(
        public SnapshotId $snapshot,
        mixed $path,
        mixed $startLine,
        mixed $endLine,
        mixed $contentSha256 = null,
    ) {
        $this->path = GraphInput::relativePath($path, 'path');

        if (! is_int($startLine) || ! is_int($endLine) || $startLine < 1 || $endLine < $startLine) {
            throw new InvalidArgumentException('A source range must have positive integer lines in ascending order.');
        }

        $this->startLine = $startLine;
        $this->endLine = $endLine;
        $this->contentSha256 = $contentSha256 === null
            ? null
            : GraphInput::sha256Hex($contentSha256, 'contentSha256');
    }
}

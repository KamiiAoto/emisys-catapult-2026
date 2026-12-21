<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Extractor;

use InvalidArgumentException;

/**
 * Safety bounds for static PHP structure extraction (G0 Section 2.5 #3).
 *
 * Reaching any bound marks the extraction as `truncated = true` with an explicit
 * diagnostic rather than silently omitting files, nodes, or edges.
 */
final readonly class ExtractionLimits
{
    public function __construct(
        public int $maxFiles = 500,
        public int $maxTotalBytes = 10_485_760,
        public int $maxNodes = 10_000,
        public int $maxEdges = 50_000,
        public int $maxMilliseconds = 30000,
        private ?int $startedAt = null,
    ) {
        if ($maxMilliseconds < 1) {
            throw new InvalidArgumentException('maxMilliseconds must be positive.');
        }

        if ($this->maxFiles < 1) {
            throw new InvalidArgumentException('maxFiles must be at least 1.');
        }

        if ($this->maxTotalBytes < 1) {
            throw new InvalidArgumentException('maxTotalBytes must be at least 1.');
        }

        if ($this->maxNodes < 1) {
            throw new InvalidArgumentException('maxNodes must be at least 1.');
        }

        if ($this->maxEdges < 1) {
            throw new InvalidArgumentException('maxEdges must be at least 1.');
        }
    }

    public function start(): self
    {
        return new self($this->maxFiles, $this->maxTotalBytes, $this->maxNodes, $this->maxEdges, $this->maxMilliseconds, hrtime(true));
    }

    public function checkpoint(): void
    {
        if ($this->startedAt !== null && (hrtime(true) - $this->startedAt) / 1_000_000 >= $this->maxMilliseconds) {
            throw new ExtractionTimeout('extraction_time_limit');
        }
    }
}

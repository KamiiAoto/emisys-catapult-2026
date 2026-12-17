<?php

declare(strict_types=1);

namespace App\MosaicCode\Verification;

use InvalidArgumentException;

/**
 * Configurable limits for the provisional G7-I01-PREP G3 test profile.
 *
 * Defaults match the provisional fixture profile in G7-I01-PREP and are kept
 * configurable so formal contract agreements can override them without rewriting
 * the validator.
 */
final readonly class CandidateVerificationLimits
{
    public function __construct(
        public int $maxRawBytes = 65536,
        public int $maxDepth = 32,
        public int $maxCandidates = 20,
        public int $maxDescriptionLength = 1000,
        public int $maxFilePathLength = 1024,
        public int $maxQuoteLength = 4096,
        public int $maxNodeRefs = 20,
        public int $maxKariRefs = 20,
    ) {
        if (
            $this->maxRawBytes < 1
            || $this->maxDepth < 1
            || $this->maxCandidates < 0
            || $this->maxDescriptionLength < 1
            || $this->maxFilePathLength < 1
            || $this->maxQuoteLength < 1
            || $this->maxNodeRefs < 0
            || $this->maxKariRefs < 0
        ) {
            throw new InvalidArgumentException('CandidateVerificationLimits values must be valid non-negative/positive integers.');
        }
    }
}

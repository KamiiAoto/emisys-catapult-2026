<?php

declare(strict_types=1);

namespace App\MosaicCode\Verification;

/**
 * Single machine-verifiable violation recorded during G7 G3 candidate verification.
 */
final readonly class CandidateVerificationViolation
{
    public function __construct(
        public string $code,
        public CandidateVerificationCategory $category,
        public string $path,
        public string $message,
    ) {}
}

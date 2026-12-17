<?php

declare(strict_types=1);

namespace App\MosaicCode\Verification;

/**
 * A single structurally and referentially verified G3 candidate under the
 * provisional G7-I01-PREP test profile.
 *
 * Always represents an unapproved candidate, never a confirmed specification
 * or an approved KARI record.
 */
final readonly class VerifiedG3Candidate
{
    public bool $isCandidateOnly;

    public bool $confirmedFact;

    /**
     * @param  list<string>  $nodeIds
     * @param  list<string>  $kariCodes
     */
    public function __construct(
        public string $description,
        public string $file,
        public int $startLine,
        public int $endLine,
        public string $quote,
        public array $nodeIds,
        public array $kariCodes,
        public bool $overlapsExistingMarker,
    ) {
        $this->isCandidateOnly = true;
        $this->confirmedFact = false;
    }
}

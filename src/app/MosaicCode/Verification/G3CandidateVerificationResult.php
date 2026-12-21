<?php

declare(strict_types=1);

namespace App\MosaicCode\Verification;

use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\VerificationSubjectBinding;

/**
 * Immutable result of G7 mechanical verification for a provisional-profile G3 candidate payload.
 *
 * Explicitly separates mechanical structural/referential checks from business correctness,
 * semantic validity, and human approval (all of which remain `false`).
 */
final readonly class G3CandidateVerificationResult
{
    public bool $isCandidateOnly;

    public bool $semanticValidityProven;

    public bool $businessCorrectnessProven;

    public bool $approvalGranted;

    /**
     * @param  list<VerifiedG3Candidate>  $candidates
     * @param  list<CandidateVerificationViolation>  $violations
     * @param  array<string, bool>  $dimensionChecks
     */
    public function __construct(
        public CandidateVerificationOutcome $outcome,
        public SnapshotId $snapshot,
        public VerificationSubjectBinding $graphSubjectBinding,
        public string $contextBinding,
        public array $candidates,
        public array $violations,
        public array $dimensionChecks,
    ) {
        $this->isCandidateOnly = true;
        $this->semanticValidityProven = false;
        $this->businessCorrectnessProven = false;
        $this->approvalGranted = false;
    }

    public function passed(): bool
    {
        return $this->outcome !== CandidateVerificationOutcome::Rejected && $this->violations === [];
    }

    /**
     * Returns the oracle-aligned classification string:
     * `'candidate'`, `'review_existing_overlap'`, or the primary violation reason code.
     */
    public function classification(): string
    {
        if ($this->violations !== []) {
            return $this->violations[0]->code;
        }

        return $this->outcome->value;
    }

    /**
     * @return list<string>
     */
    public function violationCodes(): array
    {
        return array_map(
            static fn (CandidateVerificationViolation $v): string => $v->code,
            $this->violations,
        );
    }
}

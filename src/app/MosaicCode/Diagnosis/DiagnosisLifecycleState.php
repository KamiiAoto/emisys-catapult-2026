<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

use App\MosaicCode\Graph\GraphInput;

/**
 * Independent placeholder/resolution lifecycle observations (G3-P01 / Section 10).
 *
 * Every state is tracked independently so that marker removal, answer receipt, code change,
 * or constant/method extraction can NEVER silently imply resolution.
 */
final readonly class DiagnosisLifecycleState
{
    public bool $placeholderCandidatePresent;

    public bool $markerPresent;

    public bool $markerRemovedSincePriorSnapshot;

    public bool $questionCreated;

    public bool $answerReceived;

    public bool $codeChanged;

    public bool $fixVerified;

    public bool $explicitResolutionCriteriaMet;

    public function __construct(
        mixed $placeholderCandidatePresent = false,
        mixed $markerPresent = false,
        mixed $markerRemovedSincePriorSnapshot = false,
        mixed $questionCreated = false,
        mixed $answerReceived = false,
        mixed $codeChanged = false,
        mixed $fixVerified = false,
        mixed $explicitResolutionCriteriaMet = false,
    ) {
        $this->placeholderCandidatePresent = GraphInput::strictBool($placeholderCandidatePresent, 'placeholderCandidatePresent');
        $this->markerPresent = GraphInput::strictBool($markerPresent, 'markerPresent');
        $this->markerRemovedSincePriorSnapshot = GraphInput::strictBool($markerRemovedSincePriorSnapshot, 'markerRemovedSincePriorSnapshot');
        $this->questionCreated = GraphInput::strictBool($questionCreated, 'questionCreated');
        $this->answerReceived = GraphInput::strictBool($answerReceived, 'answerReceived');
        $this->codeChanged = GraphInput::strictBool($codeChanged, 'codeChanged');
        $this->fixVerified = GraphInput::strictBool($fixVerified, 'fixVerified');
        $this->explicitResolutionCriteriaMet = GraphInput::strictBool($explicitResolutionCriteriaMet, 'explicitResolutionCriteriaMet');
    }

    /**
     * @return array<string, bool>
     */
    public function toArray(): array
    {
        return [
            'placeholder_candidate_present' => $this->placeholderCandidatePresent,
            'marker_present' => $this->markerPresent,
            'marker_removed_since_prior_snapshot' => $this->markerRemovedSincePriorSnapshot,
            'question_created' => $this->questionCreated,
            'answer_received' => $this->answerReceived,
            'code_changed' => $this->codeChanged,
            'fix_verified' => $this->fixVerified,
            'explicit_resolution_criteria_met' => $this->explicitResolutionCriteriaMet,
        ];
    }
}

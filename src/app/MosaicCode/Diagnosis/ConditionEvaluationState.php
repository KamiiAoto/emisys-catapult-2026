<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

/**
 * Four-valued epistemic condition evaluation state (G3-P01-F1 / Section 6.1).
 *
 * Strictly distinguishes:
 * - SAT: backed by applicable supporting evidence
 * - UNSAT: backed by applicable contradicting/refuting evidence
 * - UNKNOWN: insufficient applicable evidence (absence of evidence is NEVER UNSAT)
 * - CONFLICT: opposing applicable evidence on the same condition, or polarity contradiction
 */
enum ConditionEvaluationState: string
{
    case Satisfied = 'SAT';
    case Unsatisfied = 'UNSAT';
    case Unknown = 'UNKNOWN';
    case Conflict = 'CONFLICT';
}

<?php

declare(strict_types=1);

namespace App\MosaicCode\Verification;

/**
 * Explicit verification dimensions required by G7-I01-INTEGRATION.
 */
enum CandidateVerificationCategory: string
{
    case ContextBinding = 'context_binding';
    case StructureAndType = 'structure_and_type';
    case SourceEvidence = 'source_evidence';
    case NodeReference = 'node_reference';
    case KariReference = 'kari_reference';
    case CandidateBoundary = 'candidate_boundary';
}

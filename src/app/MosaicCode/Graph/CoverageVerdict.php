<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

/**
 * Validator-computed verdict for declared-scope coverage (Level B).
 *
 * Even `DeclaredScopeCovered` means ONLY that internal reference integrity (Level A)
 * and declared-scope coverage records (Level B) are consistent; it NEVER proves
 * real-code extraction completeness (Level C).
 */
enum CoverageVerdict: string
{
    case Unestablished = 'unestablished';
    case DeclaredScopeCovered = 'declared_scope_covered';
    case Partial = 'partial';
    case Failed = 'failed';
}

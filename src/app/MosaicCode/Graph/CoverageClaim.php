<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

/**
 * Producer-supplied coverage claim submitted for independent validation.
 *
 * A claim alone never establishes declared-scope coverage or real-code completeness.
 */
enum CoverageClaim: string
{
    case Unestablished = 'unestablished';
    case CompleteForDeclaredScope = 'complete_for_declared_scope';
    case Partial = 'partial';
    case Failed = 'failed';
}

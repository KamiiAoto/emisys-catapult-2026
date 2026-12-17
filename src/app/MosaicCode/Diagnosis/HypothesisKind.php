<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

/**
 * Exemplary interpretation categories for an observed code structure (G3-P01 / Section 7).
 *
 * These hypotheses are illustrative and NEVER exhaustive under open-world semantics.
 */
enum HypothesisKind: string
{
    case ConfirmedFixedValue = 'confirmed_fixed_value';
    case PlaceholderValueOnly = 'placeholder_value_only';
    case PlaceholderLogic = 'placeholder_logic';
    case ExternalDelegation = 'external_delegation';
    case ImplementationBug = 'implementation_bug';
    case OtherUnidentified = 'other_unidentified';
}

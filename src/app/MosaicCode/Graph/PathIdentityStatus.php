<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

/**
 * Distinction between logical fixture paths and physical file identity resolution (G1-P02-B).
 *
 * Logical paths in synthetic fixtures do not assert OS-level physical file uniqueness;
 * OS-dependent alias collisions (e.g., Demo.php vs demo.php vs Demo.php. on Windows)
 * must not be silently resolved by lowercasing or stripping trailing characters.
 */
enum PathIdentityStatus: string
{
    case LogicalFixtureOnly = 'logical_fixture_only';
    case ResolvedUnique = 'resolved_unique';
    case Indeterminate = 'indeterminate';
}

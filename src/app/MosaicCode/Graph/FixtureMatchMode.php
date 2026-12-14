<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

/**
 * Explicit reconciliation mode for ExpectedGraphFixture comparisons (G1-P02-B-F1).
 *
 * - `Full`: requires exact agreement on structures, relations, and parsed file paths
 *   against an independently supplied AnalysisTargetManifest.
 * - `Partial`: verifies only that the declared subset of expectations holds; it NEVER
 *   establishes a full fixture match (`fullMatchEstablished` is always `false`).
 */
enum FixtureMatchMode: string
{
    case Full = 'full';
    case Partial = 'partial';
}

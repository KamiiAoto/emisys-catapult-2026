<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Traversal;

/**
 * Explicit exploration outcome distinguishing found results, observed-graph absence,
 * exploration-limit truncation, partial-source indeterminacy, and invalid inputs (G1-P03).
 */
enum TraversalOutcome: string
{
    case Found = 'found';
    case NotFoundInObservedGraph = 'not_found_in_observed_graph';
    case TruncatedByLimits = 'truncated_by_limits';
    case UndeterminedDueToPartialSource = 'undetermined_due_to_partial_source';
    case InvalidInput = 'invalid_input';
}

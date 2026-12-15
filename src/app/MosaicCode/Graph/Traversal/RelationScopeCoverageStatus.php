<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Traversal;

/**
 * Per-relation-type analysis coverage classification for a TraversalQuery's allowedRelationTypes (G1-P03-F1).
 *
 * Strictly separates overall DVB source coverage from whether each relation type requested
 * by a specific traversal query was actually declared, analyzed, and verified.
 */
enum RelationScopeCoverageStatus: string
{
    case CoveredForDeclaredScope = 'covered_for_declared_scope';
    case PartiallyAnalyzed = 'partially_analyzed';
    case Unanalyzed = 'unanalyzed';
    case OutOfDeclaredScope = 'out_of_declared_scope';
    case InsufficientEvidence = 'insufficient_evidence';
    case Contradictory = 'contradictory';
}

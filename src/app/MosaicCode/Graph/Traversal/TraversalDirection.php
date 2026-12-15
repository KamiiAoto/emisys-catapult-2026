<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Traversal;

/**
 * Explicit edge traversal direction.
 *
 * - Forward: follow `edge.source -> edge.target` (e.g. caller -> callee, parent -> child).
 * - Backward: follow `edge.target -> edge.source` (e.g. callee -> caller, child -> parent).
 *   Backward `CALLS` traversal is static caller-site evidence only and NEVER proves strict
 *   runtime causality or exhaustive change impact.
 * - Both: follow both outgoing and incoming edges while preserving each step's direction.
 */
enum TraversalDirection: string
{
    case Forward = 'forward';
    case Backward = 'backward';
    case Both = 'both';
}

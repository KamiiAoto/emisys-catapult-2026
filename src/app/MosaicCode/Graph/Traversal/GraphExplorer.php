<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Traversal;

use App\MosaicCode\Graph\Extractor\PhpGraphExtractionResult;
use App\MosaicCode\Graph\GraphValidator;

/**
 * Wayfarer-variant deterministic structural graph explorer facade (G1-P03-F1).
 *
 * Delegates directly to `TraversalResult::execute()` (mirroring `GraphScopeValidator` ->
 * `GraphVerificationReport::verify()`) so there is a single sealed verification and
 * exploration path with no public raw-result construction bypass.
 */
final class GraphExplorer
{
    private readonly GraphValidator $graphValidator;

    public function __construct(?GraphValidator $graphValidator = null)
    {
        $this->graphValidator = $graphValidator ?? new GraphValidator;
    }

    public function exploreExtractionResult(PhpGraphExtractionResult $extractionResult, TraversalQuery $query): TraversalResult
    {
        return TraversalResult::executeOnExtractionResult($extractionResult, $query, $this->graphValidator);
    }

    public function explore(mixed $input, mixed $query): TraversalResult
    {
        return TraversalResult::execute($input, $query, $this->graphValidator);
    }
}

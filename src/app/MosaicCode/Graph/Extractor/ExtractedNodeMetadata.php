<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Extractor;

use App\MosaicCode\Graph\GraphInput;

/**
 * Human-readable metadata paired with a StructureNode by nodeId without altering
 * the audited core StructureNode DTO.
 */
final readonly class ExtractedNodeMetadata
{
    public string $nodeId;

    public string $qualifiedName;

    public function __construct(
        string $nodeId,
        string $qualifiedName,
    ) {
        $this->nodeId = GraphInput::nonBlankString($nodeId, 'nodeId');
        $this->qualifiedName = GraphInput::nonBlankString($qualifiedName, 'qualifiedName');
    }
}

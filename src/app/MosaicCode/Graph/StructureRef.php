<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

final readonly class StructureRef
{
    public string $nodeId;

    public function __construct(
        public SnapshotId $snapshot,
        mixed $nodeId,
    ) {
        $this->nodeId = GraphInput::nonBlankString($nodeId, 'nodeId');
    }
}

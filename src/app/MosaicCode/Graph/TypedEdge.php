<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

final readonly class TypedEdge
{
    public string $id;

    public function __construct(
        mixed $id,
        public StructureRef $source,
        public StructureRef $target,
        public RelationType $type,
        public ?SourceRange $site = null,
    ) {
        $this->id = GraphInput::nonBlankString($id, 'edge ID');
    }
}

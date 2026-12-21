<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

final readonly class StructureNode
{
    public function __construct(
        public StructureRef $reference,
        public StructureType $type,
        public ?SourceRange $source = null,
    ) {}
}

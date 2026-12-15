<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

enum StructureType
{
    case File;
    case ClassDefinition;
    case FunctionDefinition;
    case Method;
}

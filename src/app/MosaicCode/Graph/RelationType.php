<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

enum RelationType
{
    case Contains;
    case Calls;
}

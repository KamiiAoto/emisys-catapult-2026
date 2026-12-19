<?php

declare(strict_types=1);

namespace App\Support\Graph;

use InvalidArgumentException;

final class GraphInputException extends InvalidArgumentException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}

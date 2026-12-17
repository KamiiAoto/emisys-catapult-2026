<?php

declare(strict_types=1);

namespace App\MosaicCode\Verification;

use RuntimeException;

/**
 * Exception raised by StrictJsonDecoder with a machine-readable reason code.
 */
final class StrictJsonException extends RuntimeException
{
    public function __construct(
        public readonly string $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}

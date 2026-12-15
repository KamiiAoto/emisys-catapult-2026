<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Extractor;

use App\MosaicCode\Graph\GraphInput;
use InvalidArgumentException;

/**
 * Record of a call expression whose target could not be statically resolved within
 * the declared analysis scope (never fabricated into a speculative CALLS edge).
 */
final readonly class UnresolvedReference
{
    public string $path;

    public int $line;

    public string $expression;

    public string $reason;

    public function __construct(
        string $path,
        int $line,
        string $expression,
        string $reason,
    ) {
        $this->path = GraphInput::relativePath($path, 'path');

        if ($line < 1) {
            throw new InvalidArgumentException('line must be a positive integer.');
        }

        $this->line = $line;
        $this->expression = GraphInput::nonBlankString($expression, 'expression');
        $this->reason = GraphInput::nonBlankString($reason, 'reason');
    }

    /**
     * @return array{path: string, line: int, expression: string, reason: string}
     */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'line' => $this->line,
            'expression' => $this->expression,
            'reason' => $this->reason,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

/**
 * Structured diagnostic emitted during G1-P02-B scope, range, coverage, or fixture validation.
 */
final readonly class GraphDiagnostic
{
    public string $code;

    public string $path;

    public string $message;

    public function __construct(
        mixed $code,
        mixed $path,
        mixed $message,
    ) {
        $this->code = GraphInput::nonBlankString($code, 'code');
        $this->path = GraphInput::nonBlankString($path, 'path');
        $this->message = GraphInput::nonBlankString($message, 'message');
    }

    /**
     * @return array{code: string, path: string, message: string}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'path' => $this->path,
            'message' => $this->message,
        ];
    }
}

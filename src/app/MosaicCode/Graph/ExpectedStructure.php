<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use InvalidArgumentException;

/**
 * Independent expected structure node used in synthetic fixture comparison (G1-P02-B).
 */
final readonly class ExpectedStructure
{
    public string $nodeId;

    public StructureType $type;

    public ?string $logicalPath;

    public ?int $startLine;

    public ?int $endLine;

    public function __construct(
        mixed $nodeId,
        mixed $type,
        mixed $logicalPath = null,
        mixed $startLine = null,
        mixed $endLine = null,
    ) {
        if (! $type instanceof StructureType) {
            throw new InvalidArgumentException('type must be an instance of StructureType.');
        }

        $this->nodeId = GraphInput::nonBlankString($nodeId, 'nodeId');
        $this->type = $type;

        if ($logicalPath === null && $startLine === null && $endLine === null) {
            $this->logicalPath = null;
            $this->startLine = null;
            $this->endLine = null;

            return;
        }

        $this->logicalPath = GraphInput::relativePath($logicalPath, 'logicalPath');
        if (! is_int($startLine) || ! is_int($endLine) || $startLine < 1 || $endLine < $startLine) {
            throw new InvalidArgumentException('Expected structure lines must be positive integers in ascending order when a path is given.');
        }

        $this->startLine = $startLine;
        $this->endLine = $endLine;
    }

    public function signature(): string
    {
        return self::encodeKey(
            $this->nodeId,
            $this->type,
            $this->logicalPath,
            $this->startLine,
            $this->endLine,
        );
    }

    public static function signatureForNode(StructureNode $node): string
    {
        return self::encodeKey(
            $node->reference->nodeId,
            $node->type,
            $node->source?->path,
            $node->source?->startLine,
            $node->source?->endLine,
        );
    }

    private static function encodeKey(
        string $nodeId,
        StructureType $type,
        ?string $logicalPath,
        ?int $startLine,
        ?int $endLine,
    ): string {
        return json_encode([
            'kind' => 'structure_comparison_key_v1',
            'nodeId' => bin2hex($nodeId),
            'type' => $type->name,
            'logicalPath' => $logicalPath !== null ? bin2hex($logicalPath) : null,
            'startLine' => $startLine,
            'endLine' => $endLine,
        ], JSON_THROW_ON_ERROR);
    }
}

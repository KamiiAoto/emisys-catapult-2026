<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use InvalidArgumentException;

/**
 * Independent expected typed relation used in synthetic fixture comparison (G1-P02-B).
 */
final readonly class ExpectedRelation
{
    public string $sourceNodeId;

    public string $targetNodeId;

    public RelationType $type;

    public ?string $sitePath;

    public ?int $siteStartLine;

    public ?int $siteEndLine;

    public function __construct(
        mixed $sourceNodeId,
        mixed $targetNodeId,
        mixed $type,
        mixed $sitePath = null,
        mixed $siteStartLine = null,
        mixed $siteEndLine = null,
    ) {
        if (! $type instanceof RelationType) {
            throw new InvalidArgumentException('type must be an instance of RelationType.');
        }

        $this->sourceNodeId = GraphInput::nonBlankString($sourceNodeId, 'sourceNodeId');
        $this->targetNodeId = GraphInput::nonBlankString($targetNodeId, 'targetNodeId');
        $this->type = $type;

        if ($sitePath === null && $siteStartLine === null && $siteEndLine === null) {
            $this->sitePath = null;
            $this->siteStartLine = null;
            $this->siteEndLine = null;

            return;
        }

        $this->sitePath = GraphInput::relativePath($sitePath, 'sitePath');
        if (! is_int($siteStartLine) || ! is_int($siteEndLine) || $siteStartLine < 1 || $siteEndLine < $siteStartLine) {
            throw new InvalidArgumentException('Expected relation site lines must be positive integers in ascending order when a sitePath is given.');
        }

        $this->siteStartLine = $siteStartLine;
        $this->siteEndLine = $siteEndLine;
    }

    public function signature(): string
    {
        return self::encodeKey(
            $this->sourceNodeId,
            $this->targetNodeId,
            $this->type,
            $this->sitePath,
            $this->siteStartLine,
            $this->siteEndLine,
        );
    }

    public static function signatureForEdge(TypedEdge $edge): string
    {
        return self::encodeKey(
            $edge->source->nodeId,
            $edge->target->nodeId,
            $edge->type,
            $edge->site?->path,
            $edge->site?->startLine,
            $edge->site?->endLine,
        );
    }

    private static function encodeKey(
        string $sourceNodeId,
        string $targetNodeId,
        RelationType $type,
        ?string $sitePath,
        ?int $siteStartLine,
        ?int $siteEndLine,
    ): string {
        return json_encode([
            'kind' => 'relation_comparison_key_v1',
            'sourceNodeId' => bin2hex($sourceNodeId),
            'targetNodeId' => bin2hex($targetNodeId),
            'type' => $type->name,
            'sitePath' => $sitePath !== null ? bin2hex($sitePath) : null,
            'siteStartLine' => $siteStartLine,
            'siteEndLine' => $siteEndLine,
        ], JSON_THROW_ON_ERROR);
    }
}

<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Traversal;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureRef;
use InvalidArgumentException;

/**
 * Single edge transition recorded inside a TraversalPath, preserving exact edge ID,
 * relation type, traversal direction, original edge endpoints, and call-site evidence.
 *
 * Enforces snapshot alignment and directional endpoint invariants against coercive callers.
 */
final readonly class TraversalStep
{
    public string $edgeId;

    public RelationType $relationType;

    public TraversalDirection $traversedDirection;

    public StructureRef $from;

    public StructureRef $to;

    public StructureRef $edgeSource;

    public StructureRef $edgeTarget;

    public ?SourceRange $site;

    public function __construct(
        mixed $edgeId,
        mixed $relationType,
        mixed $traversedDirection,
        mixed $from,
        mixed $to,
        mixed $edgeSource,
        mixed $edgeTarget,
        mixed $site = null,
    ) {
        $this->edgeId = GraphInput::nonBlankString($edgeId, 'edgeId');

        if (! $relationType instanceof RelationType) {
            throw new InvalidArgumentException('relationType must be an instance of RelationType.');
        }

        if ($traversedDirection !== TraversalDirection::Forward && $traversedDirection !== TraversalDirection::Backward) {
            throw new InvalidArgumentException('traversedDirection must be Forward or Backward.');
        }

        if (! $from instanceof StructureRef || ! $to instanceof StructureRef) {
            throw new InvalidArgumentException('from and to must be instances of StructureRef.');
        }

        if (! $edgeSource instanceof StructureRef || ! $edgeTarget instanceof StructureRef) {
            throw new InvalidArgumentException('edgeSource and edgeTarget must be instances of StructureRef.');
        }

        if ($site !== null && ! $site instanceof SourceRange) {
            throw new InvalidArgumentException('site must be an instance of SourceRange or null.');
        }

        // Snapshot consistency across all endpoints and optional site.
        $snap = $from->snapshot;
        if (
            ! $snap->equals($to->snapshot)
            || ! $snap->equals($edgeSource->snapshot)
            || ! $snap->equals($edgeTarget->snapshot)
            || ($site !== null && ! $snap->equals($site->snapshot))
        ) {
            throw new InvalidArgumentException('All TraversalStep endpoints and site must share the same SnapshotId.');
        }

        // Directional consistency between traversed (from -> to) and original edge (edgeSource -> edgeTarget).
        if ($traversedDirection === TraversalDirection::Forward) {
            if ($from->nodeId !== $edgeSource->nodeId || $to->nodeId !== $edgeTarget->nodeId) {
                throw new InvalidArgumentException('Forward TraversalStep requires from === edgeSource and to === edgeTarget.');
            }
        } else {
            if ($from->nodeId !== $edgeTarget->nodeId || $to->nodeId !== $edgeSource->nodeId) {
                throw new InvalidArgumentException('Backward TraversalStep requires from === edgeTarget and to === edgeSource.');
            }
        }

        $this->relationType = $relationType;
        $this->traversedDirection = $traversedDirection;
        $this->from = $from;
        $this->to = $to;
        $this->edgeSource = $edgeSource;
        $this->edgeTarget = $edgeTarget;
        $this->site = $site;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'edge_id' => $this->edgeId,
            'relation_type' => $this->relationType->name,
            'traversed_direction' => $this->traversedDirection->value,
            'from' => $this->from->nodeId,
            'to' => $this->to->nodeId,
            'edge_source' => $this->edgeSource->nodeId,
            'edge_target' => $this->edgeTarget->nodeId,
            'site' => $this->site === null ? null : [
                'path' => $this->site->path,
                'start_line' => $this->site->startLine,
                'end_line' => $this->site->endLine,
                'content_sha256' => $this->site->contentSha256,
            ],
        ];
    }
}

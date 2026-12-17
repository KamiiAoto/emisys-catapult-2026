<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use InvalidArgumentException;

/**
 * Typed structural or auxiliary feature observation supplied to Structure Atlas (G3-P02 / Section 6).
 *
 * Never fabricates unmodeled Mosaic nodes; auxiliary PHP constant/expression observations
 * bind to existing SnapshotId + optional enclosing StructureRef nodeId + SourceRange.
 */
final readonly class AtlasFeatureObservation
{
    public string $featureKey;

    public FeatureOrigin $origin;

    public SnapshotId $snapshot;

    public ?string $targetNodeId;

    public ?SourceRange $focusLocation;

    public string $summary;

    public bool $syntacticOnly;

    /** @var array<string, string> */
    public array $attributes;

    /**
     * @param  mixed  $attributes  array<string, string>
     */
    public function __construct(
        mixed $featureKey,
        mixed $origin,
        mixed $snapshot,
        mixed $summary = 'Observed feature',
        mixed $targetNodeId = null,
        mixed $focusLocation = null,
        mixed $syntacticOnly = false,
        mixed $attributes = [],
    ) {
        $this->featureKey = GraphInput::nonBlankString($featureKey, 'featureKey');
        if (! $origin instanceof FeatureOrigin) {
            throw new InvalidArgumentException('origin must be an instance of FeatureOrigin.');
        }
        $this->origin = $origin;

        if (! $snapshot instanceof SnapshotId) {
            throw new InvalidArgumentException('snapshot must be an instance of SnapshotId.');
        }
        $this->snapshot = $snapshot;
        $this->summary = GraphInput::nonBlankString($summary, 'summary');

        if ($targetNodeId !== null) {
            $this->targetNodeId = GraphInput::nonBlankString($targetNodeId, 'targetNodeId');
        } else {
            $this->targetNodeId = null;
        }

        if ($focusLocation !== null) {
            if (! $focusLocation instanceof SourceRange) {
                throw new InvalidArgumentException('focusLocation must be an instance of SourceRange or null.');
            }
            if (! $focusLocation->snapshot->equals($snapshot)) {
                throw new InvalidArgumentException('focusLocation snapshot must match feature observation snapshot.');
            }
            $this->focusLocation = $focusLocation;
        } else {
            $this->focusLocation = null;
        }

        $this->syntacticOnly = GraphInput::strictBool($syntacticOnly, 'syntacticOnly');

        if (! is_array($attributes)) {
            throw new InvalidArgumentException('attributes must be an array<string, string>.');
        }
        $cleanAttrs = [];
        foreach ($attributes as $k => $v) {
            if (! is_string($k) || trim($k) === '' || ! is_string($v)) {
                throw new InvalidArgumentException('attributes must map non-blank strings to strings.');
            }
            $cleanAttrs[$k] = $v;
        }
        ksort($cleanAttrs, SORT_STRING);
        $this->attributes = $cleanAttrs;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'feature_key' => $this->featureKey,
            'origin' => $this->origin->value,
            'snapshot' => [
                'project_id' => $this->snapshot->projectId,
                'import_id' => $this->snapshot->importId,
                'run_id' => $this->snapshot->runId,
                'revision' => $this->snapshot->revision,
                'root_path' => $this->snapshot->rootPath,
            ],
            'target_node_id' => $this->targetNodeId,
            'focus_location' => $this->focusLocation === null ? null : [
                'path' => $this->focusLocation->path,
                'start_line' => $this->focusLocation->startLine,
                'end_line' => $this->focusLocation->endLine,
                'content_sha256' => $this->focusLocation->contentSha256,
            ],
            'summary' => $this->summary,
            'syntactic_only' => $this->syntacticOnly,
            'attributes' => $this->attributes,
        ];
    }
}

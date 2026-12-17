<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\SnapshotId;
use InvalidArgumentException;

/**
 * Independent boolean fact record for SA-01 guard/exception/audit evaluation.
 *
 * Enforces strict typing (rejects string "false", int 0/1, null) and records provenance.
 * Per SA-01: a source tag or accepted flag is a caller/fixture assumption, NEVER cryptographic authentication.
 */
final readonly class AtlasFactRecord
{
    public string $id;

    public string $key;

    public bool $value;

    public string $scope;

    public SnapshotId $snapshot;

    public string $targetId;

    public bool $accepted;

    public FeatureOrigin $origin;

    public string $sourceTag;

    public ?string $evidenceId;

    public bool $syntacticOnly;

    public function __construct(
        mixed $id,
        mixed $key,
        mixed $value,
        mixed $scope,
        mixed $snapshot,
        mixed $targetId,
        mixed $accepted = true,
        mixed $origin = FeatureOrigin::ExternalRequirementOrSpec,
        mixed $sourceTag = 'external_fact',
        mixed $evidenceId = null,
        mixed $syntacticOnly = false,
    ) {
        $this->id = GraphInput::nonBlankString($id, 'id');
        $this->key = GraphInput::nonBlankString($key, 'key');
        $this->value = GraphInput::strictBool($value, 'value');
        $this->scope = GraphInput::nonBlankString($scope, 'scope');

        if (! $snapshot instanceof SnapshotId) {
            throw new InvalidArgumentException('snapshot must be an instance of SnapshotId.');
        }
        $this->snapshot = $snapshot;
        $this->targetId = GraphInput::nonBlankString($targetId, 'targetId');
        $this->accepted = GraphInput::strictBool($accepted, 'accepted');

        if (! $origin instanceof FeatureOrigin) {
            throw new InvalidArgumentException('origin must be an instance of FeatureOrigin.');
        }
        $this->origin = $origin;
        $this->sourceTag = GraphInput::nonBlankString($sourceTag, 'sourceTag');
        $this->evidenceId = $evidenceId === null ? null : GraphInput::nonBlankString($evidenceId, 'evidenceId');
        $this->syntacticOnly = GraphInput::strictBool($syntacticOnly, 'syntacticOnly');
    }

    /**
     * Exact SA-01 eligibility check extended with full SnapshotId binding and provenance guard.
     */
    public function isEligibleFor(string $key, string $scope, SnapshotId $snapshot, string $targetId): bool
    {
        return $this->key === $key
            && $this->scope === $scope
            && $this->snapshot->equals($snapshot)
            && $this->targetId === $targetId
            && $this->accepted === true
            && $this->origin->isEligibleIndependentFactOrigin();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'value' => $this->value,
            'scope' => $this->scope,
            'snapshot_revision' => $this->snapshot->revision,
            'target_id' => $this->targetId,
            'accepted' => $this->accepted,
            'origin' => $this->origin->value,
            'source_tag' => $this->sourceTag,
            'evidence_id' => $this->evidenceId,
            'syntactic_only' => $this->syntacticOnly,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\SnapshotId;
use InvalidArgumentException;

/**
 * Explicit independent adoption/rejection event bound to full rule identity `(ruleId, ruleVersion, ruleContentDigest)`,
 * target, scope, and full 5-field SnapshotId (G3-P02-F1 / CE-03 / CE-05 / INV-ATLAS-02, 03).
 *
 * Re-evaluation contract: ANY change to `ruleId`, `ruleVersion`, normalized rule content (`contentDigest`),
 * `conditionId`, `scope`, `SnapshotId`, or `targetId` invalidates prior adoption records.
 * Strict runtime typing rejects string "true"/"false" and int 1/0 for `approved`.
 */
final readonly class AtlasAdoptionRecord
{
    public AtlasRuleIdentity $ruleIdentity;

    public string $ruleId;

    public string $ruleVersion;

    public string $ruleContentDigest;

    public string $conditionId;

    public string $scope;

    public SnapshotId $snapshot;

    public string $targetId;

    public bool $approved;

    public string $actor;

    public ?DiagnosisTarget $target;

    public function __construct(
        mixed $ruleId,
        mixed $conditionId,
        mixed $scope,
        mixed $snapshot,
        mixed $targetId,
        mixed $approved,
        mixed $actor,
        mixed $ruleVersion,
        mixed $ruleContentDigest,
        mixed $target = null,
    ) {
        $this->ruleIdentity = new AtlasRuleIdentity($ruleId, $ruleVersion, $ruleContentDigest);
        $this->ruleId = $this->ruleIdentity->ruleId;
        $this->ruleVersion = $this->ruleIdentity->ruleVersion;
        $this->ruleContentDigest = $this->ruleIdentity->contentDigest;
        $this->conditionId = GraphInput::nonBlankString($conditionId, 'conditionId');
        $this->scope = GraphInput::nonBlankString($scope, 'scope');
        if (! $snapshot instanceof SnapshotId) {
            throw new InvalidArgumentException('snapshot must be an instance of SnapshotId.');
        }
        $this->snapshot = $snapshot;
        $this->targetId = GraphInput::nonBlankString($targetId, 'targetId');
        $this->approved = GraphInput::strictBool($approved, 'approved');
        $this->actor = GraphInput::nonBlankString($actor, 'actor');
        if ($target !== null && (! $target instanceof DiagnosisTarget || ! $target->snapshot->equals($snapshot))) {
            throw new InvalidArgumentException('Adoption target must belong to the record snapshot.');
        }
        $this->target = $target;
    }

    /**
     * Convenience factory binding an adoption/rejection record directly to an AtlasPatternRule's full identity.
     */
    public static function forRule(
        mixed $rule,
        mixed $scope,
        mixed $snapshot,
        mixed $targetId,
        mixed $approved,
        mixed $actor,
        mixed $conditionId = null,
        mixed $target = null,
    ): self {
        if (! $rule instanceof AtlasPatternRule) {
            throw new InvalidArgumentException('rule must be an instance of AtlasPatternRule.');
        }

        return new self(
            ruleId: $rule->id,
            conditionId: $conditionId ?? $rule->derivedConditionId,
            scope: $scope,
            snapshot: $snapshot,
            targetId: $targetId,
            approved: $approved,
            actor: $actor,
            ruleVersion: $rule->version,
            ruleContentDigest: $rule->contentDigest(),
            target: $target,
        );
    }

    public function ruleCompositeKey(): string
    {
        return $this->ruleIdentity->compositeKey();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'rule_id' => $this->ruleId,
            'rule_version' => $this->ruleVersion,
            'rule_content_digest' => $this->ruleContentDigest,
            'condition_id' => $this->conditionId,
            'scope' => $this->scope,
            'snapshot_revision' => $this->snapshot->revision,
            'snapshot' => get_object_vars($this->snapshot),
            'subject' => AtlasPatternEvaluation::subject($this->target),
            'target_id' => $this->targetId,
            'approved' => $this->approved,
            'actor' => $this->actor,
        ];
    }
}

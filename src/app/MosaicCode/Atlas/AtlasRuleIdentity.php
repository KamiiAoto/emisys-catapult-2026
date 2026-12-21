<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Graph\GraphInput;
use InvalidArgumentException;

/**
 * Canonical rule identity binding `(ruleId, ruleVersion, contentDigest)` (G3-P02-F1 / INV-ATLAS-02).
 *
 * Prevents silent overwriting or cross-version/cross-content reuse of rules and adoption records.
 */
final readonly class AtlasRuleIdentity
{
    public string $ruleId;

    public string $ruleVersion;

    public string $contentDigest;

    public function __construct(
        mixed $ruleId,
        mixed $ruleVersion,
        mixed $contentDigest,
    ) {
        $this->ruleId = GraphInput::nonBlankString($ruleId, 'ruleId');
        $this->ruleVersion = GraphInput::nonBlankString($ruleVersion, 'ruleVersion');
        $digest = GraphInput::nonBlankString($contentDigest, 'contentDigest');
        if (! preg_match('/^[a-f0-9]{64}$/', $digest)) {
            throw new InvalidArgumentException('contentDigest must be a 64-character lowercase hex SHA-256 digest.');
        }
        $this->contentDigest = $digest;
    }

    public function compositeKey(): string
    {
        return self::key($this->ruleId, $this->ruleVersion);
    }

    public static function key(string $id, string $version): string
    {
        return rawurlencode($id).'@'.rawurlencode($version);
    }

    public function equals(self $other): bool
    {
        return $this->ruleId === $other->ruleId
            && $this->ruleVersion === $other->ruleVersion
            && hash_equals($this->contentDigest, $other->contentDigest);
    }

    /**
     * @return array{rule_id: string, rule_version: string, content_digest: string}
     */
    public function toArray(): array
    {
        return [
            'rule_id' => $this->ruleId,
            'rule_version' => $this->ruleVersion,
            'content_digest' => $this->contentDigest,
        ];
    }
}

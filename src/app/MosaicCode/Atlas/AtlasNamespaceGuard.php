<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Graph\GraphInput;
use InvalidArgumentException;

/**
 * Central reserved-namespace and identifier guard for Structure Atlas (G3-P02-F1 / CE-08 / INV-ATLAS-05).
 *
 * Reserves the `atlas.` prefix exclusively for internal blocking/control conditions and prevents
 * caller-supplied rules, conditions, bases, evidences, or hypotheses from spoofing or colliding with them.
 */
final class AtlasNamespaceGuard
{
    public const RESERVED_PREFIX = 'atlas.';

    public static function isReserved(string $identifier): bool
    {
        return str_starts_with($identifier, self::RESERVED_PREFIX);
    }

    public static function assertNotReserved(mixed $identifier, string $field): string
    {
        $clean = GraphInput::nonBlankString($identifier, $field);
        if (self::isReserved($clean)) {
            throw new InvalidArgumentException(
                "{$field} '{$clean}' uses reserved internal namespace prefix '".self::RESERVED_PREFIX."'.",
            );
        }

        return $clean;
    }

    public static function adoptionBlockedConditionId(string $ruleCompositeKey): string
    {
        return self::RESERVED_PREFIX.'adoption_established.'.$ruleCompositeKey;
    }

    public static function adoptionConflictConditionId(string $ruleCompositeKey): string
    {
        return self::RESERVED_PREFIX.'adoption_conflict.'.$ruleCompositeKey;
    }

    public static function ruleConflictConditionId(string $ruleCompositeKey): string
    {
        return self::RESERVED_PREFIX.'rule_conflict.'.$ruleCompositeKey;
    }

    public static function ruleVersionConflictConditionId(string $ruleId): string
    {
        return self::RESERVED_PREFIX.'rule_version_conflict.'.$ruleId;
    }

    public static function hypothesisDefinitionConflictConditionId(string $hypothesisId): string
    {
        return self::RESERVED_PREFIX.'hypothesis_definition_conflict.'.$hypothesisId;
    }

    public static function requiredEvidenceKindsConditionId(string $conditionId): string
    {
        return self::RESERVED_PREFIX.'required_evidence_kinds.'.$conditionId;
    }

    public static function mandatoryAuditConditionId(): string
    {
        return self::RESERVED_PREFIX.'mandatory_audit_complete';
    }
}

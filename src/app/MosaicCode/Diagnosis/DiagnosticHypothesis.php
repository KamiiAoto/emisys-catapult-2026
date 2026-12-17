<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

use App\MosaicCode\Graph\GraphInput;
use InvalidArgumentException;

/**
 * Candidate interpretation hypothesis over an observed code structure (G3-P01 / Section 7).
 */
final readonly class DiagnosticHypothesis
{
    public string $id;

    public HypothesisKind $kind;

    public string $summary;

    /** @var list<string> */
    public array $requiredSatisfiedConditionIds;

    /** @var list<string> */
    public array $refutingConditionIds;

    /** @var list<DeficiencyCategory> */
    public array $impliedDeficiencies;

    public bool $isDefectDeniedByFixedValue;

    public HypothesisSemanticRole $semanticRole;

    /**
     * @param  list<string>  $requiredSatisfiedConditionIds
     * @param  list<string>  $refutingConditionIds
     * @param  list<DeficiencyCategory>  $impliedDeficiencies
     */
    public function __construct(
        mixed $id,
        mixed $kind,
        mixed $summary,
        mixed $requiredSatisfiedConditionIds = [],
        mixed $refutingConditionIds = [],
        mixed $impliedDeficiencies = [],
        mixed $isDefectDeniedByFixedValue = false,
        mixed $semanticRole = HypothesisSemanticRole::Unspecified,
    ) {
        $this->id = GraphInput::nonBlankString($id, 'id');

        if (! $kind instanceof HypothesisKind) {
            throw new InvalidArgumentException('kind must be an instance of HypothesisKind.');
        }
        $this->kind = $kind;
        $this->summary = GraphInput::nonBlankString($summary, 'summary');
        $this->isDefectDeniedByFixedValue = GraphInput::strictBool($isDefectDeniedByFixedValue, 'isDefectDeniedByFixedValue');
        if ($this->isDefectDeniedByFixedValue && $this->kind !== HypothesisKind::ConfirmedFixedValue) {
            throw new InvalidArgumentException('isDefectDeniedByFixedValue requires kind ConfirmedFixedValue.');
        }

        if (! $semanticRole instanceof HypothesisSemanticRole) {
            throw new InvalidArgumentException('Invalid hypothesis semantic role.');
        }
        if (in_array($semanticRole, [HypothesisSemanticRole::DefectDeniedByFixedValue, HypothesisSemanticRole::VerifiedFormula], true)
            && $kind !== HypothesisKind::ConfirmedFixedValue) {
            throw new InvalidArgumentException('Fixed-value and formula roles require ConfirmedFixedValue.');
        }
        if ($kind === HypothesisKind::OtherUnidentified && $semanticRole !== HypothesisSemanticRole::Unspecified) {
            throw new InvalidArgumentException('The open-world sentinel cannot declare a semantic role.');
        }
        if ($this->isDefectDeniedByFixedValue
            && ! in_array($semanticRole, [HypothesisSemanticRole::Unspecified, HypothesisSemanticRole::DefectDeniedByFixedValue], true)) {
            throw new InvalidArgumentException('Semantic role contradicts the fixed-value denial flag.');
        }
        $this->semanticRole = $semanticRole;

        $this->requiredSatisfiedConditionIds = self::validateConditionIds($requiredSatisfiedConditionIds, 'requiredSatisfiedConditionIds');
        $this->refutingConditionIds = self::validateConditionIds($refutingConditionIds, 'refutingConditionIds');

        // CE-G3-R2-03: Open-world sentinel OtherUnidentified cannot be refuted or gated by finite conditions.
        if ($this->kind === HypothesisKind::OtherUnidentified && ($this->requiredSatisfiedConditionIds !== [] || $this->refutingConditionIds !== [])) {
            throw new InvalidArgumentException("Hypothesis '{$this->id}' with kind OtherUnidentified represents the open-world sentinel and cannot specify requiredSatisfiedConditionIds or refutingConditionIds.");
        }

        $overlap = array_values(array_intersect($this->requiredSatisfiedConditionIds, $this->refutingConditionIds));
        if ($overlap !== []) {
            $joined = implode(', ', $overlap);
            throw new InvalidArgumentException("Hypothesis '{$this->id}' cannot list the same condition ID(s) in both requiredSatisfiedConditionIds and refutingConditionIds: {$joined}.");
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($impliedDeficiencies) || ! array_is_list($impliedDeficiencies)) {
            throw new InvalidArgumentException('impliedDeficiencies must be a list of DeficiencyCategory.');
        }
        /** @var array<string, DeficiencyCategory> $deduped */
        $deduped = [];
        foreach ($impliedDeficiencies as $idx => $cat) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime guard for untyped/coercive callers despite PHPDoc)
            if (! $cat instanceof DeficiencyCategory) {
                throw new InvalidArgumentException("impliedDeficiencies.{$idx} must be an instance of DeficiencyCategory.");
            }
            $deduped[$cat->value] = $cat;
        }
        ksort($deduped, SORT_STRING);
        $this->impliedDeficiencies = array_values($deduped);
    }

    /**
     * Default non-exhaustive starter hypothesis set illustrating Section 7 interpretations.
     *
     * @return list<self>
     */
    public static function defaultOpenWorldStarterSet(): array
    {
        return [
            new self(
                id: 'hyp.confirmed_fixed_value',
                kind: HypothesisKind::ConfirmedFixedValue,
                summary: 'Formally decided fixed value or business rule.',
                impliedDeficiencies: [],
            ),
            new self(
                id: 'hyp.placeholder_value_only',
                kind: HypothesisKind::PlaceholderValueOnly,
                summary: 'Provisional numeric/literal placeholder awaiting formal value.',
                impliedDeficiencies: [DeficiencyCategory::InformationState],
            ),
            new self(
                id: 'hyp.placeholder_logic',
                kind: HypothesisKind::PlaceholderLogic,
                summary: 'Provisional calculation method or structure awaiting rule definition.',
                impliedDeficiencies: [
                    DeficiencyCategory::InformationState,
                    DeficiencyCategory::StructureRelation,
                    DeficiencyCategory::CriteriaConstraint,
                ],
            ),
            new self(
                id: 'hyp.external_delegation',
                kind: HypothesisKind::ExternalDelegation,
                summary: 'Intentional delegation to external decision or configuration.',
                impliedDeficiencies: [],
            ),
            new self(
                id: 'hyp.implementation_bug',
                kind: HypothesisKind::ImplementationBug,
                summary: 'Unintended implementation error.',
                impliedDeficiencies: [DeficiencyCategory::CriteriaConstraint],
            ),
            new self(
                id: 'hyp.other_unidentified',
                kind: HypothesisKind::OtherUnidentified,
                summary: 'Other unidentified open-world interpretation.',
                impliedDeficiencies: [],
            ),
        ];
    }

    /**
     * @return list<string>
     */
    private static function validateConditionIds(mixed $list, string $field): array
    {
        if (! is_array($list) || ! array_is_list($list)) {
            throw new InvalidArgumentException("{$field} must be a list of non-blank condition ID strings.");
        }

        /** @var array<string, string> $seen */
        $seen = [];
        foreach ($list as $idx => $entry) {
            $id = GraphInput::nonBlankString($entry, "{$field}.{$idx}");
            $seen['id:'.$id] = $id;
        }
        $ids = array_values($seen);
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'id' => $this->id,
            'kind' => $this->kind->value,
            'summary' => $this->summary,
            'required_satisfied_condition_ids' => $this->requiredSatisfiedConditionIds,
            'refuting_condition_ids' => $this->refutingConditionIds,
            'implied_deficiencies' => array_map(
                static fn (DeficiencyCategory $c): string => $c->value,
                $this->impliedDeficiencies,
            ),
        ];
        if ($this->isDefectDeniedByFixedValue || $this->semanticRole !== HypothesisSemanticRole::Unspecified) {
            $data['semantic_role'] = $this->semanticRole->value;
            $data['is_defect_denied_by_fixed_value'] = $this->isDefectDeniedByFixedValue;
        }

        return $data;
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        $declared = array_key_exists('semantic_role', $data);
        $kind = $data['kind'] ?? null;
        $role = $declared ? $data['semantic_role'] : HypothesisSemanticRole::Unspecified->value;
        $categories = $data['implied_deficiencies'] ?? null;
        if ($declared !== array_key_exists('is_defect_denied_by_fixed_value', $data)
            || ! is_string($kind) || ! is_string($role) || ! is_array($categories) || ! array_is_list($categories)) {
            throw new InvalidArgumentException('Malformed hypothesis data.');
        }

        return new self(
            $data['id'] ?? null,
            HypothesisKind::tryFrom($kind),
            $data['summary'] ?? null,
            $data['required_satisfied_condition_ids'] ?? null,
            $data['refuting_condition_ids'] ?? null,
            array_map(static fn (mixed $value): ?DeficiencyCategory => is_string($value) ? DeficiencyCategory::tryFrom($value) : null, $categories),
            $declared ? $data['is_defect_denied_by_fixed_value'] : false,
            HypothesisSemanticRole::tryFrom($role),
        );
    }
}

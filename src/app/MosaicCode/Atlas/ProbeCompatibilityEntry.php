<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Graph\GraphInput;
use InvalidArgumentException;

/**
 * PT-01 compatible observation/probe outcome compatibility map per hypothesis (G3-P02-F1 / CE-09 / INV-ATLAS-08).
 *
 * Preserves BOTH:
 * - Single-hypothesis nondeterministic outcomes (`isNondeterministicOverlap`: e.g. PT-01 `hint` allowing ["0", "1"]).
 * - Cross-hypothesis outcome overlap (`hasCrossHypothesisOutcomeOverlap`: multiple hypotheses sharing an outcome).
 * - Conservative union merging across competing rules (`mergeConservative()`) so overlapping outcomes are
 *   NEVER silently overwritten or irreversibly compressed.
 */
final readonly class ProbeCompatibilityEntry
{
    public string $probeKey;

    /** @var array<string, list<string>> */
    public array $allowedOutcomesByHypothesisId;

    public bool $isNondeterministicOverlap;

    public bool $hasCrossHypothesisOutcomeOverlap;

    public bool $auditRequired;

    public string $description;

    /**
     * @param  mixed  $allowedOutcomesByHypothesisId  array<string, list<string>>
     */
    public function __construct(
        mixed $probeKey,
        mixed $allowedOutcomesByHypothesisId,
        mixed $auditRequired = true,
        mixed $description = '',
    ) {
        $this->probeKey = GraphInput::nonBlankString($probeKey, 'probeKey');
        $this->auditRequired = GraphInput::strictBool($auditRequired, 'auditRequired');

        if (! is_string($description)) {
            throw new InvalidArgumentException('description must be a string.');
        }
        $this->description = $description;

        if (! is_array($allowedOutcomesByHypothesisId) || $allowedOutcomesByHypothesisId === []) {
            throw new InvalidArgumentException('allowedOutcomesByHypothesisId must be a non-empty map.');
        }

        $clean = [];
        $hasNondeterministic = false;
        /** @var array<string, int> $outcomeCountsAcrossHypotheses */
        $outcomeCountsAcrossHypotheses = [];

        foreach ($allowedOutcomesByHypothesisId as $hypId => $outcomes) {
            $hKey = GraphInput::nonBlankString((string) $hypId, 'hypothesisId');
            if (! is_array($outcomes) || ! array_is_list($outcomes)) {
                throw new InvalidArgumentException("Outcomes for hypothesis {$hKey} must be a list of strings.");
            }
            $vals = [];
            foreach ($outcomes as $i => $v) {
                $vals[] = GraphInput::nonBlankString($v, "outcomes[{$hKey}][{$i}]");
            }
            $vals = array_values(array_unique($vals));
            sort($vals, SORT_STRING);
            if (count($vals) > 1) {
                $hasNondeterministic = true;
            }
            foreach ($vals as $val) {
                $outcomeCountsAcrossHypotheses[$val] = ($outcomeCountsAcrossHypotheses[$val] ?? 0) + 1;
            }
            $clean[$hKey] = $vals;
        }
        ksort($clean, SORT_STRING);

        $crossOverlap = false;
        foreach ($outcomeCountsAcrossHypotheses as $count) {
            if ($count > 1) {
                $crossOverlap = true;

                break;
            }
        }

        $this->allowedOutcomesByHypothesisId = $clean;
        $this->isNondeterministicOverlap = $hasNondeterministic;
        $this->hasCrossHypothesisOutcomeOverlap = $crossOverlap;
    }

    /**
     * Order-independent conservative merge of two ProbeCompatibilityEntry definitions sharing the same probeKey (CE-09).
     *
     * Never silently overwrites earlier outcomes: takes the union of allowed outcomes per hypothesis and
     * reports any hypothesis whose outcome sets differed between definitions in `$conflicts`.
     *
     * @param  list<string>  $conflicts
     */
    public static function mergeConservative(self $a, self $b, array &$conflicts = []): self
    {
        if ($a->probeKey !== $b->probeKey) {
            throw new InvalidArgumentException(
                "Cannot merge ProbeCompatibilityEntry with different probeKeys: '{$a->probeKey}' vs '{$b->probeKey}'.",
            );
        }

        $allHypIds = array_values(array_unique([
            ...array_keys($a->allowedOutcomesByHypothesisId),
            ...array_keys($b->allowedOutcomesByHypothesisId),
        ]));
        sort($allHypIds, SORT_STRING);

        $mergedMap = [];
        foreach ($allHypIds as $hid) {
            $aVals = $a->allowedOutcomesByHypothesisId[$hid] ?? null;
            $bVals = $b->allowedOutcomesByHypothesisId[$hid] ?? null;
            if ($aVals !== null && $bVals !== null) {
                if ($aVals !== $bVals) {
                    $conflicts[] = "probe_compatibility_conflict:{$a->probeKey}:{$hid}";
                }
                $union = array_values(array_unique([...$aVals, ...$bVals]));
                sort($union, SORT_STRING);
                $mergedMap[$hid] = $union;
            } else {
                $mergedMap[$hid] = $aVals ?? $bVals;
            }
        }

        if ($a->description !== $b->description && $a->description !== '' && $b->description !== '') {
            $conflicts[] = 'probe_question_conflict:'.$a->probeKey;
        }
        $descs = array_values(array_unique(array_filter([$a->description, $b->description], static fn (string $s): bool => $s !== '')));
        sort($descs, SORT_STRING);

        return new self(
            probeKey: $a->probeKey,
            allowedOutcomesByHypothesisId: $mergedMap,
            auditRequired: $a->auditRequired || $b->auditRequired,
            description: implode(' | ', $descs),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'probe_key' => $this->probeKey,
            'allowed_outcomes_by_hypothesis_id' => $this->allowedOutcomesByHypothesisId,
            'is_nondeterministic_overlap' => $this->isNondeterministicOverlap,
            'has_cross_hypothesis_outcome_overlap' => $this->hasCrossHypothesisOutcomeOverlap,
            'audit_required' => $this->auditRequired,
            'description' => $this->description,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Atlas\AtlasAdoptionGate;
use App\MosaicCode\Atlas\AtlasAdoptionRecord;
use App\MosaicCode\Atlas\AtlasAdoptionStatus;
use App\MosaicCode\Atlas\AtlasApplicabilityEvaluator;
use App\MosaicCode\Atlas\AtlasEvaluationState;
use App\MosaicCode\Atlas\AtlasFactRecord;
use App\MosaicCode\Atlas\AtlasFeatureObservation;
use App\MosaicCode\Atlas\AtlasPatternRegistry;
use App\MosaicCode\Atlas\FeatureOrigin;
use App\MosaicCode\Graph\SnapshotId;
use PHPUnit\Framework\TestCase;

/**
 * Direct inheritance of SA-01 (EP-H01/experiments/sa_01.py) into PHP 8.5 (G3-P02 / Sections 4, 7, 8 & 13).
 *
 * Covers:
 * - 17 SA-01 pattern application tests (including guard vs exception missing distinction)
 * - 11 SA-01 independent adoption & diagnosis tests
 * - 384 finite state combinations verified against an independent hand-authored 4x4 state oracle
 * - 384 order-reversal invariance checks
 * - 108 finite behavioral domain points (`range(-2, 3)^2` x 3 pure PHP closures: variable, constant, x-x+y)
 *   plus explicit rejection of syntactic-only observations for behavioral dependency rules
 * - Known limitation demonstration: externally accepted false declaration cannot be authenticated internally
 */
final class StructureAtlasSa01Test extends TestCase
{
    private const SCOPE = 'billing';

    private const TARGET = 'calc';

    private function snap(string $rev = '1'): SnapshotId
    {
        return new SnapshotId('sa01-synthetic', 'imp-1', 'run-1', $rev, '.');
    }

    private function feat(string $key, ?SnapshotId $snap = null, FeatureOrigin $origin = FeatureOrigin::SyntheticTestFeature, bool $syntacticOnly = false): AtlasFeatureObservation
    {
        return new AtlasFeatureObservation(
            featureKey: $key,
            origin: $origin,
            snapshot: $snap ?? $this->snap(),
            summary: "SA-01 feature $key",
            syntacticOnly: $syntacticOnly,
        );
    }

    private function fact(
        string $id,
        string $key,
        bool $value,
        string $scope = self::SCOPE,
        string $rev = '1',
        string $target = self::TARGET,
        bool $accepted = true,
        FeatureOrigin $origin = FeatureOrigin::ExternalRequirementOrSpec,
    ): AtlasFactRecord {
        return new AtlasFactRecord(
            id: $id,
            key: $key,
            value: $value,
            scope: $scope,
            snapshot: $this->snap($rev),
            targetId: $target,
            accepted: $accepted,
            origin: $origin,
        );
    }

    public function test_sa01_all_17_individual_pattern_application_cases(): void
    {
        $evaluator = new AtlasApplicabilityEvaluator;
        $rules = AtlasPatternRegistry::sa01Catalog()->all();
        [$r1, $r2, $r3] = $rules; // Sorted: R1, R2, R3
        $snap = $this->snap();

        $good = [
            $this->fact('f1', $r1->guardKey, true),
            $this->fact('f2', $r1->exceptionKey, false),
        ];

        $cases = [
            ['metered_eligible', $r1, [$this->feat('pricing')], $good, true, AtlasEvaluationState::EligibleForReview],
            ['shape_only', $r1, [$this->feat('pricing')], [], true, AtlasEvaluationState::NeedsEvidence],
            ['flat_rate', $r1, [$this->feat('pricing')], [$this->fact('f1', $r1->guardKey, true), $this->fact('f2', $r1->exceptionKey, true)], true, AtlasEvaluationState::Excluded],
            ['not_metered', $r1, [$this->feat('pricing')], [$this->fact('f1', $r1->guardKey, false)], true, AtlasEvaluationState::Excluded],
            ['unknown_exception', $r1, [$this->feat('pricing')], [$good[0]], true, AtlasEvaluationState::NeedsEvidence],
            ['wrong_scope', $r1, [$this->feat('pricing')], [$this->fact('f1', $r1->guardKey, true, scope: 'quote'), $good[1]], true, AtlasEvaluationState::NeedsEvidence],
            ['stale', $r1, [$this->feat('pricing')], [$this->fact('f1', $r1->guardKey, true, rev: '0'), $good[1]], true, AtlasEvaluationState::NeedsEvidence],
            ['wrong_target', $r1, [$this->feat('pricing')], [$this->fact('f1', $r1->guardKey, true, target: 'other'), $good[1]], true, AtlasEvaluationState::NeedsEvidence],
            ['unaccepted_fact', $r1, [$this->feat('pricing')], [$this->fact('f1', $r1->guardKey, true, accepted: false), $good[1]], true, AtlasEvaluationState::NeedsEvidence],
            ['guard_conflict', $r1, [$this->feat('pricing')], [...$good, $this->fact('f3', $r1->guardKey, false)], true, AtlasEvaluationState::Conflict],
            ['exception_conflict', $r1, [$this->feat('pricing')], [...$good, $this->fact('f3', $r1->exceptionKey, true)], true, AtlasEvaluationState::Conflict],
            ['mapping_candidate', $r1, [$this->feat('pricing')], $good, false, AtlasEvaluationState::CandidateOnly],
            ['no_pattern', $r1, [], $good, true, AtlasEvaluationState::NoMatch],
            ['shared_value', $r2, [$this->feat($r2->patternFeatureKey)], [$this->fact('f1', $r2->guardKey, true), $this->fact('f2', $r2->exceptionKey, false)], true, AtlasEvaluationState::EligibleForReview],
            ['context_split', $r2, [$this->feat($r2->patternFeatureKey)], [$this->fact('f1', $r2->guardKey, true), $this->fact('f2', $r2->exceptionKey, true)], true, AtlasEvaluationState::Excluded],
            ['loop_hypothesis', $r3, [$this->feat($r3->patternFeatureKey)], [$this->fact('f1', $r3->guardKey, true), $this->fact('f2', $r3->exceptionKey, false)], true, AtlasEvaluationState::CandidateOnly],
            ['duplicate_evidence', $r1, [$this->feat('pricing')], [...$good, ...$good], true, AtlasEvaluationState::EligibleForReview],
        ];

        self::assertCount(17, $cases);

        foreach ($cases as [$name, $rule, $feats, $facts, $mapping, $want]) {
            $got = $evaluator->evaluateRule($rule, $feats, $facts, $mapping, self::SCOPE, $snap, self::TARGET);
            self::assertSame($want, $got->sa01State, "Case {$name} failed.");
            self::assertFalse($got->adopted, "Case {$name} must NEVER auto-adopt.");
        }

        // Verify explicit distinction between missing guard vs missing exception within NEEDS_EVIDENCE
        $unknownExc = $evaluator->evaluateRule($r1, [$this->feat('pricing')], [$good[0]], true, self::SCOPE, $snap, self::TARGET);
        self::assertFalse($unknownExc->missingGuard);
        self::assertTrue($unknownExc->missingException);
        self::assertSame(['flat_rate'], $unknownExc->missingKeys);

        $missingGuard = $evaluator->evaluateRule($r1, [$this->feat('pricing')], [$good[1]], true, self::SCOPE, $snap, self::TARGET);
        self::assertTrue($missingGuard->missingGuard);
        self::assertFalse($missingGuard->missingException);
        self::assertSame(['quantity_sensitive'], $missingGuard->missingKeys);
    }

    public function test_sa01_all_11_independent_adoption_and_108_behavioral_sensitivity_cases(): void
    {
        $evaluator = new AtlasApplicabilityEvaluator;
        $gate = new AtlasAdoptionGate;
        [$r1, , $r3] = AtlasPatternRegistry::sa01Catalog()->all();
        $snap = $this->snap();

        // 108 finite behavioral domain points: range(-2, 3)^2 (36 points) x 3 pure PHP functions (no eval/exec!)
        $functions = [
            'variable' => static fn (int $x, int $y): int => 5 + 2 * $x + 3 * $y,
            'constant' => static fn (int $x, int $y): int => 10,
            'cancelled' => static fn (int $x, int $y): int => $x - $x + $y, // syntactically mentions $x, behaviorally independent of $x!
        ];

        $totalPoints = 0;
        $sensitivity = [];
        foreach ($functions as $fnName => $fn) {
            $values = [];
            for ($x = -2; $x <= 3; $x++) {
                for ($y = -2; $y <= 3; $y++) {
                    $values["$x,$y"] = $fn($x, $y);
                    $totalPoints++;
                }
            }
            $dependsOnX = false;
            for ($y = -2; $y <= 3; $y++) {
                for ($x1 = -2; $x1 <= 3; $x1++) {
                    for ($x2 = -2; $x2 <= 3; $x2++) {
                        if ($values["$x1,$y"] !== $values["$x2,$y"]) {
                            $dependsOnX = true;
                        }
                    }
                }
            }
            $sensitivity[$fnName] = $dependsOnX;
        }
        self::assertSame(108, $totalPoints);
        self::assertSame([
            'variable' => true,
            'constant' => false,
            'cancelled' => false,
        ], $sensitivity);

        $good = [$this->fact('f1', $r1->guardKey, true), $this->fact('f2', $r1->exceptionKey, false)];
        $rEval = $evaluator->evaluateRule($r1, [$this->feat('pricing')], $good, true, self::SCOPE, $snap, self::TARGET);
        $r3Eval = $evaluator->evaluateRule($r3, [$this->feat($r3->patternFeatureKey)], [$this->fact('f1', $r3->guardKey, true), $this->fact('f2', $r3->exceptionKey, false)], true, self::SCOPE, $snap, self::TARGET);

        $adopt = AtlasAdoptionRecord::forRule($r1, self::SCOPE, $snap, self::TARGET, true, 'fixture_owner');

        $audits = [
            ...$good,
            $this->fact('f3', 'temporary_record', true),
            $this->fact('f4', 'dependence_required', true),
            $this->fact('f5', 'delegated_choice', false),
        ];
        $dCases = [
            ['no_adoption', $rEval, null, [false], AtlasAdoptionStatus::NotEstablished],
            ['wrong_scope', $rEval, AtlasAdoptionRecord::forRule($r1, 'quote', $snap, self::TARGET, true, 'fixture_owner'), [false], AtlasAdoptionStatus::NotEstablished],
            ['wrong_actor', $rEval, AtlasAdoptionRecord::forRule($r1, self::SCOPE, $snap, self::TARGET, true, 'other'), [false], AtlasAdoptionStatus::NotEstablished],
            ['wrong_condition', $rEval, AtlasAdoptionRecord::forRule($r1, self::SCOPE, $snap, self::TARGET, true, 'fixture_owner', 'other'), [false], AtlasAdoptionStatus::NotEstablished],
            ['stale', $rEval, AtlasAdoptionRecord::forRule($r1, self::SCOPE, $this->snap('0'), self::TARGET, true, 'fixture_owner'), [false], AtlasAdoptionStatus::NotEstablished],
            ['approved_but_no_observation', $rEval, $adopt, [], AtlasAdoptionStatus::Unknown],
            ['constant', $rEval, $adopt, [$sensitivity['constant']], AtlasAdoptionStatus::Violated],
            ['variable', $rEval, $adopt, [$sensitivity['variable']], AtlasAdoptionStatus::Satisfied],
            ['cancelled', $rEval, $adopt, [$sensitivity['cancelled']], AtlasAdoptionStatus::Violated],
            ['conflicting_obs', $rEval, $adopt, [true, false], AtlasAdoptionStatus::Conflict],
            ['hypothesis_cannot_adopt', $r3Eval, $adopt, [false], AtlasAdoptionStatus::NotEstablished],
        ];

        self::assertCount(11, $dCases);

        foreach ($dCases as [$name, $eval, $ad, $obs, $want]) {
            $res = $gate->evaluate($eval, $ad, ['fixture_owner'], $obs, auditFacts: $audits);
            self::assertSame($want, $res->status, "Diagnostic case {$name} failed.");
        }

        // Syntactic-only observation MUST NOT satisfy a rule requiring behavioral observation (SA-01 x-x+y guard)
        $syntacticAttempt = $gate->evaluate(
            evaluation: $rEval,
            adoption: $adopt,
            authorizedActors: ['fixture_owner'],
            behavioralObservations: [true],
            auditFacts: $audits,
            requiresBehavioralObservation: true,
            observationsAreSyntacticOnly: true,
        );
        self::assertSame(AtlasAdoptionStatus::Unknown, $syntacticAttempt->status);
        self::assertContains('syntactic_only_observation_rejected_for_behavioral_condition', $syntacticAttempt->notes);
    }

    public function test_sa01_384_finite_state_matrix_and_384_order_reversal_invariance(): void
    {
        $evaluator = new AtlasApplicabilityEvaluator;
        $baseRules = AtlasPatternRegistry::sa01Catalog()->all();
        $snap = $this->snap();

        // Hand-authored independent 4x4 state matrix indexed by [guardState][exceptionState]:
        // 0 = U ([]), 1 = T ([true]), 2 = F ([false]), 3 = B ([true, false])
        $oracleMatrix = [
            ['NEEDS_EVIDENCE', 'EXCLUDED', 'NEEDS_EVIDENCE', 'CONFLICT'],
            ['NEEDS_EVIDENCE', 'EXCLUDED', 'READY', 'CONFLICT'],
            ['EXCLUDED', 'EXCLUDED', 'EXCLUDED', 'CONFLICT'],
            ['CONFLICT', 'CONFLICT', 'CONFLICT', 'CONFLICT'],
        ];
        $evSets = [[], [true], [false], [true, false]];

        $counts = [
            'NO_MATCH' => 0,
            'NEEDS_EVIDENCE' => 0,
            'EXCLUDED' => 0,
            'CONFLICT' => 0,
            'CANDIDATE_ONLY' => 0,
            'ELIGIBLE_FOR_REVIEW' => 0,
        ];
        $total = 0;

        foreach ($baseRules as $baseRule) {
            foreach ([false, true] as $matched) {
                for ($g = 0; $g < 4; $g++) {
                    for ($e = 0; $e < 4; $e++) {
                        foreach ([false, true] as $mapping) {
                            foreach ([false, true] as $accepted) {
                                $rule = $baseRule->withAccepted($accepted);
                                $facts = [];
                                $idx = 0;
                                foreach ($evSets[$g] as $gv) {
                                    $facts[] = $this->fact("g{$idx}", $rule->guardKey, $gv);
                                    $idx++;
                                }
                                foreach ($evSets[$e] as $ev) {
                                    $facts[] = $this->fact("e{$idx}", $rule->exceptionKey, $ev);
                                    $idx++;
                                }

                                $want = $matched ? $oracleMatrix[$g][$e] : 'NO_MATCH';
                                if ($want === 'READY') {
                                    $want = ($mapping && $accepted) ? 'ELIGIBLE_FOR_REVIEW' : 'CANDIDATE_ONLY';
                                }

                                $feats = $matched ? [$this->feat($rule->patternFeatureKey)] : [];
                                $out = $evaluator->evaluateRule($rule, $feats, $facts, $mapping, self::SCOPE, $snap, self::TARGET);
                                $revOut = $evaluator->evaluateRule($rule, array_reverse($feats), array_reverse($facts), $mapping, self::SCOPE, $snap, self::TARGET);

                                self::assertSame($want, $out->sa01State->value);
                                self::assertFalse($out->adopted);
                                self::assertSame($out->toArray(), $revOut->toArray(), 'Order reversal changed Atlas evaluation output.');

                                $counts[$want]++;
                                $total++;
                            }
                        }
                    }
                }
            }
        }

        // Exact SA-01 verified distribution (EP-H01/experiments/sa_01_result.json)
        self::assertSame(384, $total);
        self::assertSame([
            'NO_MATCH' => 192,
            'NEEDS_EVIDENCE' => 36,
            'EXCLUDED' => 60,
            'CONFLICT' => 84,
            'CANDIDATE_ONLY' => 9,
            'ELIGIBLE_FOR_REVIEW' => 3,
        ], $counts);
    }

    public function test_sa01_known_limitation_externally_accepted_false_declaration_is_indistinguishable(): void
    {
        $evaluator = new AtlasApplicabilityEvaluator;
        [$r1] = AtlasPatternRegistry::sa01Catalog()->all();
        $snap = $this->snap();

        // Externally declared accepted=true facts that are factually false in the real world
        // cannot be authenticated by Atlas alone — documented known boundary.
        $forgedExternalFacts = [
            $this->fact('f1', $r1->guardKey, true),
            $this->fact('f2', $r1->exceptionKey, false),
        ];
        $res = $evaluator->evaluateRule($r1, [$this->feat('pricing')], $forgedExternalFacts, true, self::SCOPE, $snap, self::TARGET);
        self::assertSame(AtlasEvaluationState::EligibleForReview, $res->sa01State);
        self::assertFalse($res->adopted);
    }
}

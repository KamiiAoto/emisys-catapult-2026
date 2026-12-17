<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

use App\MosaicCode\Graph\CoverageVerdict;
use App\MosaicCode\Graph\GraphInput;
use InvalidArgumentException;

/**
 * Explicit multi-level assurance and epistemic limitation record for SDA diagnosis (G3-P01-F3 / INV-F3-05).
 *
 * Strictly separates:
 * - Level A: graph integrity (`inputGraphIntegrityPassed`)
 * - Level B: source analysis & requested relation coverage
 * - Level C (A/B/C separation):
 *   - (A) Wayfarer traversal execution status (`explorationStatus`: `not_required` / `not_executed` / `completed` / `truncated`)
 *   - (B) Complete returned result retrieval (`allReturnedResultsComplete` vs `resultsTruncated`)
 *   - (C) SDA declared exploration requirement satisfaction (`explorationRequirementsSatisfied`, mirrored by
 *     `explorationCompletedWithinDeclaredContract`; strictly false whenever `HoldExplorationLimits` is returned)
 * - Level D / epistemic limits: real-code relation completeness, client intent observation, and open-world
 *   hypothesis exhaustiveness are ALWAYS false.
 */
final readonly class DiagnosisAssurance
{
    public const EXPLORATION_NOT_REQUIRED = 'not_required';

    public const EXPLORATION_NOT_EXECUTED = 'not_executed';

    public const EXPLORATION_COMPLETED = 'completed';

    public const EXPLORATION_TRUNCATED = 'truncated';

    private const ALLOWED_EXPLORATION_STATUSES = [
        self::EXPLORATION_NOT_REQUIRED => true,
        self::EXPLORATION_NOT_EXECUTED => true,
        self::EXPLORATION_COMPLETED => true,
        self::EXPLORATION_TRUNCATED => true,
    ];

    public bool $inputGraphIntegrityPassed;

    public CoverageVerdict $sourceAnalysisVerdict;

    public bool $sourceAnalysisCompleteForDeclaredScope;

    public CoverageVerdict $requiredRelationCoverageVerdict;

    public bool $requiredRelationScopeCovered;

    public bool $explorationCompletedWithinDeclaredContract;

    public string $explorationStatus;

    public bool $allReturnedResultsComplete;

    public bool $explorationRequirementsSatisfied;

    public bool $resultsTruncated;

    public bool $sourceAnalysisTruncated;

    public bool $directNodeRepresentationAvailable;

    public bool $realCodeRelationCompletenessProven;

    public bool $realCodeIntentProven;

    public bool $openWorldHypothesesExhaustive;

    /** @var list<string> */
    public array $guaranteesAndLimitations;

    /**
     * @param  list<string>  $guaranteesAndLimitations
     */
    public function __construct(
        mixed $inputGraphIntegrityPassed,
        mixed $sourceAnalysisVerdict,
        mixed $sourceAnalysisCompleteForDeclaredScope,
        mixed $requiredRelationCoverageVerdict,
        mixed $requiredRelationScopeCovered,
        mixed $explorationCompletedWithinDeclaredContract,
        mixed $directNodeRepresentationAvailable,
        mixed $guaranteesAndLimitations,
        mixed $explorationStatus = null,
        mixed $resultsTruncated = false,
        mixed $sourceAnalysisTruncated = false,
        mixed $allReturnedResultsComplete = null,
        mixed $explorationRequirementsSatisfied = null,
    ) {
        $integrity = GraphInput::strictBool($inputGraphIntegrityPassed, 'inputGraphIntegrityPassed');
        if (! $sourceAnalysisVerdict instanceof CoverageVerdict) {
            throw new InvalidArgumentException('sourceAnalysisVerdict must be an instance of CoverageVerdict.');
        }
        $srcComplete = GraphInput::strictBool($sourceAnalysisCompleteForDeclaredScope, 'sourceAnalysisCompleteForDeclaredScope');
        if (! $requiredRelationCoverageVerdict instanceof CoverageVerdict) {
            throw new InvalidArgumentException('requiredRelationCoverageVerdict must be an instance of CoverageVerdict.');
        }
        $relCovered = GraphInput::strictBool($requiredRelationScopeCovered, 'requiredRelationScopeCovered');
        $expComplete = GraphInput::strictBool($explorationCompletedWithinDeclaredContract, 'explorationCompletedWithinDeclaredContract');
        $directNode = GraphInput::strictBool($directNodeRepresentationAvailable, 'directNodeRepresentationAvailable');

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($guaranteesAndLimitations) || ! array_is_list($guaranteesAndLimitations)) {
            throw new InvalidArgumentException('guaranteesAndLimitations must be a list of non-blank strings.');
        }
        $notes = [];
        foreach ($guaranteesAndLimitations as $idx => $note) {
            $notes[] = GraphInput::nonBlankString($note, "guaranteesAndLimitations.{$idx}");
        }

        $expStatus = $explorationStatus === null
            ? ($expComplete ? self::EXPLORATION_COMPLETED : self::EXPLORATION_NOT_REQUIRED)
            : GraphInput::nonBlankString($explorationStatus, 'explorationStatus');
        if (! isset(self::ALLOWED_EXPLORATION_STATUSES[$expStatus])) {
            throw new InvalidArgumentException("Invalid explorationStatus '{$expStatus}'.");
        }

        $resTrunc = GraphInput::strictBool($resultsTruncated, 'resultsTruncated');
        $srcTrunc = GraphInput::strictBool($sourceAnalysisTruncated, 'sourceAnalysisTruncated');
        $allResultsComplete = $allReturnedResultsComplete === null
            ? ($expStatus === self::EXPLORATION_COMPLETED && ! $resTrunc)
            : GraphInput::strictBool($allReturnedResultsComplete, 'allReturnedResultsComplete');
        $expReqSatisfied = $explorationRequirementsSatisfied === null
            ? $expComplete
            : GraphInput::strictBool($explorationRequirementsSatisfied, 'explorationRequirementsSatisfied');

        if ($srcComplete && $sourceAnalysisVerdict !== CoverageVerdict::DeclaredScopeCovered) {
            throw new InvalidArgumentException('sourceAnalysisCompleteForDeclaredScope requires DeclaredScopeCovered.');
        }
        if ($relCovered && (! $integrity || $requiredRelationCoverageVerdict !== CoverageVerdict::DeclaredScopeCovered)) {
            throw new InvalidArgumentException('requiredRelationScopeCovered requires inputGraphIntegrityPassed and DeclaredScopeCovered.');
        }
        if (! $integrity && ($expComplete || $expReqSatisfied)) {
            throw new InvalidArgumentException('explorationCompletedWithinDeclaredContract cannot be true when inputGraphIntegrityPassed is false.');
        }
        if ($expComplete !== $expReqSatisfied) {
            throw new InvalidArgumentException('explorationCompletedWithinDeclaredContract must match explorationRequirementsSatisfied.');
        }
        if ($expComplete && $expStatus !== self::EXPLORATION_COMPLETED) {
            throw new InvalidArgumentException('explorationCompletedWithinDeclaredContract=true requires explorationStatus=completed.');
        }
        if (! $expComplete && $expStatus === self::EXPLORATION_COMPLETED && ! $resTrunc) {
            throw new InvalidArgumentException('explorationStatus=completed without resultsTruncated requires explorationCompletedWithinDeclaredContract=true.');
        }
        if ($resTrunc && $allResultsComplete) {
            throw new InvalidArgumentException('allReturnedResultsComplete cannot be true when resultsTruncated is true.');
        }
        if ($allResultsComplete && $expStatus !== self::EXPLORATION_COMPLETED) {
            throw new InvalidArgumentException('allReturnedResultsComplete=true requires explorationStatus=completed.');
        }

        $this->inputGraphIntegrityPassed = $integrity;
        $this->sourceAnalysisVerdict = $sourceAnalysisVerdict;
        $this->sourceAnalysisCompleteForDeclaredScope = $srcComplete;
        $this->requiredRelationCoverageVerdict = $requiredRelationCoverageVerdict;
        $this->requiredRelationScopeCovered = $relCovered;
        $this->explorationCompletedWithinDeclaredContract = $expComplete;
        $this->explorationStatus = $expStatus;
        $this->allReturnedResultsComplete = $allResultsComplete;
        $this->explorationRequirementsSatisfied = $expReqSatisfied;
        $this->resultsTruncated = $resTrunc;
        $this->sourceAnalysisTruncated = $srcTrunc;
        $this->directNodeRepresentationAvailable = $directNode;
        $this->guaranteesAndLimitations = $notes;
        $this->realCodeRelationCompletenessProven = false;
        $this->realCodeIntentProven = false;
        $this->openWorldHypothesesExhaustive = false;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'level_a_input_graph_integrity_passed' => $this->inputGraphIntegrityPassed,
            'level_b_source_analysis_verdict' => $this->sourceAnalysisVerdict->value,
            'level_b_source_analysis_complete_for_declared_scope' => $this->sourceAnalysisCompleteForDeclaredScope,
            'level_b_required_relation_coverage_verdict' => $this->requiredRelationCoverageVerdict->value,
            'level_b_required_relation_scope_covered' => $this->requiredRelationScopeCovered,
            'level_c_exploration_status' => $this->explorationStatus,
            'level_c_all_returned_results_complete' => $this->allReturnedResultsComplete,
            'level_c_exploration_requirements_satisfied' => $this->explorationRequirementsSatisfied,
            'level_c_exploration_completed_within_declared_contract' => $this->explorationCompletedWithinDeclaredContract,
            'level_c_results_truncated' => $this->resultsTruncated,
            'level_c_source_analysis_truncated' => $this->sourceAnalysisTruncated,
            'direct_node_representation_available' => $this->directNodeRepresentationAvailable,
            'level_d_real_code_relation_completeness_proven' => $this->realCodeRelationCompletenessProven,
            'real_code_intent_proven' => $this->realCodeIntentProven,
            'open_world_hypotheses_exhaustive' => $this->openWorldHypothesesExhaustive,
            'guarantees_and_limitations' => $this->guaranteesAndLimitations,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Traversal;

use App\MosaicCode\Graph\CoverageVerdict;
use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\RelationType;
use InvalidArgumentException;

/**
 * Explicit four-level assurance separation for structural exploration (G1-P03-F1 / DVB):
 *
 * - Level A (`$inputGraphIntegrityPassed`): internal graph reference & schema integrity
 *   validated fresh via GraphValidator + DVB subject-binding checks.
 * - Level B (overall source vs query-relation scope):
 *   - Overall DVB verdict (`$sourceAnalysisVerdict`, `$sourceAnalysisCompleteForDeclaredScope`)
 *     carried from DVB without ever overwriting or upgrading.
 *   - Per-query requested relation coverage (`$queryRelationCoverage`, `$queryScopeCoverageVerdict`,
 *     `$queryRelationScopeCovered`) verifying whether EVERY allowedRelationType in the query was
 *     actually declared, analyzed, and verified.
 * - Level C (`$traversalCompletedWithinDeclaredContract`): whether exploration completed
 *   within the declared query/limits (never implies Level B or Level D).
 * - Level D (`$realCodeRelationCompletenessProven`): ALWAYS `false` — observed static-graph
 *   exploration never proves exhaustive real-code relationships or runtime causality.
 */
final readonly class TraversalAssurance
{
    public bool $inputGraphIntegrityPassed;

    public CoverageVerdict $sourceAnalysisVerdict;

    public bool $sourceAnalysisCompleteForDeclaredScope;

    public CoverageVerdict $queryScopeCoverageVerdict;

    public bool $queryRelationScopeCovered;

    /** @var array<string, RelationScopeCoverageStatus> */
    public array $queryRelationCoverage;

    public bool $traversalCompletedWithinDeclaredContract;

    public bool $realCodeRelationCompletenessProven;

    public bool $backwardCallsIncluded;

    /** @var list<string> */
    public array $guaranteesAndLimitations;

    /**
     * @param  array<string, RelationScopeCoverageStatus>  $queryRelationCoverage
     * @param  list<string>  $guaranteesAndLimitations
     */
    public function __construct(
        mixed $inputGraphIntegrityPassed,
        mixed $sourceAnalysisVerdict,
        mixed $sourceAnalysisCompleteForDeclaredScope,
        mixed $traversalCompletedWithinDeclaredContract,
        mixed $backwardCallsIncluded,
        mixed $guaranteesAndLimitations,
        mixed $queryScopeCoverageVerdict = null,
        mixed $queryRelationScopeCovered = null,
        mixed $queryRelationCoverage = [],
    ) {
        $integrity = GraphInput::strictBool($inputGraphIntegrityPassed, 'inputGraphIntegrityPassed');
        if (! $sourceAnalysisVerdict instanceof CoverageVerdict) {
            throw new InvalidArgumentException('sourceAnalysisVerdict must be an instance of CoverageVerdict.');
        }
        $sourceComplete = GraphInput::strictBool($sourceAnalysisCompleteForDeclaredScope, 'sourceAnalysisCompleteForDeclaredScope');
        $completed = GraphInput::strictBool($traversalCompletedWithinDeclaredContract, 'traversalCompletedWithinDeclaredContract');
        $backwardCalls = GraphInput::strictBool($backwardCallsIncluded, 'backwardCallsIncluded');

        if ($queryScopeCoverageVerdict === null) {
            $qVerdict = $sourceAnalysisVerdict;
        } elseif ($queryScopeCoverageVerdict instanceof CoverageVerdict) {
            $qVerdict = $queryScopeCoverageVerdict;
        } else {
            throw new InvalidArgumentException('queryScopeCoverageVerdict must be an instance of CoverageVerdict or null.');
        }

        $qCovered = $queryRelationScopeCovered === null
            ? ($sourceComplete && $integrity && $qVerdict === CoverageVerdict::DeclaredScopeCovered)
            : GraphInput::strictBool($queryRelationScopeCovered, 'queryRelationScopeCovered');

        // @phpstan-ignore function.alreadyNarrowedType (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($queryRelationCoverage)) {
            throw new InvalidArgumentException('queryRelationCoverage must be a map of RelationType name => RelationScopeCoverageStatus.');
        }

        $validRelationNames = [];
        foreach (RelationType::cases() as $case) {
            $validRelationNames[$case->name] = true;
        }

        /** @var array<string, RelationScopeCoverageStatus> $validatedRelCoverage */
        $validatedRelCoverage = [];
        foreach ($queryRelationCoverage as $relName => $status) {
            // @phpstan-ignore function.alreadyNarrowedType (runtime guard for untyped/coercive callers despite PHPDoc)
            if (! is_string($relName) || ! isset($validRelationNames[$relName])) {
                throw new InvalidArgumentException('queryRelationCoverage keys must be valid RelationType names.');
            }
            // @phpstan-ignore instanceof.alwaysTrue (runtime guard for untyped/coercive callers despite PHPDoc)
            if (! $status instanceof RelationScopeCoverageStatus) {
                throw new InvalidArgumentException("queryRelationCoverage.{$relName} must be an instance of RelationScopeCoverageStatus.");
            }
            $validatedRelCoverage[$relName] = $status;
        }
        ksort($validatedRelCoverage, SORT_STRING);

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($guaranteesAndLimitations) || ! array_is_list($guaranteesAndLimitations)) {
            throw new InvalidArgumentException('guaranteesAndLimitations must be a list of non-blank strings.');
        }

        $validatedNotes = [];
        foreach ($guaranteesAndLimitations as $idx => $note) {
            $validatedNotes[] = GraphInput::nonBlankString($note, "guaranteesAndLimitations.{$idx}");
        }

        // Semantic invariants preventing self-contradictory assurance objects.
        if ($sourceComplete && $sourceAnalysisVerdict !== CoverageVerdict::DeclaredScopeCovered) {
            throw new InvalidArgumentException('sourceAnalysisCompleteForDeclaredScope cannot be true unless sourceAnalysisVerdict is DeclaredScopeCovered.');
        }

        if ($qCovered && (! $integrity || $qVerdict !== CoverageVerdict::DeclaredScopeCovered)) {
            throw new InvalidArgumentException('queryRelationScopeCovered cannot be true unless inputGraphIntegrityPassed is true and queryScopeCoverageVerdict is DeclaredScopeCovered.');
        }

        if ($qCovered) {
            if ($validatedRelCoverage === []) {
                throw new InvalidArgumentException('queryRelationScopeCovered cannot be true when queryRelationCoverage is empty.');
            }
            foreach ($validatedRelCoverage as $relName => $status) {
                if ($status !== RelationScopeCoverageStatus::CoveredForDeclaredScope) {
                    throw new InvalidArgumentException("queryRelationScopeCovered cannot be true while relation '{$relName}' has status '{$status->value}'.");
                }
            }
        }

        if (! $integrity && $completed) {
            throw new InvalidArgumentException('traversalCompletedWithinDeclaredContract cannot be true when inputGraphIntegrityPassed is false.');
        }

        $this->inputGraphIntegrityPassed = $integrity;
        $this->sourceAnalysisVerdict = $sourceAnalysisVerdict;
        $this->sourceAnalysisCompleteForDeclaredScope = $sourceComplete;
        $this->queryScopeCoverageVerdict = $qVerdict;
        $this->queryRelationScopeCovered = $qCovered;
        $this->queryRelationCoverage = $validatedRelCoverage;
        $this->traversalCompletedWithinDeclaredContract = $completed;
        $this->backwardCallsIncluded = $backwardCalls;
        $this->guaranteesAndLimitations = $validatedNotes;
        $this->realCodeRelationCompletenessProven = false;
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
            'level_b_query_scope_coverage_verdict' => $this->queryScopeCoverageVerdict->value,
            'level_b_query_relation_scope_covered' => $this->queryRelationScopeCovered,
            'level_b_query_relation_coverage' => array_map(
                static fn (RelationScopeCoverageStatus $s): string => $s->value,
                $this->queryRelationCoverage,
            ),
            'level_c_traversal_completed_within_declared_contract' => $this->traversalCompletedWithinDeclaredContract,
            'level_d_real_code_relation_completeness_proven' => $this->realCodeRelationCompletenessProven,
            'backward_calls_included' => $this->backwardCallsIncluded,
            'guarantees_and_limitations' => $this->guaranteesAndLimitations,
        ];
    }
}

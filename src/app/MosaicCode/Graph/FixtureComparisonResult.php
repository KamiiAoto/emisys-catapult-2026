<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use InvalidArgumentException;

/**
 * Deterministic comparison result between a GraphResult/CoverageReport and an
 * independently authored synthetic ExpectedGraphFixture (G1-P02-B-F1).
 *
 * Construction is private so verified comparison states cannot be forged directly.
 *
 * Key invariants:
 * - Prerequisite integrity (Level A graph integrity, Snapshot consistency across graph,
 *   nodes, edges, ranges, coverage, manifest, and fixture, and non-failed/non-contradictory
 *   coverage) is ALWAYS enforced before a comparison can report `matched === true`.
 * - Partial (`FixtureMatchMode::Partial`) and Full (`FixtureMatchMode::Full`) matching are
 *   strictly separated: a Full match requires an independently supplied AnalysisTargetManifest
 *   and NEVER succeeds from a fixture's self-declaration alone.
 * - Matching a synthetic fixture NEVER proves real-code extraction completeness
 *   (`provesRealCodeCompleteness` is always `false`).
 */
final readonly class FixtureComparisonResult
{
    public bool $provesRealCodeCompleteness;

    /**
     * @param  list<string>  $missingStructures
     * @param  list<string>  $unexpectedStructures
     * @param  list<string>  $missingRelations
     * @param  list<string>  $unexpectedRelations
     * @param  list<string>  $missingParsedPaths
     * @param  list<string>  $unexpectedParsedPaths
     * @param  list<GraphDiagnostic>  $violations
     */
    private function __construct(
        public SnapshotId $snapshot,
        public VerificationSubjectBinding $subject,
        public FixtureMatchMode $appliedMatchMode,
        public bool $hasIndependentExpectedScope,
        public bool $matched,
        public bool $fullMatchEstablished,
        public array $missingStructures,
        public array $unexpectedStructures,
        public array $missingRelations,
        public array $unexpectedRelations,
        public array $missingParsedPaths,
        public array $unexpectedParsedPaths,
        public array $violations,
    ) {
        $this->provesRealCodeCompleteness = false;
    }

    public static function compare(
        mixed $graph,
        mixed $coverageReport,
        mixed $fixture,
        mixed $manifest = null,
    ): self {
        if (! $graph instanceof GraphResult) {
            throw new InvalidArgumentException('graph must be an instance of GraphResult.');
        }

        if (! $coverageReport instanceof CoverageReport) {
            throw new InvalidArgumentException('coverageReport must be an instance of CoverageReport.');
        }

        if (! $fixture instanceof ExpectedGraphFixture) {
            throw new InvalidArgumentException('fixture must be an instance of ExpectedGraphFixture.');
        }

        if ($manifest !== null && ! $manifest instanceof AnalysisTargetManifest) {
            throw new InvalidArgumentException('manifest must be an instance of AnalysisTargetManifest or null.');
        }

        $subject = VerificationSubjectBinding::forValidation($graph, $manifest, $coverageReport, $fixture);
        $hasIndependentScope = $manifest !== null;
        $isFullMode = $fixture->matchMode === FixtureMatchMode::Full;

        $violations = [];

        // 1. Prerequisite validation: shared manifest-independent consistency + optional manifest scope.
        /** @var array<string, string> $manifestInScopePaths */
        $manifestInScopePaths = [];
        $baseReport = null;

        if ($manifest !== null) {
            $baseReport = GraphVerificationReport::verify($graph, $manifest, $coverageReport, null);
            foreach ($baseReport->allViolations as $diag) {
                $violations[] = $diag;
            }

            foreach ($manifest->files as $entry) {
                if ($entry->scopeStatus === TargetScopeStatus::InScope) {
                    $manifestInScopePaths['p:'.$entry->logicalPath] = $entry->logicalPath;
                }
            }
        } else {
            // Direct compare() without an independent manifest: enforce the exact same
            // manifest-independent Level A, Snapshot, and internal Coverage consistency rules.
            $consistency = GraphCoverageConsistencyChecker::check(
                graph: $graph,
                coverageReport: $coverageReport,
                recordExpectedSnapshot: $graph->snapshot,
                recordSnapshotOwnerLabel: 'GraphResult',
                checkSourceRangeHashAgainstCoverage: true,
            );
            foreach ($consistency['referenceViolations'] as $diag) {
                $violations[] = $diag;
            }
            foreach ($consistency['coverageViolations'] as $diag) {
                $violations[] = $diag;
            }

            if ($coverageReport->claimedStatus === CoverageClaim::CompleteForDeclaredScope) {
                if ($consistency['parsedFileCount'] === 0) {
                    $violations[] = new GraphDiagnostic(
                        'empty_scope_completeness_claim',
                        'coverage.claimedStatus',
                        'Cannot certify CompleteForDeclaredScope without any Parsed FileCoverageRecord.',
                    );
                }

                if ($violations !== []) {
                    $violations[] = new GraphDiagnostic(
                        'unfounded_completeness_claim',
                        'coverage.claimedStatus',
                        'CompleteForDeclaredScope claim is not supported due to validation violations.',
                    );
                }
            }
        }

        // 1b. Unified fixture-comparison coverage prerequisites (identical with or without manifest).
        if ($coverageReport->claimedStatus === CoverageClaim::Failed) {
            $violations[] = new GraphDiagnostic(
                'fixture_prerequisite_failed_coverage',
                'coverage.claimedStatus',
                'Fixture comparison cannot succeed when CoverageReport claims Failed.',
            );
        }

        if ($coverageReport->truncated) {
            $violations[] = new GraphDiagnostic(
                'fixture_prerequisite_truncated_or_unresolved_coverage',
                'coverage.truncated',
                'Fixture comparison cannot succeed while CoverageReport is truncated.',
            );
        }

        if ($coverageReport->unresolvedReferenceCount > 0) {
            $violations[] = new GraphDiagnostic(
                'fixture_prerequisite_truncated_or_unresolved_coverage',
                'coverage.unresolvedReferenceCount',
                'Fixture comparison cannot succeed while CoverageReport has unresolved references.',
            );
        }

        foreach ($coverageReport->fileRecords as $index => $record) {
            if ($record->status === FileAnalysisStatus::Failed) {
                $violations[] = new GraphDiagnostic(
                    'fixture_prerequisite_failed_file_coverage',
                    "coverage.fileRecords.$index.status",
                    "Fixture comparison cannot succeed while file '{$record->logicalPath}' has Failed analysis status.",
                );
            }
        }

        foreach ($coverageReport->relationRecords as $index => $record) {
            $relName = $record->relationType->name;

            if ($record->status === RelationCoverageStatus::Failed) {
                $violations[] = new GraphDiagnostic(
                    'fixture_prerequisite_failed_relation_coverage',
                    "coverage.relationRecords.$index.status",
                    "Fixture comparison cannot succeed while relation '{$relName}' has Failed coverage status.",
                );
            }

            if ($record->truncated) {
                $violations[] = new GraphDiagnostic(
                    'fixture_prerequisite_truncated_relation_coverage',
                    "coverage.relationRecords.$index.truncated",
                    "Fixture comparison cannot succeed while relation '{$relName}' coverage is truncated.",
                );
            }

            if ($record->unresolvedReferenceCount > 0) {
                $violations[] = new GraphDiagnostic(
                    'fixture_prerequisite_unresolved_relation_coverage',
                    "coverage.relationRecords.$index.unresolvedReferenceCount",
                    "Fixture comparison cannot succeed while relation '{$relName}' has unresolved references.",
                );
            }
        }

        if ($isFullMode) {
            if ($manifest === null) {
                $violations[] = new GraphDiagnostic(
                    'missing_independent_expected_scope',
                    'fixture.matchMode',
                    'Full fixture comparison requires an independent AnalysisTargetManifest; a fixture cannot certify its own completeness.',
                );
            } elseif ($coverageReport->claimedStatus === CoverageClaim::Unestablished) {
                $violations[] = new GraphDiagnostic(
                    'fixture_prerequisite_unestablished_coverage_claim',
                    'coverage.claimedStatus',
                    'Full fixture comparison cannot succeed when CoverageReport claims Unestablished.',
                );
            } elseif ($manifestInScopePaths !== [] && $baseReport !== null && ! $baseReport->declaredScopeCoveragePassed) { // @phpstan-ignore notIdentical.alwaysTrue (defensive null guard after $manifest !== null branch)
                $violations[] = new GraphDiagnostic(
                    'fixture_prerequisite_incomplete_coverage_claim',
                    'coverage.claimedStatus',
                    'Full fixture comparison requires declared-scope coverage to be established for non-empty in-scope manifests.',
                );
            } elseif ($manifestInScopePaths === []) {
                foreach ($coverageReport->relationRecords as $index => $record) {
                    if ($record->status !== RelationCoverageStatus::CoveredForDeclaredScope) {
                        $violations[] = new GraphDiagnostic(
                            'fixture_prerequisite_incomplete_coverage_claim',
                            "coverage.relationRecords.$index.status",
                            "Full fixture comparison cannot succeed while relation '{$record->relationType->name}' has status '{$record->status->value}'.",
                        );
                    }
                }
            }
        }

        // 2. Fixture snapshot binding check.
        if (! $graph->snapshot->equals($fixture->snapshot)) {
            $violations[] = new GraphDiagnostic(
                'fixture_snapshot_mismatch',
                'fixture.snapshot',
                'ExpectedGraphFixture snapshot does not match GraphResult snapshot.',
            );
        }

        // 3. Structure comparison (exact multiset in Full mode; subset inclusion in Partial mode).
        $expectedStructures = [];
        foreach ($fixture->structures as $item) {
            $sig = $item->signature();
            $expectedStructures[$sig] = ($expectedStructures[$sig] ?? 0) + 1;
        }

        $actualStructures = [];
        foreach ($graph->nodes as $node) {
            // Never credit foreign-snapshot nodes or source ranges as matching local expectations.
            if (! $graph->snapshot->equals($node->reference->snapshot)) {
                continue;
            }
            if ($node->source !== null && ! $graph->snapshot->equals($node->source->snapshot)) {
                continue;
            }

            $sig = ExpectedStructure::signatureForNode($node);
            $actualStructures[$sig] = ($actualStructures[$sig] ?? 0) + 1;
        }

        [$missingStructures, $unexpectedStructures] = self::diffMultiset($expectedStructures, $actualStructures);
        foreach ($missingStructures as $index => $sig) {
            $violations[] = new GraphDiagnostic(
                'missing_expected_structure',
                "fixture.structures.$index",
                "Expected structure not found in graph: $sig",
            );
        }
        if ($isFullMode) {
            foreach ($unexpectedStructures as $index => $sig) {
                $violations[] = new GraphDiagnostic(
                    'unexpected_structure',
                    "graph.nodes.unexpected.$index",
                    "Unexpected structure present in graph: $sig",
                );
            }
        }

        // 4. Relation comparison (exact multiset in Full mode; subset inclusion in Partial mode).
        $expectedRelations = [];
        foreach ($fixture->relations as $item) {
            $sig = $item->signature();
            $expectedRelations[$sig] = ($expectedRelations[$sig] ?? 0) + 1;
        }

        $actualRelations = [];
        foreach ($graph->edges as $edge) {
            // Never credit foreign-snapshot edges or call-sites as matching local expectations.
            if (! $graph->snapshot->equals($edge->source->snapshot) || ! $graph->snapshot->equals($edge->target->snapshot)) {
                continue;
            }
            if ($edge->site !== null && ! $graph->snapshot->equals($edge->site->snapshot)) {
                continue;
            }

            $sig = ExpectedRelation::signatureForEdge($edge);
            $actualRelations[$sig] = ($actualRelations[$sig] ?? 0) + 1;
        }

        [$missingRelations, $unexpectedRelations] = self::diffMultiset($expectedRelations, $actualRelations);
        foreach ($missingRelations as $index => $sig) {
            $violations[] = new GraphDiagnostic(
                'missing_expected_relation',
                "fixture.relations.$index",
                "Expected relation not found in graph: $sig",
            );
        }
        if ($isFullMode) {
            foreach ($unexpectedRelations as $index => $sig) {
                $violations[] = new GraphDiagnostic(
                    'unexpected_relation',
                    "graph.edges.unexpected.$index",
                    "Unexpected relation present in graph: $sig",
                );
            }
        }

        // 5. Parsed file path comparison (distinguishing Full vs Partial and checking against manifest InScope).
        /** @var array<string, list<FileCoverageRecord>> $recordsByPath */
        $recordsByPath = [];
        foreach ($coverageReport->fileRecords as $record) {
            $recordsByPath['p:'.$record->logicalPath][] = $record;
        }

        /** @var array<string, string> $actualParsedPaths */
        $actualParsedPaths = [];
        foreach ($recordsByPath as $exactKey => $records) {
            if (count($records) !== 1) {
                continue;
            }
            $only = $records[0];
            if ($only->status === FileAnalysisStatus::Parsed && $only->snapshot->equals($graph->snapshot)) {
                $actualParsedPaths[$exactKey] = $only->logicalPath;
            }
        }

        /** @var array<string, string> $expectedParsedMap */
        $expectedParsedMap = [];
        $missingParsedPaths = [];
        foreach ($fixture->expectedParsedPaths as $index => $expectedPath) {
            $exactKey = 'p:'.$expectedPath;
            if (isset($expectedParsedMap[$exactKey])) {
                $violations[] = new GraphDiagnostic(
                    'duplicate_expected_parsed_file',
                    "fixture.expectedParsedPaths.$index",
                    "Duplicate expected parsed path '$expectedPath' in ExpectedGraphFixture.",
                );

                continue;
            }
            $expectedParsedMap[$exactKey] = $expectedPath;

            if (! isset($actualParsedPaths[$exactKey])) {
                $missingParsedPaths[] = $expectedPath;
                $violations[] = new GraphDiagnostic(
                    'missing_expected_parsed_file',
                    "fixture.expectedParsedPaths.$index",
                    "Expected parsed coverage record missing for logical path '$expectedPath'.",
                );
            }
        }

        $unexpectedParsedPaths = [];
        foreach ($actualParsedPaths as $exactKey => $actualPath) {
            if (! isset($expectedParsedMap[$exactKey])) {
                $unexpectedParsedPaths[] = $actualPath;
            }
        }

        if ($isFullMode) {
            foreach ($unexpectedParsedPaths as $index => $actualPath) {
                $violations[] = new GraphDiagnostic(
                    'unexpected_parsed_file',
                    "coverage.fileRecords.unexpected.$index",
                    "Parsed file '$actualPath' is missing from ExpectedGraphFixture::expectedParsedPaths in Full match mode.",
                );
            }

            if ($manifest !== null) {
                foreach ($manifestInScopePaths as $exactKey => $scopePath) {
                    if (! isset($expectedParsedMap[$exactKey])) {
                        $violations[] = new GraphDiagnostic(
                            'missing_expected_scope_file',
                            GraphInput::diagnosticPath('fixture.expectedParsedPaths', $scopePath),
                            "In-scope manifest file '$scopePath' is omitted from ExpectedGraphFixture::expectedParsedPaths in Full match mode.",
                        );
                    }
                }

                foreach ($expectedParsedMap as $exactKey => $expectedPath) {
                    if (! isset($manifestInScopePaths[$exactKey])) {
                        $violations[] = new GraphDiagnostic(
                            'unexpected_expected_scope_file',
                            GraphInput::diagnosticPath('fixture.expectedParsedPaths', $expectedPath),
                            "Expected parsed path '$expectedPath' is not declared InScope in AnalysisTargetManifest.",
                        );
                    }
                }
            }
        }

        $violations = self::deduplicateDiagnostics($violations);
        $matched = $violations === [];
        $fullMatchEstablished = $matched && $isFullMode && $hasIndependentScope;

        return new self(
            snapshot: $graph->snapshot,
            subject: $subject,
            appliedMatchMode: $fixture->matchMode,
            hasIndependentExpectedScope: $hasIndependentScope,
            matched: $matched,
            fullMatchEstablished: $fullMatchEstablished,
            missingStructures: $missingStructures,
            unexpectedStructures: $unexpectedStructures,
            missingRelations: $missingRelations,
            unexpectedRelations: $unexpectedRelations,
            missingParsedPaths: $missingParsedPaths,
            unexpectedParsedPaths: $unexpectedParsedPaths,
            violations: $violations,
        );
    }

    public function appliesTo(
        GraphResult $graph,
        CoverageReport $coverageReport,
        ExpectedGraphFixture $fixture,
        ?AnalysisTargetManifest $manifest = null,
    ): bool {
        return $this->subject->matches($graph, $manifest, $coverageReport, $fixture);
    }

    public function isMatchedFor(
        GraphResult $graph,
        CoverageReport $coverageReport,
        ExpectedGraphFixture $fixture,
        ?AnalysisTargetManifest $manifest = null,
    ): bool {
        return $this->matched && $this->appliesTo($graph, $coverageReport, $fixture, $manifest);
    }

    public function isFullMatchFor(
        GraphResult $graph,
        AnalysisTargetManifest $manifest,
        CoverageReport $coverageReport,
        ExpectedGraphFixture $fixture,
    ): bool {
        return $this->fullMatchEstablished && $this->appliesTo($graph, $coverageReport, $fixture, $manifest);
    }

    /**
     * @param  array<string, int>  $expected
     * @param  array<string, int>  $actual
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function diffMultiset(array $expected, array $actual): array
    {
        $missing = [];
        foreach ($expected as $sig => $expCount) {
            $diff = $expCount - ($actual[$sig] ?? 0);
            for ($i = 0; $i < $diff; $i++) {
                $missing[] = $sig;
            }
        }

        $unexpected = [];
        foreach ($actual as $sig => $actCount) {
            $diff = $actCount - ($expected[$sig] ?? 0);
            for ($i = 0; $i < $diff; $i++) {
                $unexpected[] = $sig;
            }
        }

        return [$missing, $unexpected];
    }

    /**
     * @param  list<GraphDiagnostic>  $diagnostics
     * @return list<GraphDiagnostic>
     */
    private static function deduplicateDiagnostics(array $diagnostics): array
    {
        $seen = [];
        $unique = [];
        foreach ($diagnostics as $diag) {
            $key = $diag->code."\0".$diag->path."\0".$diag->message;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $diag;
        }

        return $unique;
    }
}

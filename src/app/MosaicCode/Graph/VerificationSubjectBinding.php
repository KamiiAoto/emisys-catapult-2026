<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

/**
 * Deterministic binding identifying the exact inputs evaluated to produce a
 * GraphVerificationReport or FixtureComparisonResult (G1-P02-B-F1).
 *
 * Prevents silent reuse of a verified result across a different GraphResult,
 * AnalysisTargetManifest, CoverageReport, ExpectedGraphFixture, or match mode,
 * even when both share the same SnapshotId.
 *
 * HASH NORMALIZATION & LIMITATIONS:
 * - Each digest is a SHA-256 hex digest over canonical JSON of the DTO's immutable
 *   fields in their exact list order (no sorting, no whitespace/EOL normalization).
 * - Every raw string field is encoded with `bin2hex()` prior to JSON serialization
 *   so arbitrary byte sequences (including non-UTF-8 paths) remain strictly injective
 *   and never fail JSON encoding.
 * - These digests are internal subject-binding identifiers ONLY; digest equality
 *   NEVER proves external authenticity or real-code semantic completeness.
 */
final readonly class VerificationSubjectBinding
{
    private function __construct(
        public SnapshotId $snapshot,
        public string $graphDigest,
        public ?string $manifestDigest,
        public string $coverageDigest,
        public ?string $fixtureDigest,
        public ?FixtureMatchMode $appliedFixtureMatchMode,
        public bool $independentExpectedScopeProvided,
    ) {}

    public static function forValidation(
        GraphResult $graph,
        ?AnalysisTargetManifest $manifest,
        CoverageReport $coverageReport,
        ?ExpectedGraphFixture $expectedFixture = null,
    ): self {
        return new self(
            snapshot: $graph->snapshot,
            graphDigest: self::digestGraph($graph),
            manifestDigest: $manifest !== null ? self::digestManifest($manifest) : null,
            coverageDigest: self::digestCoverage($coverageReport),
            fixtureDigest: $expectedFixture !== null ? self::digestFixture($expectedFixture) : null,
            appliedFixtureMatchMode: $expectedFixture?->matchMode,
            independentExpectedScopeProvided: $manifest !== null,
        );
    }

    public function matches(
        GraphResult $graph,
        ?AnalysisTargetManifest $manifest,
        CoverageReport $coverageReport,
        ?ExpectedGraphFixture $expectedFixture = null,
    ): bool {
        return $this->equals(self::forValidation($graph, $manifest, $coverageReport, $expectedFixture));
    }

    public function matchesGraph(GraphResult $graph): bool
    {
        return $this->snapshot->equals($graph->snapshot)
            && hash_equals($this->graphDigest, self::digestGraph($graph));
    }

    public function matchesManifest(?AnalysisTargetManifest $manifest): bool
    {
        if ($this->manifestDigest === null || $manifest === null) {
            return $this->manifestDigest === null && $manifest === null;
        }

        return hash_equals($this->manifestDigest, self::digestManifest($manifest));
    }

    public function matchesCoverage(CoverageReport $coverageReport): bool
    {
        return hash_equals($this->coverageDigest, self::digestCoverage($coverageReport));
    }

    public function matchesFixture(?ExpectedGraphFixture $expectedFixture): bool
    {
        if ($this->fixtureDigest === null || $expectedFixture === null) {
            return $this->fixtureDigest === null && $expectedFixture === null;
        }

        return $this->appliedFixtureMatchMode === $expectedFixture->matchMode
            && hash_equals($this->fixtureDigest, self::digestFixture($expectedFixture));
    }

    public function equals(self $other): bool
    {
        $manifestEqual = ($this->manifestDigest === null && $other->manifestDigest === null)
            || ($this->manifestDigest !== null && $other->manifestDigest !== null && hash_equals($this->manifestDigest, $other->manifestDigest));

        $fixtureEqual = ($this->fixtureDigest === null && $other->fixtureDigest === null)
            || ($this->fixtureDigest !== null && $other->fixtureDigest !== null && hash_equals($this->fixtureDigest, $other->fixtureDigest));

        return $this->snapshot->equals($other->snapshot)
            && hash_equals($this->graphDigest, $other->graphDigest)
            && $manifestEqual
            && hash_equals($this->coverageDigest, $other->coverageDigest)
            && $fixtureEqual
            && $this->appliedFixtureMatchMode === $other->appliedFixtureMatchMode
            && $this->independentExpectedScopeProvided === $other->independentExpectedScopeProvided;
    }

    private static function digestGraph(GraphResult $graph): string
    {
        return self::hashPayload([
            'kind' => 'graph_result_v1',
            'snapshot' => self::encodeSnapshot($graph->snapshot),
            'coverage' => $graph->coverage->name,
            'nodes' => array_map(
                static fn (StructureNode $n): array => [
                    'reference' => [
                        'snapshot' => self::encodeSnapshot($n->reference->snapshot),
                        'nodeId' => bin2hex($n->reference->nodeId),
                    ],
                    'type' => $n->type->name,
                    'source' => self::encodeRange($n->source),
                ],
                $graph->nodes,
            ),
            'edges' => array_map(
                static fn (TypedEdge $e): array => [
                    'id' => bin2hex($e->id),
                    'source' => [
                        'snapshot' => self::encodeSnapshot($e->source->snapshot),
                        'nodeId' => bin2hex($e->source->nodeId),
                    ],
                    'target' => [
                        'snapshot' => self::encodeSnapshot($e->target->snapshot),
                        'nodeId' => bin2hex($e->target->nodeId),
                    ],
                    'type' => $e->type->name,
                    'site' => self::encodeRange($e->site),
                ],
                $graph->edges,
            ),
        ]);
    }

    private static function digestManifest(AnalysisTargetManifest $manifest): string
    {
        return self::hashPayload([
            'kind' => 'analysis_target_manifest_v1',
            'snapshot' => self::encodeSnapshot($manifest->snapshot),
            'externallyAuthenticated' => $manifest->externallyAuthenticated,
            'declaredStructureTypes' => array_map(
                static fn (StructureType $t): string => $t->name,
                $manifest->declaredStructureTypes,
            ),
            'declaredRelationTypes' => array_map(
                static fn (RelationType $t): string => $t->name,
                $manifest->declaredRelationTypes,
            ),
            'files' => array_map(
                static fn (ManifestFileEntry $f): array => [
                    'snapshot' => self::encodeSnapshot($f->snapshot),
                    'logicalPath' => bin2hex($f->logicalPath),
                    'contentSha256' => $f->contentSha256,
                    'lineCount' => $f->lineCount,
                    'scopeStatus' => $f->scopeStatus->value,
                    'exclusionReason' => $f->exclusionReason !== null ? bin2hex($f->exclusionReason) : null,
                    'pathIdentityStatus' => $f->pathIdentityStatus->value,
                ],
                $manifest->files,
            ),
        ]);
    }

    private static function digestCoverage(CoverageReport $coverage): string
    {
        return self::hashPayload([
            'kind' => 'coverage_report_v1',
            'snapshot' => self::encodeSnapshot($coverage->snapshot),
            'claimedStatus' => $coverage->claimedStatus->value,
            'unresolvedReferenceCount' => $coverage->unresolvedReferenceCount,
            'truncated' => $coverage->truncated,
            'diagnostics' => array_map(
                static fn (string $d): string => bin2hex($d),
                $coverage->diagnostics,
            ),
            'fileRecords' => array_map(
                static fn (FileCoverageRecord $r): array => [
                    'snapshot' => self::encodeSnapshot($r->snapshot),
                    'logicalPath' => bin2hex($r->logicalPath),
                    'contentSha256' => $r->contentSha256,
                    'status' => $r->status->value,
                    'diagnosticReason' => $r->diagnosticReason !== null ? bin2hex($r->diagnosticReason) : null,
                ],
                $coverage->fileRecords,
            ),
            'relationRecords' => array_map(
                static fn (RelationCoverageRecord $r): array => [
                    'snapshot' => self::encodeSnapshot($r->snapshot),
                    'relationType' => $r->relationType->name,
                    'status' => $r->status->value,
                    'unresolvedReferenceCount' => $r->unresolvedReferenceCount,
                    'truncated' => $r->truncated,
                ],
                $coverage->relationRecords,
            ),
        ]);
    }

    private static function digestFixture(ExpectedGraphFixture $fixture): string
    {
        return self::hashPayload([
            'kind' => 'expected_graph_fixture_v1',
            'snapshot' => self::encodeSnapshot($fixture->snapshot),
            'matchMode' => $fixture->matchMode->value,
            'structures' => array_map(
                static fn (ExpectedStructure $s): array => [
                    'nodeId' => bin2hex($s->nodeId),
                    'type' => $s->type->name,
                    'logicalPath' => $s->logicalPath !== null ? bin2hex($s->logicalPath) : null,
                    'startLine' => $s->startLine,
                    'endLine' => $s->endLine,
                ],
                $fixture->structures,
            ),
            'relations' => array_map(
                static fn (ExpectedRelation $r): array => [
                    'sourceNodeId' => bin2hex($r->sourceNodeId),
                    'targetNodeId' => bin2hex($r->targetNodeId),
                    'type' => $r->type->name,
                    'sitePath' => $r->sitePath !== null ? bin2hex($r->sitePath) : null,
                    'siteStartLine' => $r->siteStartLine,
                    'siteEndLine' => $r->siteEndLine,
                ],
                $fixture->relations,
            ),
            'expectedParsedPaths' => array_map(
                static fn (string $p): string => bin2hex($p),
                $fixture->expectedParsedPaths,
            ),
        ]);
    }

    /**
     * @return array{projectId: string, importId: string, runId: string, revision: string, rootPath: string}
     */
    private static function encodeSnapshot(SnapshotId $snapshot): array
    {
        return [
            'projectId' => bin2hex($snapshot->projectId),
            'importId' => bin2hex($snapshot->importId),
            'runId' => bin2hex($snapshot->runId),
            'revision' => bin2hex($snapshot->revision),
            'rootPath' => bin2hex($snapshot->rootPath),
        ];
    }

    /**
     * @return array{snapshot: array{projectId: string, importId: string, runId: string, revision: string, rootPath: string}, path: string, startLine: int, endLine: int, contentSha256: ?string}|null
     */
    private static function encodeRange(?SourceRange $range): ?array
    {
        if ($range === null) {
            return null;
        }

        return [
            'snapshot' => self::encodeSnapshot($range->snapshot),
            'path' => bin2hex($range->path),
            'startLine' => $range->startLine,
            'endLine' => $range->endLine,
            'contentSha256' => $range->contentSha256,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function hashPayload(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }
}

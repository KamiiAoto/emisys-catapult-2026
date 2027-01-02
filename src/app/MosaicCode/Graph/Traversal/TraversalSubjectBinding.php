<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Traversal;

use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\Extractor\UnresolvedReference;
use App\MosaicCode\Graph\FileCoverageRecord;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphVerificationReport;
use App\MosaicCode\Graph\ManifestFileEntry;
use App\MosaicCode\Graph\RelationCoverageRecord;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureNode;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\TypedEdge;
use InvalidArgumentException;
use WeakMap;

/**
 * Cryptographic subject binding tying a TraversalResult to the exact canonical graph,
 * SnapshotId, full analysis evidence envelope (verificationReport, coverageReport, manifest,
 * unresolvedReferences, sourceAnalysisTruncated), and TraversalQuery including all limits (G1-P03-F1).
 *
 * Notes:
 * - `graphSubjectValid` distinguishes Level A valid graphs from malformed/duplicate-ID inputs
 *   (digests on invalid graphs never carry verified-subject guarantees).
 * - SHA-256 digest equality is a practical integrity check, not a mathematical proof of collision absence.
 */
final readonly class TraversalSubjectBinding
{
    private function __construct(
        public SnapshotId $snapshot,
        public bool $graphSubjectValid,
        public string $canonicalGraphDigest,
        public ?string $verificationGraphDigest,
        public ?string $manifestDigest,
        public ?string $coverageDigest,
        public string $evidenceDigest,
        public string $queryDigest,
    ) {}

    public static function create(
        mixed $input,
        mixed $query,
        bool $graphSubjectValid = true,
    ): self {
        if (! $input instanceof TraversalInput) {
            throw new InvalidArgumentException('input must be an instance of TraversalInput.');
        }

        if (! $query instanceof TraversalQuery) {
            throw new InvalidArgumentException('query must be an instance of TraversalQuery.');
        }

        $verificationBinding = $input->verificationReport?->subject;

        return new self(
            snapshot: $input->graph->snapshot,
            graphSubjectValid: $graphSubjectValid,
            canonicalGraphDigest: self::digestCanonicalGraph($input->graph),
            verificationGraphDigest: $verificationBinding?->graphDigest,
            manifestDigest: $verificationBinding?->manifestDigest,
            coverageDigest: $verificationBinding?->coverageDigest,
            evidenceDigest: self::digestEvidence($input),
            queryDigest: self::digestQuery($query),
        );
    }

    public function matchesGraph(GraphResult $graph): bool
    {
        return $this->graphSubjectValid
            && $this->snapshot->equals($graph->snapshot)
            && hash_equals($this->canonicalGraphDigest, self::digestCanonicalGraph($graph));
    }

    public function matchesInput(TraversalInput $input): bool
    {
        if (! $this->matchesGraph($input->graph)) {
            return false;
        }

        $vBinding = $input->verificationReport?->subject;

        return self::nullableHashEquals($this->verificationGraphDigest, $vBinding?->graphDigest)
            && self::nullableHashEquals($this->manifestDigest, $vBinding?->manifestDigest)
            && self::nullableHashEquals($this->coverageDigest, $vBinding?->coverageDigest)
            && hash_equals($this->evidenceDigest, self::digestEvidence($input));
    }

    public function equals(self $other): bool
    {
        return $this->snapshot->equals($other->snapshot)
            && $this->graphSubjectValid === $other->graphSubjectValid
            && hash_equals($this->canonicalGraphDigest, $other->canonicalGraphDigest)
            && self::nullableHashEquals($this->verificationGraphDigest, $other->verificationGraphDigest)
            && self::nullableHashEquals($this->manifestDigest, $other->manifestDigest)
            && self::nullableHashEquals($this->coverageDigest, $other->coverageDigest)
            && hash_equals($this->evidenceDigest, $other->evidenceDigest)
            && hash_equals($this->queryDigest, $other->queryDigest);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'snapshot' => [
                'project_id' => $this->snapshot->projectId,
                'import_id' => $this->snapshot->importId,
                'run_id' => $this->snapshot->runId,
                'revision' => $this->snapshot->revision,
                'root_path' => $this->snapshot->rootPath,
            ],
            'graph_subject_valid' => $this->graphSubjectValid,
            'canonical_graph_digest' => $this->canonicalGraphDigest,
            'verification_graph_digest' => $this->verificationGraphDigest,
            'manifest_digest' => $this->manifestDigest,
            'coverage_digest' => $this->coverageDigest,
            'evidence_digest' => $this->evidenceDigest,
            'query_digest' => $this->queryDigest,
        ];
    }

    private static function digestCanonicalGraph(GraphResult $graph): string
    {
        // Per-instance cache keyed strictly by GraphResult object identity.
        // Safe because GraphResult and its nested value objects are final readonly and deeply immutable.
        /** @var WeakMap<GraphResult, string>|null $cache */
        static $cache = null;
        $cache ??= new WeakMap;
        if (isset($cache[$graph])) {
            return $cache[$graph];
        }

        $encodedNodes = array_map(
            static fn (StructureNode $n): array => [
                'nodeId' => bin2hex($n->reference->nodeId),
                'snapshot' => self::encodeSnapshot($n->reference->snapshot),
                'type' => $n->type->name,
                'source' => self::encodeRange($n->source),
            ],
            $graph->nodes,
        );
        usort($encodedNodes, static function (array $a, array $b): int {
            $c = strcmp($a['nodeId'], $b['nodeId']);
            if ($c !== 0) {
                return $c;
            }

            return strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR));
        });

        $encodedEdges = array_map(
            static fn (TypedEdge $e): array => [
                'id' => bin2hex($e->id),
                'source' => bin2hex($e->source->nodeId),
                'sourceSnapshot' => self::encodeSnapshot($e->source->snapshot),
                'target' => bin2hex($e->target->nodeId),
                'targetSnapshot' => self::encodeSnapshot($e->target->snapshot),
                'type' => $e->type->name,
                'site' => self::encodeRange($e->site),
            ],
            $graph->edges,
        );
        usort($encodedEdges, static function (array $a, array $b): int {
            $c = strcmp($a['id'], $b['id']);
            if ($c !== 0) {
                return $c;
            }

            return strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR));
        });

        $digest = hash('sha256', json_encode([
            'kind' => 'traversal_canonical_graph_v2',
            'snapshot' => self::encodeSnapshot($graph->snapshot),
            'coverage' => $graph->coverage->name,
            'nodes' => $encodedNodes,
            'edges' => $encodedEdges,
        ], JSON_THROW_ON_ERROR));

        $cache[$graph] = $digest;

        return $digest;
    }

    private static function digestEvidence(TraversalInput $input): string
    {
        $unresolved = array_map(
            static fn (UnresolvedReference $u): array => [
                'path' => bin2hex($u->path),
                'line' => $u->line,
                'reason' => bin2hex($u->reason),
                'expression' => bin2hex($u->expression),
            ],
            $input->unresolvedReferences,
        );
        usort($unresolved, static function (array $a, array $b): int {
            return strcmp($a['path'], $b['path'])
                ?: ($a['line'] <=> $b['line'])
                ?: strcmp($a['reason'], $b['reason'])
                ?: strcmp($a['expression'], $b['expression']);
        });

        return hash('sha256', json_encode([
            'kind' => 'traversal_evidence_v1',
            'verificationReport' => self::encodeVerificationReport($input->verificationReport),
            'coverageReport' => self::encodeCoverageReport($input->coverageReport),
            'manifest' => self::encodeManifest($input->manifest),
            'unresolvedReferences' => $unresolved,
            'explicitSourceAnalysisTruncated' => $input->explicitSourceAnalysisTruncated,
            'effectiveSourceAnalysisTruncated' => $input->sourceAnalysisTruncated,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function encodeVerificationReport(?GraphVerificationReport $report): ?array
    {
        if ($report === null) {
            return null;
        }

        return [
            'snapshot' => self::encodeSnapshot($report->snapshot),
            'subject' => [
                'graphDigest' => $report->subject->graphDigest,
                'manifestDigest' => $report->subject->manifestDigest,
                'coverageDigest' => $report->subject->coverageDigest,
                'fixtureDigest' => $report->subject->fixtureDigest,
            ],
            'referenceIntegrityPassed' => $report->referenceIntegrityPassed,
            'manifestInternallyConsistent' => $report->manifestInternallyConsistent,
            'declaredScopeCoveragePassed' => $report->declaredScopeCoveragePassed,
            'coverageVerdict' => $report->coverageVerdict->value,
            'violationCount' => count($report->allViolations),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function encodeCoverageReport(?CoverageReport $report): ?array
    {
        if ($report === null) {
            return null;
        }

        $files = array_map(
            static fn (FileCoverageRecord $r): array => [
                'snapshot' => self::encodeSnapshot($r->snapshot),
                'logicalPath' => bin2hex($r->logicalPath),
                'contentSha256' => $r->contentSha256,
                'status' => $r->status->value,
                'diagnosticReason' => $r->diagnosticReason === null ? null : bin2hex($r->diagnosticReason),
            ],
            $report->fileRecords,
        );
        usort($files, static fn (array $a, array $b): int => strcmp($a['logicalPath'], $b['logicalPath']) ?: strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));

        $relations = array_map(
            static fn (RelationCoverageRecord $r): array => [
                'snapshot' => self::encodeSnapshot($r->snapshot),
                'relationType' => $r->relationType->name,
                'status' => $r->status->value,
                'unresolvedReferenceCount' => $r->unresolvedReferenceCount,
                'truncated' => $r->truncated,
            ],
            $report->relationRecords,
        );
        usort($relations, static fn (array $a, array $b): int => strcmp($a['relationType'], $b['relationType']) ?: strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));

        $diags = array_map(static fn (string $d): string => bin2hex($d), $report->diagnostics);
        sort($diags, SORT_STRING);

        return [
            'snapshot' => self::encodeSnapshot($report->snapshot),
            'claimedStatus' => $report->claimedStatus->value,
            'fileRecords' => $files,
            'relationRecords' => $relations,
            'unresolvedReferenceCount' => $report->unresolvedReferenceCount,
            'truncated' => $report->truncated,
            'diagnostics' => $diags,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function encodeManifest(?AnalysisTargetManifest $manifest): ?array
    {
        if ($manifest === null) {
            return null;
        }

        $files = array_map(
            static fn (ManifestFileEntry $f): array => [
                'snapshot' => self::encodeSnapshot($f->snapshot),
                'logicalPath' => bin2hex($f->logicalPath),
                'contentSha256' => $f->contentSha256,
                'lineCount' => $f->lineCount,
                'scopeStatus' => $f->scopeStatus->value,
                'exclusionReason' => $f->exclusionReason === null ? null : bin2hex($f->exclusionReason),
                'pathIdentityStatus' => $f->pathIdentityStatus->value,
            ],
            $manifest->files,
        );
        usort($files, static fn (array $a, array $b): int => strcmp($a['logicalPath'], $b['logicalPath']) ?: strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));

        $structTypes = array_map(static fn (StructureType $t): string => $t->name, $manifest->declaredStructureTypes);
        sort($structTypes, SORT_STRING);

        $relTypes = array_map(static fn (RelationType $t): string => $t->name, $manifest->declaredRelationTypes);
        sort($relTypes, SORT_STRING);

        return [
            'snapshot' => self::encodeSnapshot($manifest->snapshot),
            'files' => $files,
            'declaredStructureTypes' => $structTypes,
            'declaredRelationTypes' => $relTypes,
            'externallyAuthenticated' => $manifest->externallyAuthenticated,
        ];
    }

    private static function digestQuery(TraversalQuery $query): string
    {
        return hash('sha256', json_encode([
            'kind' => 'traversal_query_v1',
            'mode' => $query->mode->value,
            'start' => [
                'snapshot' => self::encodeSnapshot($query->start->snapshot),
                'nodeId' => bin2hex($query->start->nodeId),
            ],
            'target' => $query->target === null ? null : [
                'snapshot' => self::encodeSnapshot($query->target->snapshot),
                'nodeId' => bin2hex($query->target->nodeId),
            ],
            'direction' => $query->direction->value,
            'allowedRelationTypes' => array_map(static fn (RelationType $r): string => $r->name, $query->allowedRelationTypes),
            'limits' => $query->limits->toArray(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{projectId: string, importId: string, runId: string, revision: string, rootPath: string}
     */
    private static function encodeSnapshot(SnapshotId $s): array
    {
        return [
            'projectId' => bin2hex($s->projectId),
            'importId' => bin2hex($s->importId),
            'runId' => bin2hex($s->runId),
            'revision' => bin2hex($s->revision),
            'rootPath' => bin2hex($s->rootPath),
        ];
    }

    /**
     * @return array<string, mixed>|null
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

    private static function nullableHashEquals(?string $a, ?string $b): bool
    {
        if ($a === null || $b === null) {
            return $a === null && $b === null;
        }

        return hash_equals($a, $b);
    }
}

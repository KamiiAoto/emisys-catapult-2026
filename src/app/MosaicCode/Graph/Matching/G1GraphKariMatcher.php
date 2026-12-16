<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Matching;

use App\MosaicCode\Graph\Extractor\PhpGraphExtractionResult;
use App\MosaicCode\Graph\FileAnalysisStatus;
use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\GraphScopeValidator;
use App\MosaicCode\Graph\GraphVerificationReport;
use App\MosaicCode\Graph\ManifestFileEntry;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\StructureType;
use InvalidArgumentException;

/**
 * Standalone G2 matcher adapter bridging G1's existing DTOs and validators
 * (`PhpGraphExtractionResult`, `GraphScopeValidator`, `SnapshotId`, `StructureNode`,
 * `AnalysisTargetManifest`, `CoverageReport`) directly to `KariNodeMatcher`.
 *
 * Does NOT define a competing graph format, does NOT persist to DB (G6 scope),
 * and does NOT finalize the undecided formal manifest contract (`manifest_sha256` stays `null`).
 *
 * @phpstan-import-type MatchedNodeSummary from KariMatchReport
 */
final class G1GraphKariMatcher
{
    private readonly KariNodeMatcher $matcher;

    private readonly PhpGraphExtractionResult $extraction;

    private readonly GraphVerificationReport $reverifiedReport;

    /** @var array<string, MatchedNodeSummary> */
    private readonly array $nodeSummariesById;

    /**
     * @param  array<string, string>  $sourceBytesByPath  Raw unmodified source bytes keyed by relative path
     */
    public function __construct(
        PhpGraphExtractionResult $extraction,
        SnapshotId $sourceSnapshot,
        array $sourceBytesByPath,
        ?GraphScopeValidator $scopeValidator = null,
    ) {
        if (! $extraction->snapshot->equals($sourceSnapshot)) {
            throw new InvalidArgumentException('source_snapshot_mismatch');
        }

        GraphInput::sha256Hex($extraction->manifestSha256, 'analysisManifestSha256');

        if (! $extraction->verificationReport->appliesTo(
            $extraction->graph,
            $extraction->manifest,
            $extraction->coverageReport,
        )) {
            throw new InvalidArgumentException('verification_subject_mismatch');
        }

        $validator = $scopeValidator ?? new GraphScopeValidator;
        $reverified = $validator->validate(
            $extraction->graph,
            $extraction->manifest,
            $extraction->coverageReport,
        );

        if (! $reverified->referenceIntegrityPassed || $reverified->allViolations !== []) {
            throw new InvalidArgumentException('invalid_g1_graph');
        }

        /** @var array<string, ManifestFileEntry> $manifestByPath */
        $manifestByPath = [];
        /** @var array<string, string> $fileSha256 */
        $fileSha256 = [];
        foreach ($extraction->manifest->files as $entry) {
            $manifestByPath[$entry->logicalPath] = $entry;
            $fileSha256[$entry->logicalPath] = $entry->contentSha256;
        }

        /** @var array<string, string> $scope */
        $scope = [];
        foreach ($extraction->coverageReport->fileRecords as $record) {
            $path = $record->logicalPath;
            if ($record->status === FileAnalysisStatus::Parsed) {
                // Mid-file truncated files (diagnosticReason !== null) are intentionally excluded
                // from `parsed` so missing inner nodes cannot cause false enclosing_fallback links.
                if ($record->diagnosticReason === null) {
                    $scope[$path] = 'parsed';
                }
            } elseif ($record->status === FileAnalysisStatus::Excluded) {
                $reason = $manifestByPath[$path]->exclusionReason ?? $record->diagnosticReason ?? '';
                $scope[$path] = str_starts_with($reason, 'non_php_')
                    ? 'unsupported_language'
                    : 'excluded_path';
            } elseif ($record->status === FileAnalysisStatus::Unsupported) {
                $scope[$path] = 'unsupported_language';
            } elseif ($record->status === FileAnalysisStatus::Failed) {
                $scope[$path] = 'parse_failed';
            }
            // FileAnalysisStatus::Unanalyzed is intentionally left unmapped so KariNodeMatcher
            // classifies markers in that file as `unmatched` (`source_or_scope_unverified`).
        }

        /** @var array<string, string> $matcherScope */
        $matcherScope = [];
        foreach ($scope as $path => $fileScope) {
            if (preg_match('//u', $path) === 1) {
                $matcherScope[$path] = $fileScope;
            }
        }

        /** @var array<string, string> $matcherFileSha256 */
        $matcherFileSha256 = [];
        foreach ($fileSha256 as $path => $digest) {
            if (preg_match('//u', $path) === 1) {
                $matcherFileSha256[$path] = $digest;
            }
        }

        // Verify raw byte digests for EVERY supplied file before forwarding matchable sources.
        /** @var array<string, string> $matcherSourceBytes */
        $matcherSourceBytes = [];
        foreach ($sourceBytesByPath as $path => $rawBytes) {
            if (! isset($fileSha256[$path]) || ! hash_equals($fileSha256[$path], hash('sha256', $rawBytes))) {
                throw new InvalidArgumentException('source_digest_mismatch');
            }

            if (preg_match('//u', $path) !== 1) {
                continue;
            }

            $isParsed = ($matcherScope[$path] ?? null) === 'parsed';
            $checkUtf8 = str_starts_with($rawBytes, "\xEF\xBB\xBF") ? substr($rawBytes, 3) : $rawBytes;
            if (preg_match('//u', $checkUtf8) !== 1) {
                if ($isParsed) {
                    unset($matcherScope[$path]);
                }

                continue;
            }

            if ($isParsed && ($checkUtf8 === '' || preg_match('/\r(?!\n)/', $checkUtf8) === 1)) {
                unset($matcherScope[$path]);

                continue;
            }

            $matcherSourceBytes[$path] = $rawBytes;
        }

        $nodes = [];
        /** @var array<string, MatchedNodeSummary> $nodeSummaries */
        $nodeSummaries = [];
        foreach ($extraction->graph->nodes as $node) {
            if ($node->source === null) {
                continue;
            }
            $nodePath = $node->source->path;
            if (($matcherScope[$nodePath] ?? null) !== 'parsed') {
                continue;
            }

            $typeLabel = self::structureTypeLabel($node->type);
            $nodeId = $node->reference->nodeId;
            $meta = $extraction->nodeMetadataById[$nodeId] ?? null;

            $nodes[] = [
                'id' => $nodeId,
                'type' => $typeLabel,
                'path' => $nodePath,
                'start_line' => $node->source->startLine,
                'end_line' => $node->source->endLine,
            ];

            $nodeSummaries[$nodeId] = [
                'id' => $nodeId,
                'type' => $typeLabel,
                'name' => $meta !== null ? $meta->qualifiedName : $nodeId,
                'path' => $nodePath,
                'start_line' => $node->source->startLine,
                'end_line' => $node->source->endLine,
            ];
        }

        $internalSnapshot = self::toMatcherSnapshot($extraction->snapshot, $extraction->manifestSha256);

        $this->matcher = new KariNodeMatcher(
            graph: [
                'snapshot' => $internalSnapshot,
                'nodes' => $nodes,
                'scope' => $matcherScope,
                'file_sha256' => $matcherFileSha256,
            ],
            sourceSnapshot: $internalSnapshot,
            sourceBytes: $matcherSourceBytes,
        );
        $this->extraction = $extraction;
        $this->reverifiedReport = $reverified;
        $this->nodeSummariesById = $nodeSummaries;
    }

    /**
     * Match K1 output (`MarkerScanner::scan()` or `expected/*.json`) against the verified G1 graph.
     *
     * Never adopts results across different versions (`projectId`, `importId`, `revision`, `rootPath`,
     * or `analysisManifestSha256`). When `$markerAnalysisManifestSha256` is omitted (`null`), fails
     * closed as `stale` (`manifest_digest_unverified`) instead of assuming same-version authenticity.
     *
     * @param  array<string, mixed>  $k1Output
     */
    public function matchAll(
        array $k1Output,
        SnapshotId $markerSnapshot,
        ?string $markerAnalysisManifestSha256 = null,
    ): KariMatchReport {
        if ($markerAnalysisManifestSha256 !== null && preg_match('/\A[0-9a-f]{64}\z/', $markerAnalysisManifestSha256) !== 1) {
            throw new InvalidArgumentException('snapshot_shape');
        }

        $manifestMissing = $markerAnalysisManifestSha256 === null;
        $sameTreeVersion = $this->sameSourceVersion($this->extraction->snapshot, $markerSnapshot);
        $sameAnalysisManifest = ! $manifestMissing
            && hash_equals($this->extraction->manifestSha256, $markerAnalysisManifestSha256);
        $sameVersionDeclaredMatch = $sameTreeVersion && $sameAnalysisManifest;

        // Pass an intentionally non-matching sentinel digest when rootPath differs or manifest is missing,
        // so KariNodeMatcher deterministically validates marker shapes and classifies every location as `stale`.
        $sentinelDigest = hash('sha256', 'unmatched-sentinel:'.$this->extraction->manifestSha256);
        if (hash_equals($sentinelDigest, $this->extraction->manifestSha256)) {
            $sentinelDigest = str_repeat('0', 64);
        }

        $effectiveMarkerDigest = $sameTreeVersion && ! $manifestMissing
            ? $markerAnalysisManifestSha256
            : $sentinelDigest;

        $results = $this->matcher->matchAll(
            $k1Output,
            self::toMatcherSnapshot($markerSnapshot, $effectiveMarkerDigest),
        );

        if ($manifestMissing && $sameTreeVersion) {
            $updated = [];
            foreach ($results as $row) {
                if ($row['status'] === 'stale') {
                    $row['reason'] = 'manifest_digest_unverified';
                }
                $updated[] = $row;
            }
            $results = $updated;
        }

        /** @var array<string, MatchedNodeSummary> $matchedNodes */
        $matchedNodes = [];
        foreach ($results as $row) {
            foreach ($row['node_ids'] as $nodeId) {
                if (isset($this->nodeSummariesById[$nodeId])) {
                    $matchedNodes[$nodeId] = $this->nodeSummariesById[$nodeId];
                }
            }
        }
        ksort($matchedNodes, SORT_STRING);

        $caveats = [];
        if (! $this->reverifiedReport->manifestAuthenticityVerified) {
            $caveats[] = 'g1_manifest_authenticity_unverified';
        }
        $caveats[] = 'k1_output_has_no_embedded_snapshot';
        $caveats[] = 'formal_manifest_contract_undecided';
        if ($manifestMissing) {
            $caveats[] = 'marker_analysis_manifest_digest_missing';
        } elseif (! $sameVersionDeclaredMatch) {
            $caveats[] = 'snapshot_or_analysis_manifest_mismatch';
        }

        // Formal manifest contract is undecided and G1's manifestAuthenticityVerified is always false;
        // therefore same-version authenticity MUST NOT be claimed as verified.
        $sameVersionAuthenticityVerified = false;

        return new KariMatchReport(
            graphSnapshot: $this->extraction->snapshot,
            markerSnapshot: $markerSnapshot,
            graphAnalysisManifestSha256: $this->extraction->manifestSha256,
            markerAnalysisManifestSha256: $markerAnalysisManifestSha256,
            sameVersionDeclaredMatch: $sameVersionDeclaredMatch,
            sameVersionAuthenticityVerified: $sameVersionAuthenticityVerified,
            manifestContractStatus: 'undecided',
            manifestSha256: null,
            authenticityCaveats: $caveats,
            results: $results,
            matchedNodes: $matchedNodes,
        );
    }

    private function sameSourceVersion(SnapshotId $a, SnapshotId $b): bool
    {
        return $a->projectId === $b->projectId
            && $a->importId === $b->importId
            && $a->revision === $b->revision
            && $a->rootPath === $b->rootPath;
    }

    /**
     * @return array{project_id: string, import_id: string, revision: string, manifest_sha256: string}
     */
    private static function toMatcherSnapshot(SnapshotId $snapshot, string $manifestDigest): array
    {
        return [
            'project_id' => $snapshot->projectId,
            'import_id' => $snapshot->importId,
            'revision' => $snapshot->revision,
            'manifest_sha256' => $manifestDigest,
        ];
    }

    /**
     * @return 'FILE'|'CLASS'|'FUNCTION'|'METHOD'
     */
    private static function structureTypeLabel(StructureType $type): string
    {
        return match ($type) {
            StructureType::File => 'FILE',
            StructureType::ClassDefinition => 'CLASS',
            StructureType::FunctionDefinition => 'FUNCTION',
            StructureType::Method => 'METHOD',
        };
    }
}

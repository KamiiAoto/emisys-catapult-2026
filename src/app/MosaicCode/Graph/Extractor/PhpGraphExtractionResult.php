<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Extractor;

use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\FileAnalysisStatus;
use App\MosaicCode\Graph\GraphDiagnostic;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphVerificationReport;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\StructureType;

/**
 * Complete output of real PHP static structure extraction paired with DVB verification.
 *
 * Keeps Level A (internal reference integrity), Level B (declared-scope coverage),
 * and Level C (real-code extraction completeness — ALWAYS `false`) explicitly separated.
 */
final readonly class PhpGraphExtractionResult
{
    /**
     * @param  array<string, ExtractedNodeMetadata>  $nodeMetadataById
     * @param  list<UnresolvedReference>  $unresolvedReferences
     * @param  list<string>  $diagnostics
     */
    public function __construct(
        public SnapshotId $snapshot,
        public string $manifestSha256,
        public GraphResult $graph,
        public AnalysisTargetManifest $manifest,
        public CoverageReport $coverageReport,
        public GraphVerificationReport $verificationReport,
        public array $nodeMetadataById,
        public array $unresolvedReferences,
        public array $diagnostics,
        public bool $truncated,
        public string $extractorVersion = 'g1-e01-php-parser-5',
        public bool $enumerationFailed = false,
    ) {}

    public function parsedFileCount(): int
    {
        $count = 0;
        foreach ($this->coverageReport->fileRecords as $record) {
            if ($record->status === FileAnalysisStatus::Parsed) {
                $count++;
            }
        }

        return $count;
    }

    public function failedFileCount(): int
    {
        $count = 0;
        foreach ($this->coverageReport->fileRecords as $record) {
            if ($record->status === FileAnalysisStatus::Failed) {
                $count++;
            }
        }

        return $count;
    }

    public function excludedFileCount(): int
    {
        $count = 0;
        foreach ($this->coverageReport->fileRecords as $record) {
            if ($record->status === FileAnalysisStatus::Excluded) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $nodeCounts = [
            'FILE' => 0,
            'CLASS' => 0,
            'FUNCTION' => 0,
            'METHOD' => 0,
        ];
        $nodes = [];
        foreach ($this->graph->nodes as $node) {
            $label = self::structureTypeLabel($node->type);
            $nodeCounts[$label]++;
            $meta = $this->nodeMetadataById[$node->reference->nodeId] ?? null;

            $nodes[] = [
                'id' => $node->reference->nodeId,
                'type' => $label,
                'name' => $meta !== null ? $meta->qualifiedName : $node->reference->nodeId,
                'path' => $node->source?->path,
                'start_line' => $node->source?->startLine,
                'end_line' => $node->source?->endLine,
                'content_sha256' => $node->source?->contentSha256,
            ];
        }

        $edgeCounts = [
            'CONTAINS' => 0,
            'CALLS' => 0,
        ];
        $edges = [];
        foreach ($this->graph->edges as $edge) {
            $label = self::relationTypeLabel($edge->type);
            $edgeCounts[$label]++;

            $edges[] = [
                'id' => $edge->id,
                'source' => $edge->source->nodeId,
                'target' => $edge->target->nodeId,
                'type' => $label,
                'status' => 'confirmed',
                'origin' => 'parser',
                'site' => $edge->site === null ? null : [
                    'path' => $edge->site->path,
                    'start_line' => $edge->site->startLine,
                    'end_line' => $edge->site->endLine,
                    'content_sha256' => $edge->site->contentSha256,
                ],
            ];
        }

        $requestedPaths = [];
        foreach ($this->manifest->files as $entry) {
            $requestedPaths[] = $entry->logicalPath;
        }

        $parsedPaths = [];
        $partiallyExtractedPaths = [];
        $excludedPaths = [];
        $failedPaths = [];
        $unanalyzedPaths = [];
        foreach ($this->coverageReport->fileRecords as $record) {
            if ($record->status === FileAnalysisStatus::Parsed) {
                $parsedPaths[] = $record->logicalPath;
                if ($record->diagnosticReason !== null) {
                    $partiallyExtractedPaths[] = [
                        'path' => $record->logicalPath,
                        'reason' => $record->diagnosticReason,
                    ];
                }
            } elseif ($record->status === FileAnalysisStatus::Excluded) {
                $excludedPaths[] = [
                    'path' => $record->logicalPath,
                    'reason' => $record->diagnosticReason,
                ];
            } elseif ($record->status === FileAnalysisStatus::Failed) {
                $failedPaths[] = [
                    'path' => $record->logicalPath,
                    'reason' => $record->diagnosticReason,
                ];
            } else {
                $unanalyzedPaths[] = [
                    'path' => $record->logicalPath,
                    'status' => $record->status->value,
                    'reason' => $record->diagnosticReason,
                ];
            }
        }

        return [
            'schema_version' => '0.1-proposal',
            'snapshot' => [
                'project_id' => $this->snapshot->projectId,
                'import_id' => $this->snapshot->importId,
                'run_id' => $this->snapshot->runId,
                'revision' => $this->snapshot->revision,
                'root_path' => $this->snapshot->rootPath,
                'manifest_sha256' => $this->manifestSha256,
            ],
            'extractor' => [
                'language' => 'php',
                'parser' => 'nikic/php-parser',
                'version' => $this->extractorVersion,
            ],
            'nodes' => $nodes,
            'edges' => $edges,
            'coverage' => [
                'verdict' => $this->verificationReport->coverageVerdict->value,
                'claimed_status' => $this->coverageReport->claimedStatus->value,
                'reference_integrity_passed' => $this->verificationReport->referenceIntegrityPassed,
                'declared_scope_coverage_passed' => $this->verificationReport->declaredScopeCoveragePassed,
                'real_code_extraction_completeness_proven' => $this->verificationReport->realCodeExtractionCompletenessProven,
                'manifest_authenticity_verified' => $this->verificationReport->manifestAuthenticityVerified,
                'requested_paths' => $requestedPaths,
                'parsed_paths' => $parsedPaths,
                'partially_extracted_paths' => $partiallyExtractedPaths,
                'excluded_paths' => $excludedPaths,
                'failed_paths' => $failedPaths,
                'unanalyzed_paths' => $unanalyzedPaths,
                'unresolved_references' => array_map(
                    static fn (UnresolvedReference $ref): array => $ref->toArray(),
                    $this->unresolvedReferences,
                ),
                'truncated' => $this->truncated,
                'diagnostics' => $this->diagnostics,
                'violations' => array_map(
                    static fn (GraphDiagnostic $d): array => $d->toArray(),
                    $this->verificationReport->allViolations,
                ),
            ],
            'summary' => [
                'node_count' => count($nodes),
                'node_counts_by_type' => $nodeCounts,
                'edge_count' => count($edges),
                'edge_counts_by_type' => $edgeCounts,
                'parsed_file_count' => count($parsedPaths),
                'excluded_file_count' => count($excludedPaths),
                'failed_file_count' => count($failedPaths),
                'unresolved_reference_count' => count($this->unresolvedReferences),
            ],
        ];
    }

    private static function structureTypeLabel(StructureType $type): string
    {
        return match ($type) {
            StructureType::File => 'FILE',
            StructureType::ClassDefinition => 'CLASS',
            StructureType::FunctionDefinition => 'FUNCTION',
            StructureType::Method => 'METHOD',
        };
    }

    private static function relationTypeLabel(RelationType $type): string
    {
        return match ($type) {
            RelationType::Contains => 'CONTAINS',
            RelationType::Calls => 'CALLS',
        };
    }
}

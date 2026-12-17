<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Matching;

use App\MosaicCode\Graph\SnapshotId;

/**
 * Immutable standalone G2 matching report over a verified G1 extraction result.
 *
 * Explicitly separates declared same-version alignment (`$sameVersionDeclaredMatch`)
 * from external cryptographic/ingestion authenticity (`$sameVersionAuthenticityVerified`)
 * and keeps the undecided formal manifest contract (`$manifestSha256 === null`) unfinalized.
 *
 * @phpstan-import-type MatchResultArray from KariNodeMatcher
 *
 * @phpstan-type MatchedNodeSummary array{
 *     id: string,
 *     type: 'FILE'|'CLASS'|'FUNCTION'|'METHOD',
 *     name: string,
 *     path: string|null,
 *     start_line: int|null,
 *     end_line: int|null,
 * }
 */
final readonly class KariMatchReport
{
    /** @var array{total_locations: int, linked_direct: int, linked_enclosing_fallback: int, ambiguous: int, out_of_scope: int, unmatched: int, stale: int} */
    public array $summary;

    /**
     * @param  list<string>  $authenticityCaveats
     * @param  list<MatchResultArray>  $results
     * @param  array<string, MatchedNodeSummary>  $matchedNodes
     */
    public function __construct(
        public SnapshotId $graphSnapshot,
        public SnapshotId $markerSnapshot,
        public string $graphAnalysisManifestSha256,
        public ?string $markerAnalysisManifestSha256,
        public bool $sameVersionDeclaredMatch,
        public bool $sameVersionAuthenticityVerified,
        public string $manifestContractStatus,
        public ?string $manifestSha256,
        public array $authenticityCaveats,
        public array $results,
        public array $matchedNodes,
    ) {
        $counts = [
            'total_locations' => count($results),
            'linked_direct' => 0,
            'linked_enclosing_fallback' => 0,
            'ambiguous' => 0,
            'out_of_scope' => 0,
            'unmatched' => 0,
            'stale' => 0,
        ];

        foreach ($results as $row) {
            if ($row['status'] === 'linked') {
                if ($row['match_level'] === 'direct') {
                    $counts['linked_direct']++;
                } else {
                    $counts['linked_enclosing_fallback']++;
                }
            } elseif ($row['status'] === 'ambiguous') {
                $counts['ambiguous']++;
            } elseif ($row['status'] === 'out_of_scope') {
                $counts['out_of_scope']++;
            } elseif ($row['status'] === 'unmatched') {
                $counts['unmatched']++;
            } else {
                $counts['stale']++;
            }
        }

        $this->summary = $counts;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'graph_snapshot' => [
                'project_id' => $this->graphSnapshot->projectId,
                'import_id' => $this->graphSnapshot->importId,
                'run_id' => $this->graphSnapshot->runId,
                'revision' => $this->graphSnapshot->revision,
                'root_path' => $this->graphSnapshot->rootPath,
                'manifest_sha256' => $this->manifestSha256,
                'analysis_manifest_sha256' => $this->graphAnalysisManifestSha256,
            ],
            'marker_snapshot' => [
                'project_id' => $this->markerSnapshot->projectId,
                'import_id' => $this->markerSnapshot->importId,
                'run_id' => $this->markerSnapshot->runId,
                'revision' => $this->markerSnapshot->revision,
                'root_path' => $this->markerSnapshot->rootPath,
                'manifest_sha256' => null,
                'analysis_manifest_sha256' => $this->markerAnalysisManifestSha256,
            ],
            'version_assurance' => [
                'same_version_declared_match' => $this->sameVersionDeclaredMatch,
                'same_version_authenticity_verified' => $this->sameVersionAuthenticityVerified,
                'manifest_contract_status' => $this->manifestContractStatus,
                'manifest_sha256' => $this->manifestSha256,
                'authenticity_caveats' => $this->authenticityCaveats,
            ],
            'results' => $this->results,
            'matched_nodes' => $this->matchedNodes,
            'summary' => $this->summary,
        ];
    }
}

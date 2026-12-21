<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GraphRun;
use App\Models\Import;
use App\Models\KariLocation;
use App\MosaicCode\Graph\Extractor\DirectorySourceLoader;
use App\MosaicCode\Graph\Extractor\ExtractionLimits;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\Extractor\SampleGraphExtractor;
use App\MosaicCode\Graph\GraphRunPublisher;
use App\MosaicCode\Graph\Matching\G1GraphKariMatcher;
use App\MosaicCode\Graph\PathIdentityStatus;
use App\MosaicCode\Graph\SnapshotId;
use App\Support\ImportManifest;
use DomainException;

/** Use only the temporary root owned by the current K2 job, before cleanup. */
final readonly class ImportedGraphLinker
{
    public function __construct(
        private GraphRunPublisher $publisher,
        private GraphKariLinkWriter $writer,
    ) {}

    public function run(int $importId, string $root): void
    {
        $matches = [];
        $run = $this->publisher->run($importId, function (Import $import, GraphRun $run) use ($root, &$matches): array {
            if (! $this->matchesManifest($import, $root)) {
                return SampleGraphExtractor::failure('import_manifest_mismatch');
            }

            $snapshot = new SnapshotId((string) $import->project_id, (string) $import->id, (string) $run->id, $import->commit_sha ?? 'import', '.');
            $budget = (new ExtractionLimits)->start();
            $input = (new DirectorySourceLoader)->load($root, '.', $budget, sample: true);
            $raw = (new PhpProjectGraphExtractor)->extractFromSources(
                snapshot: $snapshot,
                rawFilesByRelativePath: $input['files'],
                limits: $budget,
                initialTruncated: $input['truncated'],
                initialDiagnostics: $input['diagnostics'],
                pathIdentityStatus: $input['unique'] ? PathIdentityStatus::ResolvedUnique : PathIdentityStatus::LogicalFixtureOnly,
                rejectedEntries: $input['rejectedEntries'],
                enumerationFailed: $input['enumerationFailed'],
                sample: true,
            );
            ['graph' => $graph, 'node_keys_by_raw_id' => $keys] = (new SampleGraphExtractor)->normalizeWithNodeKeyMap($raw);
            if ($graph['coverage']['status'] === 'failed') {
                return $graph;
            }

            $locations = $import->kariLocations()->with('kari')->orderBy('id')->get()->values();
            $markers = $locations->map(static fn (KariLocation $location): array => [
                'code' => $location->kari->code, 'file' => $location->file_path, 'line' => $location->line,
                'snippet' => $location->snippet, 'snippet_hash' => $location->snippet_hash, 'description' => $location->description,
            ])->all();
            $report = (new G1GraphKariMatcher($raw, $snapshot, $input['files']))
                ->matchAll(['markers' => $markers, 'warnings' => []], $snapshot, $raw->manifestSha256);
            if (count($report->results) !== $locations->count() || ! $report->sameVersionDeclaredMatch) {
                throw new DomainException('Inconsistent G2 batch.');
            }
            foreach ($report->results as $row) {
                $inputMarker = $markers[$row['input_index']] ?? null;
                if ($inputMarker === null || $row['status'] === 'stale'
                    || $row['code'] !== $inputMarker['code'] || $row['file'] !== $inputMarker['file'] || $row['target_line'] !== $inputMarker['line']) {
                    throw new DomainException('Inconsistent G2 location.');
                }
                $nodeKeys = [];
                foreach ($row['node_ids'] as $rawId) {
                    $nodeKeys[] = $keys[$rawId] ?? throw new DomainException('Missing G1 node key.');
                }
                $matches[] = [
                    'kari_location_id' => $locations[$row['input_index']]->id,
                    'status' => $row['status'], 'node_ids' => $nodeKeys, 'match_level' => $row['match_level'],
                    'precision' => $row['precision'], 'basis' => $row['basis'], 'reason' => $row['reason'],
                ];
            }
            $budget->checkpoint();

            // Recompute after static analysis, before any graph rows are published.
            $finalManifest = ImportManifest::of($root);

            return hash_equals($import->manifest_sha256 ?? '', $finalManifest)
                ? $graph : SampleGraphExtractor::failure('import_manifest_mismatch');
        }, 'g1-import-1');

        if ($run->status !== 'succeeded') {
            return;
        }
        $ids = $run->nodes()->pluck('id', 'node_key')->all();
        $rows = [];
        foreach ($matches as $match) {
            $nodeIds = [];
            foreach ($match['node_ids'] as $key) {
                $nodeIds[] = $ids[$key] ?? throw new DomainException('Missing published node.');
            }
            $match['node_ids'] = $nodeIds;
            $rows[] = $match;
        }
        $this->writer->save($importId, $run->id, $rows);
    }

    private function matchesManifest(Import $import, string $root): bool
    {
        return is_dir($root) && is_string($import->manifest_sha256)
            && hash_equals($import->manifest_sha256, ImportManifest::of($root));
    }
}

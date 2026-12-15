<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use App\Enums\ImportStatus;
use App\Models\GraphRun;
use App\Models\Import;
use App\MosaicCode\Graph\Extractor\ExtractionLimits;
use App\MosaicCode\Graph\Extractor\SampleGraphExtractor;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Throwable;

/** Test imports only. No live import may be associated with an unverified folder. */
final readonly class SampleGraphWriter
{
    public function __construct(private SampleGraphExtractor $extractor = new SampleGraphExtractor) {}

    public function run(int $importId, string $root, string $path, ExtractionLimits $limits = new ExtractionLimits): GraphRun
    {
        if (! app()->environment('testing') || DB::transactionLevel() !== 0) {
            throw new LogicException('Requires an isolated test database and no outer transaction.');
        }
        $import = Import::query()->where('status', ImportStatus::Succeeded)->findOrFail($importId);
        $run = GraphRun::query()->create([
            'import_id' => $importId, 'extractor_version' => SampleGraphExtractor::VERSION, 'status' => 'processing',
        ]);
        $stage = 'analysis';
        $coverage = null;
        try {
            $snapshot = new SnapshotId((string) $import->project_id, (string) $importId, (string) $run->id,
                $import->commit_sha ?? 'sample', $path);
            $data = $this->extractor->extract($root, $snapshot, $limits);
            $coverage = $data['coverage'];
            if ($coverage['status'] === 'failed') {
                throw new RuntimeException('No valid graph.');
            }
            $stage = 'validation';
            foreach ($data['nodes'] as $node) {
                if (mb_strlen($node['name']) > 1024 || mb_strlen($node['path']) > 1024 || $node['start_line'] < 1) {
                    throw new RuntimeException('Invalid node payload.');
                }
            }
            $stage = 'persistence';
            DB::transaction(function () use ($run, $data, $coverage) {
                $locked = GraphRun::query()->where('status', 'processing')->lockForUpdate()->findOrFail($run->id);
                if ($locked->nodes()->exists() || $locked->edges()->exists()) {
                    throw new RuntimeException('Expected an empty run.');
                }
                $ids = [];
                foreach ($data['nodes'] as $node) {
                    $ids[$node['id']] = $locked->nodes()->create([
                        'node_key' => $node['id'], 'type' => $node['type'], 'name' => $node['name'],
                        'path' => $node['path'], 'start_line' => $node['start_line'], 'end_line' => $node['end_line'],
                    ])->id ?? throw new RuntimeException('Node write failed.');
                }
                foreach ($data['edges'] as $edge) {
                    $saved = $locked->edges()->create([
                        'edge_key' => $edge['id'], 'source_node_id' => $ids[$edge['source']], 'target_node_id' => $ids[$edge['target']],
                        'type' => $edge['type'], 'status' => $edge['status'], 'origin' => $edge['origin'],
                        'site_path' => $edge['site']['path'] ?? null, 'site_line' => $edge['site']['line'] ?? null,
                    ]);
                    if (! $saved->exists) {
                        throw new RuntimeException('Edge write failed.');
                    }
                }
                if (! $locked->update(['coverage_status' => $coverage['status'], 'coverage_detail' => $coverage, 'status' => 'succeeded'])) {
                    throw new RuntimeException('Publication failed.');
                }
            });
        } catch (Throwable $e) {
            // Never persist raw database exceptions (SQL, credentials or absolute paths).
            $detail = $coverage ?? SampleGraphExtractor::failure('analysis_failed')['coverage'];
            $detail['diagnostics'][] = $stage.'_failed: '.$e::class;
            if (GraphRun::query()->whereKey($run->id)->where('status', 'processing')->update([
                'status' => 'failed', 'coverage_status' => $detail['status'],
                'coverage_detail' => json_encode($detail, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            ]) !== 1) {
                throw $e;
            }
        }

        return $run->refresh();
    }
}

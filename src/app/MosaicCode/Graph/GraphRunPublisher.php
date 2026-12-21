<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use App\Enums\ImportStatus;
use App\Models\GraphRun;
use App\Models\Import;
use App\MosaicCode\Graph\Extractor\SampleGraphExtractor;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Throwable;

/** Shared publication path. The caller binds the verified source to this import. */
final class GraphRunPublisher
{
    /** @param Closure(Import, GraphRun): array<string,mixed> $extract */
    public function run(int $importId, Closure $extract, string $version = SampleGraphExtractor::VERSION): GraphRun
    {
        if (DB::transactionLevel() !== 0 || DB::getPdo()->inTransaction()) {
            throw new LogicException('Graph publication requires its own transaction.');
        }
        $import = Import::query()->where('status', ImportStatus::Succeeded)->findOrFail($importId);
        $run = GraphRun::query()->create([
            'import_id' => $importId, 'extractor_version' => $version, 'status' => 'processing',
        ]);
        $stage = 'analysis';
        $coverage = null;
        try {
            $data = $extract($import, $run);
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
            DB::transaction(function () use ($importId, $run, $data, $coverage) {
                // G6 と同じ順で公開まで保持する。本番の公開入口にも同じ規約が必要。
                $owner = Import::query()->lockForUpdate()->findOrFail($importId);
                if ($owner->status !== ImportStatus::Succeeded) {
                    throw new RuntimeException('Import is no longer available.');
                }
                $locked = GraphRun::query()->where('import_id', $importId)
                    ->where('status', 'processing')->lockForUpdate()->findOrFail($run->id);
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
            // SQLite の COMMIT が BUSY の場合は失敗記録より先に残った取引を取り消す。
            if ($stage === 'persistence' && DB::getDriverName() === 'sqlite' && DB::connection()->getPdo()->inTransaction()) {
                DB::getPdo()->rollBack();
            }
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

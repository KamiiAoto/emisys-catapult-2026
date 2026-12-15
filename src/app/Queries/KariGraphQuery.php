<?php

namespace App\Queries;

use App\Models\GraphRun;
use App\Models\Kari;
use App\Support\Graph\GraphCapacityException;
use App\Support\Graph\GraphInputException;
use App\Support\Graph\GraphReadAdapter as Adapter;
use App\Support\Graph\PartialGraphProjector;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Candidate: aligned with GraphRun::latestPublished() and immutable published-run contract. */
class KariGraphQuery
{
    // Read caps are a provisional safety guard, NOT the display limits.
    private const NODE_READ_LIMIT = 5000;

    private const EDGE_READ_LIMIT = 20000;

    private const LINK_READ_LIMIT = 500;

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function get(Kari $kari, int $locationId, array $options): array
    {
        return DB::transaction(function () use ($kari, $locationId, $options) {
            $location = DB::table('kari_locations')->where('kari_id', $kari->id)
                ->where('id', $locationId)->first(['id', 'kari_id', 'import_id']);
            if ($location === null) {
                throw new GraphInputException('location_id', 'この仮置きに属する場所を指定してください。');
            }
            $import = DB::table('imports')->where('id', $location->import_id)
                ->first(['id', 'project_id', 'status', 'commit_sha', 'manifest_sha256']);
            if ($import === null || Adapter::id($import->project_id) !== Adapter::id($kari->project_id) || $import->status !== 'succeeded') {
                throw new DomainException('invalid_location_import');
            }
            $loc = ['id' => Adapter::id($location->id), 'kari_id' => Adapter::id($location->kari_id), 'import_id' => Adapter::id($import->id), 'project_id' => Adapter::id($import->project_id), 'code' => $kari->code];

            // Align published run selection with GraphRun::latestPublished() contract:
            // never select legacy, missing-coverage, or non-publishable runs.
            $published = GraphRun::latestPublished($loc['import_id']);
            if ($published !== null) {
                $runId = Adapter::id($published->id);
                // Read the selected row under a shared lock. G6 must lock the SAME
                // row exclusively before atomically inserting its entire link set.
                $run = DB::table('graph_runs')
                    ->where('id', $runId)
                    ->where('import_id', $loc['import_id'])
                    ->where('status', 'succeeded')
                    ->where('extractor_version', '!=', 'legacy')
                    ->whereIn('coverage_status', ['complete_for_declared_scope', 'partial'])
                    ->whereNotNull('coverage_detail')
                    ->sharedLock()
                    ->first();
                if ($run === null) {
                    throw new DomainException('selected_run_disappeared');
                }
                $snapshot = ['import_id' => $loc['import_id'], 'graph_run_id' => $runId, 'revision' => Adapter::revision((array) $import)];
            } else {
                $fallback = DB::table('graph_runs')
                    ->where('import_id', $loc['import_id'])
                    ->where('extractor_version', '!=', 'legacy')
                    ->whereIn('status', ['processing', 'failed'])
                    ->orderByDesc('id')
                    ->first(['id', 'import_id', 'status']);
                if ($fallback === null) {
                    return Adapter::unavailable('not_generated', null);
                }
                $runId = Adapter::id($fallback->id);
                $run = DB::table('graph_runs')
                    ->where('id', $runId)
                    ->where('import_id', $loc['import_id'])
                    ->where('extractor_version', '!=', 'legacy')
                    ->sharedLock()
                    ->first();
                if ($run === null) {
                    throw new DomainException('selected_run_disappeared');
                }
                $snapshot = ['import_id' => $loc['import_id'], 'graph_run_id' => $runId, 'revision' => Adapter::revision((array) $import)];
                if ($run->status === 'processing') {
                    return Adapter::unavailable('processing', $snapshot);
                }
                if ($run->status === 'failed') {
                    return Adapter::unavailable('failed', $snapshot, 'グラフの生成に失敗しました。');
                }
                if (
                    $run->status !== 'succeeded'
                    || ! in_array($run->coverage_status, ['complete_for_declared_scope', 'partial'], true)
                    || $run->coverage_detail === null
                ) {
                    return Adapter::unavailable('not_generated', null);
                }
            }
            // Current reads under shared locks avoid mixing an older consistent-read
            // snapshot with a later locked run on MySQL. No locks across HTTP calls.
            $links = DB::table('graph_kari_links')->where('graph_run_id', $runId)
                ->where('kari_location_id', $locationId)->orderBy('id')->limit(self::LINK_READ_LIMIT + 1)
                ->sharedLock()->get(['graph_run_id', 'kari_location_id', 'node_id', 'status', 'match_level', 'precision', 'basis', 'reason']);
            if ($links->count() > self::LINK_READ_LIMIT) {
                throw new GraphCapacityException('link_read_cap');
            }
            $link = Adapter::link($links->map(fn ($row) => (array) $row)->all(), $runId, $loc);
            $coverage = Adapter::coverage($run->coverage_status, $run->coverage_detail);
            $nodes = DB::table('graph_nodes')->where('graph_run_id', $runId)->orderBy('id')
                ->limit(self::NODE_READ_LIMIT + 1)->sharedLock()->get(['id', 'graph_run_id', 'type', 'name', 'path', 'start_line', 'end_line']);
            $edges = DB::table('graph_edges')->where('graph_run_id', $runId)->orderBy('id')
                ->limit(self::EDGE_READ_LIMIT + 1)->sharedLock()->get(['id', 'graph_run_id', 'source_node_id', 'target_node_id', 'type', 'status', 'origin', 'site_path', 'site_line']);
            if ($nodes->count() > self::NODE_READ_LIMIT || $edges->count() > self::EDGE_READ_LIMIT) {
                throw new GraphCapacityException('graph_read_cap');
            }

            return PartialGraphProjector::project($snapshot + [
                'project_id' => $loc['project_id'], 'status' => 'succeeded', 'coverage' => $coverage,
                'nodes' => $nodes->map(fn ($row) => Adapter::node((array) $row))->all(),
                'edges' => $edges->map(fn ($row) => Adapter::edge((array) $row))->all(),
            ], $loc, $link, $options);
        });
    }
}

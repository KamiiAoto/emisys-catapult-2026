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

    /** 画面にそのまま出す文（error_message）。範囲の文は、画面の KariGraph.vue の SCOPE_TEXT と同じ */
    private const FAILED_TEXT = 'グラフを作れませんでした。';

    private const FAILED_UNREAD_TEXT = 'この仮置きがあるファイルを読み取れなかったため、グラフを作れませんでした。';

    private const FAILED_OUT_OF_SCOPE_TEXT = 'この仮置きがあるファイルは、グラフの対象外です。グラフになるのは、いちばん上の app フォルダの、すぐ下にある PHP のファイルだけです。';

    /** グラフにする範囲（coverage_detail.scope）と、その範囲に入るパス。.blade.php は、どちらの範囲でも読まない */
    private const SCOPE_PATTERNS = ['app/*.php' => '~\Aapp/[^/]*(?<!(?i:\.blade))\.php\z~', 'app/**/*.php' => '~\Aapp/.+(?<!(?i:\.blade))\.php\z~'];

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function get(Kari $kari, int $locationId, array $options): array
    {
        return DB::transaction(function () use ($kari, $locationId, $options) {
            $location = DB::table('kari_locations')->where('kari_id', $kari->id)
                ->where('id', $locationId)->first(['id', 'kari_id', 'import_id', 'file_path']);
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
                    return Adapter::unavailable('failed', $snapshot, self::failedText($run->coverage_detail, $location->file_path));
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
            // 数か大きさの上限で読まなかったファイルは、範囲の外でも「照合できない」で保存される。範囲の外なら、対象外として返す
            if (($link['reason'] ?? null) === 'source_or_scope_unverified' && self::isOutsideScope($run->coverage_detail, $location->file_path)) {
                $link = array_merge($link, ['status' => 'out_of_scope', 'reason' => 'excluded_path']);
            }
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

    /** 失敗した時の文。記録（coverage_detail）から、このファイルのせいだと分かる時だけ、理由を付ける */
    private static function failedText(?string $json, string $path): string
    {
        $detail = self::decode($json);
        $has = static fn (string $key): bool => in_array($path, array_column((array) ($detail[$key] ?? []), 'path'), true);

        return match (true) {
            // 読めたファイルが 1 つも無くて失敗した時だけ（ほかのファイルからグラフを作れたのに、保存などで失敗した時は、読めなかったせいではない）
            $has('failed_paths') && ($detail['parsed_paths'] ?? null) === [] => self::FAILED_UNREAD_TEXT,
            // 上限で読まなかったファイルは、どの一覧にも入らないので、範囲でも見る
            $has('excluded_paths'), $has('unsupported'), self::isOutsideScope($json, $path) => self::FAILED_OUT_OF_SCOPE_TEXT,
            default => self::FAILED_TEXT,
        };
    }

    private static function isOutsideScope(?string $detail, string $path): bool
    {
        $pattern = self::SCOPE_PATTERNS[self::decode($detail)['scope'] ?? ''] ?? null;

        return $pattern !== null && preg_match($pattern, $path) !== 1;
    }

    /** @return array<string, mixed> */
    private static function decode(?string $detail): array
    {
        $decoded = json_decode($detail ?? '', true);

        return is_array($decoded) ? $decoded : [];
    }
}

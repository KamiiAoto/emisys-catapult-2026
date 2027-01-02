<?php

declare(strict_types=1);

namespace App\Queries;

use App\Enums\ImportStatus;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\Project;
use App\Models\ReviewPrecedent;
use App\MosaicCode\Evidence\A1CandidateInputBuilder;
use App\MosaicCode\Evidence\CandidateEvidenceMatcher;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureNode;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\Traversal\GraphExplorer;
use App\MosaicCode\Graph\Traversal\TraversalInput;
use App\MosaicCode\Graph\Traversal\TraversalLimits;
use App\MosaicCode\Graph\Traversal\TraversalQuery;
use App\MosaicCode\Graph\TypedEdge;
use App\MosaicCode\Precedents\LocalRoleClassifier;
use App\MosaicCode\Precedents\PrecedentMatcher;
use App\Support\Graph\GraphInputException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * プロジェクト全体のコード構造マップ読取り専用 Query。
 *
 * - 保存済みグラフ（graph_runs / graph_nodes / graph_edges / graph_kari_links / graph_review_candidates）のみを読み取り、
 *   表示ごとにソースファイルを再解析しない（source_parsed_on_read = false）。
 * - 既存の部分グラフ API（KariGraphQuery / /api/karis/{kari}/graph）は変更せず維持する。
 * - 処理中・失敗の取込み版や graph_run は fail-closed で空グラフ＋明示状態を返し、旧版を最新版として表示しない。
 */
final class ProjectStructureMapQuery
{
    /**
     * @return array<string, mixed>
     */
    public function get(Project $project, ?int $importId = null, bool $includePretrained = false): array
    {
        return DB::transaction(function () use ($project, $importId, $includePretrained): array {
            $latestImportId = Import::query()
                ->where('project_id', $project->id)
                ->orderByDesc('id')
                ->value('id');

            if ($importId !== null) {
                $import = Import::query()
                    ->where('project_id', $project->id)
                    ->whereKey($importId)
                    ->first();
                if ($import === null) {
                    throw new GraphInputException('import_id', 'このプロジェクトに属する取込み版を指定してください。');
                }
            } else {
                $import = $latestImportId !== null ? Import::query()->find($latestImportId) : null;
            }
            $isLatestImport = $import !== null && $latestImportId !== null && (int) $import->id === (int) $latestImportId;

            if ($import === null) {
                return $this->emptyResponse($project, null, 'not_imported', 'まだ取込みが実行されていません。', true);
            }

            if ($import->status === ImportStatus::Processing) {
                return $this->emptyResponse($project, $import, 'processing', '取込み処理中です。完了後に全体マップが表示されます。', $isLatestImport);
            }

            if ($import->status === ImportStatus::Failed) {
                return $this->emptyResponse(
                    $project,
                    $import,
                    'failed',
                    $import->error_message ?: '取込みに失敗しました。旧版を最新版として表示しません。',
                    $isLatestImport,
                );
            }

            $published = GraphRun::latestPublished($import->id);
            if ($published === null) {
                $latestRun = GraphRun::query()
                    ->where('import_id', $import->id)
                    ->where('extractor_version', '!=', 'legacy')
                    ->orderByDesc('id')
                    ->first();

                if ($latestRun === null) {
                    return $this->emptyResponse($project, $import, 'not_generated', 'この取込み版の構造グラフは未生成です。', $isLatestImport);
                }

                if ($latestRun->status === 'processing') {
                    return $this->emptyResponse($project, $import, 'processing', '構造グラフを解析中です。', $isLatestImport, $latestRun);
                }

                return $this->emptyResponse(
                    $project,
                    $import,
                    'failed',
                    '構造グラフの生成に失敗したため、旧版を最新版として表示しません。',
                    $isLatestImport,
                    $latestRun,
                );
            }

            $rawNodes = DB::table('graph_nodes')
                ->where('graph_run_id', $published->id)
                ->orderBy('id')
                ->sharedLock()
                ->get(['id', 'node_key', 'type', 'name', 'path', 'start_line', 'end_line']);

            $rawEdges = DB::table('graph_edges')
                ->where('graph_run_id', $published->id)
                ->orderBy('id')
                ->sharedLock()
                ->get(['id', 'edge_key', 'source_node_id', 'target_node_id', 'type', 'status', 'origin', 'site_path', 'site_line']);

            $nodeKeyByDbId = [];
            $nodeNameByDbId = [];
            $parentByChild = [];
            $callsDbId = [];
            $calledByDbId = [];
            foreach ($rawNodes as $n) {
                $nodeKeyByDbId[(int) $n->id] = (string) $n->node_key;
                $nodeNameByDbId[(int) $n->id] = (string) $n->name;
            }
            foreach ($rawEdges as $e) {
                if ($e->type === 'CONTAINS') {
                    $srcKey = $nodeKeyByDbId[(int) $e->source_node_id] ?? null;
                    $dstKey = $nodeKeyByDbId[(int) $e->target_node_id] ?? null;
                    if ($srcKey !== null && $dstKey !== null) {
                        $parentByChild[$dstKey] = $srcKey;
                    }
                } elseif ($e->type === 'CALLS') {
                    $srcName = $nodeNameByDbId[(int) $e->source_node_id] ?? null;
                    $dstName = $nodeNameByDbId[(int) $e->target_node_id] ?? null;
                    if ($srcName !== null) {
                        $calledByDbId[(int) $e->target_node_id][] = $srcName;
                    }
                    if ($dstName !== null) {
                        $callsDbId[(int) $e->source_node_id][] = $dstName;
                    }
                }
            }

            $nodes = [];
            foreach ($rawNodes as $n) {
                $qualified = (string) $n->name;
                $path = (string) $n->path;
                $displayName = match ($n->type) {
                    'FILE' => basename($path),
                    'CLASS' => $this->shortSegment($qualified, '\\'),
                    'METHOD' => $this->shortSegment($qualified, '::').'()',
                    'FUNCTION' => $this->shortSegment($qualified, '\\').'()',
                    default => $qualified,
                };
                $entry = [
                    'id' => (string) $n->node_key,
                    'db_id' => (int) $n->id,
                    'type' => (string) $n->type,
                    'name' => $qualified,
                    'displayName' => $displayName,
                    'path' => $path,
                    'start_line' => (int) $n->start_line,
                    'end_line' => (int) $n->end_line,
                    'group' => $path,
                    'quote_lines' => [],
                    'origin' => 'saved-graph-db',
                ];
                if (isset($parentByChild[(string) $n->node_key])) {
                    $entry['parentId'] = $parentByChild[(string) $n->node_key];
                }
                $nodes[] = $entry;
            }

            $edges = [];
            foreach ($rawEdges as $e) {
                $src = $nodeKeyByDbId[(int) $e->source_node_id] ?? null;
                $dst = $nodeKeyByDbId[(int) $e->target_node_id] ?? null;
                if ($src === null || $dst === null) {
                    continue;
                }
                $edges[] = [
                    'id' => (string) $e->edge_key,
                    'db_id' => (int) $e->id,
                    'source' => $src,
                    'source_db_id' => (int) $e->source_node_id,
                    'target' => $dst,
                    'target_db_id' => (int) $e->target_node_id,
                    'type' => (string) $e->type,
                    'status' => (string) $e->status,
                    'origin' => (string) $e->origin,
                    'site' => $e->site_path !== null ? [
                        'path' => (string) $e->site_path,
                        'line' => (int) $e->site_line,
                    ] : null,
                ];
            }

            // 既知 KARI: kari_locations + graph_kari_links（同一 import / 同一 graph_run のみ）
            $locations = DB::table('kari_locations')
                ->join('karis', 'karis.id', '=', 'kari_locations.kari_id')
                ->leftJoin('graph_kari_links', function ($join) use ($published): void {
                    $join->on('graph_kari_links.kari_location_id', '=', 'kari_locations.id')
                        ->where('graph_kari_links.graph_run_id', '=', $published->id);
                })
                ->where('kari_locations.import_id', $import->id)
                ->orderBy('karis.code')
                ->orderBy('kari_locations.id')
                ->sharedLock()
                ->get([
                    'kari_locations.id as location_id',
                    'karis.id as kari_id',
                    'karis.code',
                    'kari_locations.file_path',
                    'kari_locations.line',
                    'kari_locations.snippet',
                    'kari_locations.snippet_hash',
                    'kari_locations.description',
                    'kari_locations.marker_present',
                    'graph_kari_links.node_id',
                    'graph_kari_links.status as link_status',
                    'graph_kari_links.match_level',
                    'graph_kari_links.precision',
                    'graph_kari_links.basis',
                    'graph_kari_links.reason',
                ]);
            $kariIdByCode = DB::table('karis')
                ->where('project_id', $project->id)
                ->pluck('id', 'code')
                ->all();

            $karis = [];
            $inScopeCount = 0;
            $outOfScopeCount = 0;
            foreach ($locations as $loc) {
                $linkStatus = $loc->link_status ?? 'pending';
                if ($linkStatus === 'out_of_scope') {
                    $outOfScopeCount++;
                } elseif ($linkStatus === 'linked' || $linkStatus === 'ambiguous') {
                    $inScopeCount++;
                }
                $lineNo = (int) $loc->line;
                $karis[] = [
                    'location_id' => (int) $loc->location_id,
                    'kari_id' => (int) $loc->kari_id,
                    'code' => (string) $loc->code,
                    'file' => (string) $loc->file_path,
                    'line' => $lineNo,
                    'marker_line' => $loc->marker_present ? max(1, $lineNo - 1) : null,
                    'snippet' => (string) $loc->snippet,
                    'snippet_hash' => (string) $loc->snippet_hash,
                    'description' => (string) $loc->description,
                    'marker_present' => (bool) $loc->marker_present,
                    'context_lines' => [['line' => $lineNo, 'text' => (string) $loc->snippet]],
                    'node_id' => $loc->node_id !== null ? ($nodeKeyByDbId[(int) $loc->node_id] ?? null) : null,
                    'node_db_id' => $loc->node_id !== null ? (int) $loc->node_id : null,
                    'link_status' => (string) $linkStatus,
                    'match_level' => $loc->match_level,
                    'precision' => $loc->precision,
                    'basis' => $loc->basis,
                    'reason' => $loc->reason,
                    'question_prompt' => null,
                    'origin' => 'saved-kari-link-db',
                ];
            }

            // 同一 import_id に保存された根拠文書をロード（表示ごとのディスク再スキャンなし）
            $evidenceDocs = DB::table('import_evidence_documents')
                ->where('import_id', $import->id)
                ->orderBy('path')
                ->sharedLock()
                ->get(['path', 'doc_kind', 'title', 'content', 'content_sha256', 'declared_version', 'declared_scope', 'metadata_json'])
                ->map(static function (object $row): array {
                    $meta = is_string($row->metadata_json) ? json_decode($row->metadata_json, true) : $row->metadata_json;

                    return [
                        'path' => (string) $row->path,
                        'doc_kind' => (string) $row->doc_kind,
                        'title' => (string) $row->title,
                        'content' => (string) $row->content,
                        'content_sha256' => (string) $row->content_sha256,
                        'declared_version' => $row->declared_version !== null ? (string) $row->declared_version : null,
                        'declared_scope' => $row->declared_scope !== null ? (string) $row->declared_scope : null,
                        'metadata_json' => is_array($meta) ? $meta : null,
                    ];
                })
                ->all();
            $evidenceMatcher = new CandidateEvidenceMatcher;
            $precedentMatcher = new PrecedentMatcher;
            $roleClassifier = new LocalRoleClassifier;
            $adoptedKariIdByCand = DB::table('karis')
                ->where('project_id', $project->id)
                ->whereNotNull('source_candidate_id')
                ->pluck('id', 'source_candidate_id')
                ->all();
            $adoptedKariIdByCode = DB::table('karis')
                ->where('project_id', $project->id)
                ->where('source_type', 'candidate_adopted')
                ->pluck('id', 'code')
                ->all();
            // Privacy boundary:
            // - Human precedents: own project OR explicitly opted-in shared human patterns (default false).
            // - Synthetic pretrain patterns: ONLY loaded into active classifier/matcher when $includePretrained === true.
            $humanOnlyPrecedents = ReviewPrecedent::query()
                ->with('feedbacks')
                ->where('role_source', '!=', 'synthetic_pretrain')
                ->where(function ($q) use ($project): void {
                    $q->where('project_id', $project->id)
                        ->orWhere('is_shared_pattern', true);
                })
                ->orderByDesc('id')
                ->get();
            // Both classifier neighbours and matches carry titles. Keep free text local.
            foreach ($humanOnlyPrecedents as $pattern) {
                if ((int) $pattern->project_id !== (int) $project->id) {
                    $pattern->title = '共有パターン #'.$pattern->id;
                }
            }
            $syntheticPrecedents = ReviewPrecedent::query()
                ->with('feedbacks')
                ->where('role_source', 'synthetic_pretrain')
                ->orderByDesc('id')
                ->get();
            $allVisiblePrecedents = $humanOnlyPrecedents->concat($syntheticPrecedents)->values();
            $visiblePrecedents = $includePretrained ? $allVisiblePrecedents : $humanOnlyPrecedents;
            $syntheticTrainingCount = $syntheticPrecedents
                ->filter(static fn (ReviewPrecedent $p): bool => $p->value_role !== 'unknown')
                ->count();
            $humanTrainingCount = $humanOnlyPrecedents
                ->filter(static fn (ReviewPrecedent $p): bool => $p->value_role !== 'unknown')
                ->count();
            $withKnownCount = 0;
            $withoutKnownCount = 0;
            $pretrainedChangedCount = 0;
            $targetVersion = $import->declared_version;
            $targetScope = $import->declared_scope;

            // G3 未確認候補: 別テーブルから読取り（not_analyzed と 0 件を厳密に区別）
            $candidateScanStatus = $published->candidate_scan_status ?: 'not_analyzed';
            $candidates = null;
            $candidateNewCount = null;
            $candidateOverlapCount = null;
            $candidateDupCount = null;
            $g7RejectedCount = null;
            $candidateByKind = null;
            $candidateByAssessment = null;
            $candidateByPredictedRole = null;

            if ($candidateScanStatus !== 'not_analyzed') {
                $rawCands = DB::table('graph_review_candidates')
                    ->where('graph_run_id', $published->id)
                    ->orderBy('file_path')
                    ->orderBy('start_line')
                    ->orderBy('start_offset')
                    ->sharedLock()
                    ->get();

                $candidates = [];
                $candidateNewCount = 0;
                $candidateOverlapCount = 0;
                $candidateDupCount = 0;
                $g7RejectedCount = 0;
                $candidateByKind = [
                    'direct' => 0,
                    'local_var_hop' => 0,
                    'config_hop' => 0,
                    'literal_direct' => 0,
                    'calc_direct' => 0,
                    'calc_var_hop' => 0,
                    'calc_config_hop' => 0,
                    'calc_literal' => 0,
                ];
                $candidateByAssessment = [
                    'undecided' => 0,
                    'conflicting_evidence' => 0,
                    'formal_agreed' => 0,
                    'technical_non_spec' => 0,
                    'insufficient_evidence' => 0,
                ];
                $candidateByPredictedRole = [
                    'upper_limit' => 0,
                    'lower_limit' => 0,
                    'time_boundary' => 0,
                    'technical_guard' => 0,
                    'step_unit' => 0,
                    'unit_rate' => 0,
                    'business_multiplier' => 0,
                    'technical_conversion' => 0,
                    'unknown' => 0,
                ];
                foreach ($rawCands as $c) {
                    $g7Verified = (bool) $c->g7_verified;
                    // G7 検証を通過していない候補は表示用 candidates に混ぜず件数だけ分離記録
                    if (! $g7Verified) {
                        $g7RejectedCount++;

                        continue;
                    }
                    $countsAsNew = (bool) $c->counts_as_new;
                    if ($countsAsNew) {
                        $candidateNewCount++;
                    } elseif ($c->overlap_reason === 'same_site_duplicate_candidate') {
                        $candidateDupCount++;
                    } else {
                        $candidateOverlapCount++;
                    }
                    $matchKind = (string) ($c->match_kind ?? 'direct');
                    $candidateByKind[$matchKind] = ($candidateByKind[$matchKind] ?? 0) + 1;
                    $nodeKey = $c->node_id !== null ? ($nodeKeyByDbId[(int) $c->node_id] ?? null) : null;
                    $originSymbol = (string) ($c->origin_symbol ?? ($c->constant_name !== null ? 'self::'.$c->constant_name : ''));
                    $token = $originSymbol !== '' ? $originSymbol : ($c->constant_name !== null ? 'self::'.$c->constant_name : '');
                    $originLocation = $c->origin_file !== null ? [
                        'file' => (string) $c->origin_file,
                        'start_line' => (int) $c->origin_start_line,
                        'end_line' => (int) $c->origin_end_line,
                        'start_offset' => (int) $c->origin_start_offset,
                        'end_offset' => (int) $c->origin_end_offset,
                    ] : null;
                    $via = $c->via_variable !== null ? [
                        'variable' => (string) $c->via_variable,
                        'location' => $c->via_start_line !== null ? [
                            'file' => (string) $c->file_path,
                            'start_line' => (int) $c->via_start_line,
                            'end_line' => (int) $c->via_end_line,
                            'start_offset' => (int) $c->via_start_offset,
                            'end_offset' => (int) $c->via_end_offset,
                        ] : null,
                    ] : null;
                    $candEntry = [
                        'id' => sprintf('grc:%d', $c->id),
                        'db_id' => (int) $c->id,
                        'file' => (string) $c->file_path,
                        'start_line' => (int) $c->start_line,
                        'end_line' => (int) $c->end_line,
                        'start_offset' => (int) $c->start_offset,
                        'end_offset' => (int) $c->end_offset,
                        'constant_name' => $c->constant_name !== null ? (string) $c->constant_name : null,
                        'match_kind' => $matchKind,
                        'origin_info' => [
                            'kind' => (string) ($c->origin_kind ?? 'class_const'),
                            'symbol' => $originSymbol,
                            'value' => $c->origin_value !== null ? (string) $c->origin_value : null,
                            'status' => (string) ($c->origin_status ?? 'unresolved'),
                            'location' => $originLocation,
                            'content_sha256' => $c->origin_content_sha256 !== null ? (string) $c->origin_content_sha256 : null,
                        ],
                        'via' => $via,
                        'comparison' => [
                            'operator' => (string) $c->operator,
                            'side' => (string) $c->side,
                            'expression' => (string) ($c->comparison_expression ?? $c->snippet),
                        ],
                        'token' => $token,
                        'operator' => (string) $c->operator,
                        'side' => (string) $c->side,
                        'enclosing_scope' => $c->enclosing_scope,
                        'enclosing_node_id' => $nodeKey,
                        'full_line_quote' => (string) $c->snippet,
                        'context_lines' => [['line' => (int) $c->start_line, 'text' => (string) $c->snippet]],
                        'content_sha256' => (string) $c->content_sha256,
                        'status' => (string) $c->status,
                        'evidence_status' => (string) ($c->evidence_status ?? 'insufficient'),
                        'uncertainty_reason' => $c->uncertainty_reason !== null ? (string) $c->uncertainty_reason : null,
                        'structural_features_json' => is_string($c->structural_features_json ?? null) ? json_decode($c->structural_features_json, true) : ($c->structural_features_json ?? null),
                        'unresolved_relations' => is_string($c->unresolved_relations_json ?? null) ? (json_decode($c->unresolved_relations_json, true) ?: []) : (is_array($c->unresolved_relations_json ?? null) ? $c->unresolved_relations_json : []),
                        'canonical_form' => $c->canonical_form ?? null,
                        'is_candidate_only' => (bool) $c->is_candidate_only,
                        'confirmed_kari' => (bool) $c->confirmed_kari,
                        'g7_verified' => true,
                        'g7_outcome' => (string) $c->g7_outcome,
                        'g7_classification' => $c->g7_classification,
                        'g7_request_binding' => $c->g7_request_binding,
                        'overlaps_kari_code' => $c->overlaps_kari_code,
                        'overlapping_kari_id' => $c->overlaps_kari_code !== null && isset($kariIdByCode[(string) $c->overlaps_kari_code])
                            ? (int) $kariIdByCode[(string) $c->overlaps_kari_code]
                            : null,
                        'overlap_reason' => $c->overlap_reason,
                        'adopted_kari_id' => isset($adoptedKariIdByCand[(int) $c->id])
                            ? (int) $adoptedKariIdByCand[(int) $c->id]
                            : (($c->overlap_reason === 'adopted_reconciled' && $c->overlaps_kari_code !== null && isset($adoptedKariIdByCode[(string) $c->overlaps_kari_code]))
                                ? (int) $adoptedKariIdByCode[(string) $c->overlaps_kari_code]
                                : null),
                        'counts_as_new' => $countsAsNew,
                        'site_group_key' => $c->file_path.':'.$c->start_line.':'.$originSymbol,
                        'origin' => (string) $c->origin,
                        'evidence_note' => $countsAsNew
                            ? "G7 参照検証済み（outcome=candidate / {$matchKind}）の未リンク比較候補（新規仮置き確定ではない）。目印直後の1行のみを既存KARIと照合するため、同じ目印の説明がカバーする関連定数も含まれうる。confirmed_kari=false。"
                            : ($c->overlap_reason === 'same_site_duplicate_candidate'
                                ? 'G7 参照検証済み（outcome=candidate）。同一ファイル・同一行・同一由来の別比較式のため、新規件数へ二重計上せず出現位置を保持しています。'
                                : ($c->overlap_reason === 'adopted_reconciled'
                                    ? "G7 参照検証済み（outcome=candidate）。再取込み照合で採用済み仮置き {$c->overlaps_kari_code} と同一候補（由来・使用位置・比較式・対象版）として対応付けました。"
                                    : "G7 参照検証済み（outcome=candidate）。既知KARI {$c->overlaps_kari_code} と重複（{$c->overlap_reason}）のため新規仮置きとして数えません。")),
                    ];
                    $evidenceMatch = $evidenceMatcher->match($candEntry, $evidenceDocs, $targetVersion, $targetScope);
                    $candEntry['evidence_match'] = $evidenceMatch;
                    $usageRelations = [
                        'enclosing_node' => $c->node_id !== null ? ($nodeNameByDbId[(int) $c->node_id] ?? null) : null,
                        'called_by' => $c->node_id !== null ? array_values(array_unique($calledByDbId[(int) $c->node_id] ?? [])) : [],
                        'calls' => $c->node_id !== null ? array_values(array_unique($callsDbId[(int) $c->node_id] ?? [])) : [],
                    ];
                    $rolePrediction = $roleClassifier->predict($candEntry, $usageRelations, $visiblePrecedents);
                    $withoutPretrainedPred = $roleClassifier->predict($candEntry, $usageRelations, $humanOnlyPrecedents);
                    $withPretrainedPred = $includePretrained
                        ? $rolePrediction
                        : $roleClassifier->predict($candEntry, $usageRelations, $allVisiblePrecedents);
                    $rolePrediction['without_pretrained_role'] = $withoutPretrainedPred['predicted_role'];
                    $rolePrediction['without_pretrained_label'] = $withoutPretrainedPred['role_label'];
                    $rolePrediction['with_pretrained_role'] = $withPretrainedPred['predicted_role'];
                    $rolePrediction['with_pretrained_label'] = $withPretrainedPred['role_label'];
                    $rolePrediction['changed_by_pretraining'] = $withPretrainedPred['predicted_role'] !== $withoutPretrainedPred['predicted_role'];
                    $rolePrediction['synthetic_training_count'] = $includePretrained ? $syntheticTrainingCount : 0;
                    $rolePrediction['human_training_count'] = $humanTrainingCount;
                    $rolePrediction['contains_synthetic_source'] = $includePretrained && $syntheticTrainingCount > 0;
                    if ($withPretrainedPred['predicted_role'] !== 'unknown') {
                        $withKnownCount++;
                    }
                    if ($withoutPretrainedPred['predicted_role'] !== 'unknown') {
                        $withoutKnownCount++;
                    }
                    if ($rolePrediction['changed_by_pretraining']) {
                        $pretrainedChangedCount++;
                    }
                    $candEntry['role_prediction'] = $rolePrediction;
                    $candEntry['precedent_match'] = $precedentMatcher->match($candEntry, $visiblePrecedents, 3, $rolePrediction, (int) $project->id);
                    $predRoleKey = (string) ($rolePrediction['predicted_role'] ?? 'unknown');
                    $candidateByPredictedRole[$predRoleKey] = ($candidateByPredictedRole[$predRoleKey] ?? 0) + 1;
                    $assessKey = $evidenceMatch['assessment_status'];
                    $candidateByAssessment[$assessKey]++;
                    $candidates[] = $candEntry;
                }
            }

            $detail = is_array($published->coverage_detail) ? $published->coverage_detail : [];

            // 既存 G8（GraphExplorer）を保存済みグラフ（graph_nodes / graph_edges）に対して実行し、
            // 逆方向 CALLS 到達性による影響可能性を算出する（ソース再解析なし）。
            $impactByNodeKey = $this->computeBackwardImpacts(
                projectId: $project->id,
                importId: $import->id,
                runId: $published->id,
                revision: (string) ($import->commit_sha ?: 'import'),
                rawNodes: $rawNodes,
                rawEdges: $rawEdges,
                nodeKeyByDbId: $nodeKeyByDbId,
                nodes: $nodes,
                karis: $karis,
                sourceAnalysisTruncated: (bool) ($detail['truncated'] ?? false),
                sourceHasUnresolved: ($detail['unresolved_references'] ?? []) !== [],
            );
            foreach ($nodes as &$nodeEntry) {
                $nodeEntry['backward_impact'] = $impactByNodeKey[$nodeEntry['id']];
            }
            unset($nodeEntry);
            foreach ($karis as &$kariEntry) {
                $linkedKey = $kariEntry['node_id'];
                $kariEntry['backward_impact'] = $linkedKey !== null && isset($impactByNodeKey[$linkedKey])
                    ? $impactByNodeKey[$linkedKey]
                    : $this->emptyBackwardImpact('not_applicable', (bool) ($detail['truncated'] ?? false));
            }
            unset($kariEntry);

            return [
                'id' => "project-{$project->id}-import-{$import->id}",
                'label' => "Import #{$import->id} ({$import->commit_sha})",
                'source_parsed_on_read' => false,
                'is_latest_import' => $isLatestImport,
                'analysis_status' => 'succeeded',
                'error_message' => '',
                'project' => [
                    'id' => $project->id,
                    'name' => $project->name,
                ],
                'import' => [
                    'id' => $import->id,
                    'status' => $import->status->value,
                    'commit_sha' => $import->commit_sha,
                    'manifest_sha256' => $import->manifest_sha256,
                    'warnings' => $import->warnings ?? [],
                    'error_message' => $import->error_message,
                    'created_at' => $import->created_at?->toIso8601String(),
                ],
                'snapshot' => [
                    'project_id' => $project->id,
                    'import_id' => $import->id,
                    'graph_run_id' => $published->id,
                    'revision' => substr((string) $import->commit_sha, 0, 12),
                    'full_revision' => (string) $import->commit_sha,
                    'manifest_sha256' => $import->manifest_sha256,
                    'extractor_version' => $published->extractor_version,
                ],
                'coverage' => [
                    'status' => $published->coverage_status ?? 'partial',
                    'scope' => $detail['scope'] ?? 'app/*.php',
                    'parsed_paths' => $detail['parsed_paths'] ?? [],
                    'unsupported' => $detail['unsupported'] ?? [],
                    'excluded_paths' => $detail['excluded_paths'] ?? [],
                    'failed_paths' => $detail['failed_paths'] ?? [],
                    'unresolved_references' => $detail['unresolved_references'] ?? [],
                    'truncated' => (bool) ($detail['truncated'] ?? false),
                    'diagnostics' => $detail['diagnostics'] ?? [],
                ],
                'declared_context' => [
                    'declared_version' => $targetVersion,
                    'declared_scope' => $targetScope,
                    'evidence_doc_count' => count($evidenceDocs),
                ],
                'role_classifier_meta' => [
                    'include_pretrained' => $includePretrained,
                    'synthetic_training_count' => $includePretrained ? $syntheticTrainingCount : 0,
                    'human_training_count' => $humanTrainingCount,
                    'comparison' => [
                        'with_pretrained_known_count' => $withKnownCount,
                        'without_pretrained_known_count' => $withoutKnownCount,
                        'changed_count' => $pretrainedChangedCount,
                    ],
                ],
                'kari_scan' => [
                    'status' => 'completed',
                    'count' => count($karis),
                ],
                'candidate_scan' => [
                    'status' => $candidateScanStatus,
                    'count' => $candidates === null ? null : count($candidates),
                    'new_distinct_count' => $candidateNewCount,
                    'overlap_kari_count' => $candidateOverlapCount,
                    'duplicate_same_site_count' => $candidateDupCount,
                    'g7_rejected_count' => $g7RejectedCount,
                ],
                'counts' => [
                    'known_kari_total' => count($karis),
                    'known_kari_in_scope' => $inScopeCount,
                    'known_kari_out_of_scope' => $outOfScopeCount,
                    'candidate_total' => $candidates === null ? null : count($candidates),
                    'candidate_new_count' => $candidateNewCount,
                    'candidate_overlap_count' => $candidateOverlapCount,
                    'candidate_duplicate_count' => $candidateDupCount,
                    'g7_rejected_count' => $g7RejectedCount,
                    'candidate_by_kind' => $candidateByKind,
                    'candidate_by_assessment' => $candidateByAssessment,
                    'candidate_by_predicted_role' => $candidateByPredictedRole,
                ],
                'nodes' => $nodes,
                'edges' => $edges,
                'karis' => $karis,
                'candidates' => $candidates,
            ];
        });
    }

    /**
     * 候補 ID に対して、同一取込み版の根拠文書＋保存済みグラフ辺＋参考事例から構造化 A1 入力を生成する。
     * 外部 AI API は呼び出さない。
     *
     * @return array<string, mixed>
     */
    public function getA1Input(Project $project, int $candidateId, bool $includePretrained = false): array
    {
        return DB::transaction(function () use ($project, $candidateId, $includePretrained): array {
            $candRow = DB::table('graph_review_candidates')
                ->join('graph_runs', 'graph_runs.id', '=', 'graph_review_candidates.graph_run_id')
                ->join('imports', 'imports.id', '=', 'graph_runs.import_id')
                ->where('imports.project_id', $project->id)
                ->where('graph_review_candidates.id', $candidateId)
                ->select('graph_review_candidates.id', 'imports.id as import_id')
                ->first();
            if ($candRow === null) {
                throw new GraphInputException('candidate', 'このプロジェクトに属する候補を指定してください。');
            }

            $map = $this->get($project, (int) $candRow->import_id, $includePretrained);
            $matchedCandidate = null;
            foreach ($map['candidates'] ?? [] as $c) {
                if (($c['db_id'] ?? null) === $candidateId) {
                    $matchedCandidate = $c;
                    break;
                }
            }
            if ($matchedCandidate === null) {
                throw new GraphInputException('candidate', 'G7 検証済みの候補が見つかりません。');
            }

            $enclosingId = $matchedCandidate['enclosing_node_id'] ?? null;
            $nodeNames = [];
            foreach ($map['nodes'] ?? [] as $n) {
                $nodeNames[$n['id']] = (string) $n['name'];
            }
            $calledBy = [];
            $calls = [];
            if (is_string($enclosingId)) {
                foreach ($map['edges'] ?? [] as $e) {
                    if ($e['type'] !== 'CALLS') {
                        continue;
                    }
                    if ($e['target'] === $enclosingId && isset($nodeNames[$e['source']])) {
                        $calledBy[] = $nodeNames[$e['source']];
                    }
                    if ($e['source'] === $enclosingId && isset($nodeNames[$e['target']])) {
                        $calls[] = $nodeNames[$e['target']];
                    }
                }
            }

            $builder = new A1CandidateInputBuilder;

            return $builder->build(
                candidate: $matchedCandidate,
                evidenceResult: $matchedCandidate['evidence_match'],
                snapshot: $map['snapshot'],
                usageRelations: [
                    'enclosing_node' => is_string($enclosingId) ? ($nodeNames[$enclosingId] ?? null) : null,
                    'called_by' => array_values(array_unique($calledBy)),
                    'calls' => array_values(array_unique($calls)),
                ],
                precedentGuidance: is_array($matchedCandidate['precedent_match'] ?? null) ? $matchedCandidate['precedent_match'] : null,
            );
        });
    }

    /**
     * プロジェクトに属する G7 検証済み候補を取得する。
     *
     * @return array<string, mixed>
     */
    public function findVerifiedCandidate(Project $project, int $candidateId, bool $includePretrained = false): array
    {
        $candRow = DB::table('graph_review_candidates')
            ->join('graph_runs', 'graph_runs.id', '=', 'graph_review_candidates.graph_run_id')
            ->join('imports', 'imports.id', '=', 'graph_runs.import_id')
            ->where('imports.project_id', $project->id)
            ->where('graph_review_candidates.id', $candidateId)
            ->select('graph_review_candidates.id', 'imports.id as import_id')
            ->first();
        if ($candRow === null) {
            throw new GraphInputException('candidate', 'このプロジェクトに属する候補を指定してください。');
        }

        $map = $this->get($project, (int) $candRow->import_id, $includePretrained);
        foreach ($map['candidates'] ?? [] as $c) {
            if (($c['db_id'] ?? null) === $candidateId) {
                return $c;
            }
        }

        throw new GraphInputException('candidate', 'G7 検証済みの候補が見つかりません。');
    }

    /**
     * 候補に対する類似参考事例・役割推定結果を返す。
     *
     * @return array<string, mixed>
     */
    public function getPrecedentsForCandidate(Project $project, int $candidateId, bool $includePretrained = false): array
    {
        $matched = $this->findVerifiedCandidate($project, $candidateId, $includePretrained);

        return $matched['precedent_match'];
    }

    /**
     * 候補が属する包含ノードおよび呼出関係（特徴抽出用）を返す。
     *
     * @return array{enclosing_node: ?string, called_by: list<string>, calls: list<string>}
     */
    public function getUsageRelationsForCandidate(Project $project, int $candidateId): array
    {
        $candRow = DB::table('graph_review_candidates')
            ->join('graph_runs', 'graph_runs.id', '=', 'graph_review_candidates.graph_run_id')
            ->join('imports', 'imports.id', '=', 'graph_runs.import_id')
            ->where('imports.project_id', $project->id)
            ->where('graph_review_candidates.id', $candidateId)
            ->select('graph_review_candidates.node_id', 'graph_review_candidates.graph_run_id')
            ->first();
        if ($candRow === null || $candRow->node_id === null) {
            return ['enclosing_node' => null, 'called_by' => [], 'calls' => []];
        }

        $nodeId = (int) $candRow->node_id;
        $runId = (int) $candRow->graph_run_id;
        $nodeRow = DB::table('graph_nodes')->where('id', $nodeId)->first(['name']);
        $callEdges = DB::table('graph_edges')
            ->where('graph_run_id', $runId)
            ->where('type', 'CALLS')
            ->where(function ($q) use ($nodeId): void {
                $q->where('source_node_id', $nodeId)->orWhere('target_node_id', $nodeId);
            })
            ->get(['source_node_id', 'target_node_id']);

        $neighborIds = [];
        foreach ($callEdges as $e) {
            $neighborIds[] = (int) $e->source_node_id;
            $neighborIds[] = (int) $e->target_node_id;
        }
        $names = $neighborIds !== []
            ? DB::table('graph_nodes')->whereIn('id', array_values(array_unique($neighborIds)))->pluck('name', 'id')->all()
            : [];

        $calledBy = [];
        $calls = [];
        foreach ($callEdges as $e) {
            if ((int) $e->target_node_id === $nodeId && isset($names[(int) $e->source_node_id])) {
                $calledBy[] = (string) $names[(int) $e->source_node_id];
            }
            if ((int) $e->source_node_id === $nodeId && isset($names[(int) $e->target_node_id])) {
                $calls[] = (string) $names[(int) $e->target_node_id];
            }
        }

        return [
            'enclosing_node' => $nodeRow !== null ? (string) $nodeRow->name : null,
            'called_by' => array_values(array_unique($calledBy)),
            'calls' => array_values(array_unique($calls)),
        ];
    }

    /**
     * 既存 G8（GraphExplorer）で保存済みグラフの逆方向 CALLS 到達性（影響方向: callee → caller）を算出する。
     * CALLS 辺の向き（呼出方向: caller → callee）と混同しないよう両方向を明示する。
     *
     * @param  Collection<int, stdClass>  $rawNodes
     * @param  Collection<int, stdClass>  $rawEdges
     * @param  array<int, string>  $nodeKeyByDbId
     * @param  list<array<string, mixed>>  $nodes
     * @param  list<array<string, mixed>>  $karis
     * @return array<string, array<string, mixed>>
     */
    private function computeBackwardImpacts(
        int $projectId,
        int $importId,
        int $runId,
        string $revision,
        Collection $rawNodes,
        Collection $rawEdges,
        array $nodeKeyByDbId,
        array $nodes,
        array $karis,
        bool $sourceAnalysisTruncated,
        bool $sourceHasUnresolved,
    ): array {
        $resultByKey = [];
        $nodeMetaByKey = [];
        foreach ($nodes as $n) {
            $nodeMetaByKey[$n['id']] = $n;
        }

        $karisByNodeKey = [];
        foreach ($karis as $k) {
            if ($k['node_id'] !== null) {
                $karisByNodeKey[$k['node_id']][] = $k;
            }
        }

        $hasIncomingCalls = [];
        foreach ($rawEdges as $e) {
            if ($e->type === 'CALLS') {
                $dstKey = $nodeKeyByDbId[(int) $e->target_node_id] ?? null;
                if ($dstKey !== null) {
                    $hasIncomingCalls[$dstKey] = true;
                }
            }
        }

        $defaultOutcome = ($sourceAnalysisTruncated || $sourceHasUnresolved)
            ? 'undetermined_due_to_partial_source'
            : 'not_found_in_observed_graph';

        foreach ($nodes as $n) {
            $resultByKey[$n['id']] = $this->emptyBackwardImpact($defaultOutcome, $sourceAnalysisTruncated);
        }

        if ($hasIncomingCalls === []) {
            return $resultByKey;
        }

        try {
            $snapshot = new SnapshotId((string) $projectId, (string) $importId, (string) $runId, $revision, '.');
            $refsByKey = [];
            $structureNodes = [];
            foreach ($rawNodes as $n) {
                $type = match ((string) $n->type) {
                    'FILE' => StructureType::File,
                    'CLASS' => StructureType::ClassDefinition,
                    'FUNCTION' => StructureType::FunctionDefinition,
                    'METHOD' => StructureType::Method,
                    default => null,
                };
                if ($type === null) {
                    return $resultByKey;
                }
                $key = (string) $n->node_key;
                $ref = new StructureRef($snapshot, $key);
                $refsByKey[$key] = $ref;
                $startLine = max(1, (int) $n->start_line);
                $endLine = max($startLine, (int) $n->end_line);
                $path = (string) $n->path;
                $sourceRange = $path !== '' ? new SourceRange($snapshot, $path, $startLine, $endLine) : null;
                $structureNodes[] = new StructureNode($ref, $type, $sourceRange);
            }

            $typedEdges = [];
            foreach ($rawEdges as $e) {
                $relType = match ((string) $e->type) {
                    'CONTAINS' => RelationType::Contains,
                    'CALLS' => RelationType::Calls,
                    default => null,
                };
                if ($relType === null) {
                    continue;
                }
                $srcKey = $nodeKeyByDbId[(int) $e->source_node_id] ?? null;
                $dstKey = $nodeKeyByDbId[(int) $e->target_node_id] ?? null;
                if ($srcKey === null || $dstKey === null || ! isset($refsByKey[$srcKey], $refsByKey[$dstKey])) {
                    continue;
                }
                $site = null;
                if ($e->site_path !== null && $e->site_line !== null && (int) $e->site_line >= 1) {
                    $siteLine = (int) $e->site_line;
                    $site = new SourceRange($snapshot, (string) $e->site_path, $siteLine, $siteLine);
                }
                $typedEdges[] = new TypedEdge((string) $e->edge_key, $refsByKey[$srcKey], $refsByKey[$dstKey], $relType, $site);
            }

            $graphResult = new GraphResult($snapshot, $structureNodes, $typedEdges);
            $traversalInput = new TraversalInput(
                graph: $graphResult,
                sourceAnalysisTruncated: $sourceAnalysisTruncated,
            );
            $explorer = new GraphExplorer;
            $limits = new TraversalLimits(maxDepth: 5, maxVisitedNodes: 200, maxProcessedEdges: 500, maxResults: 100);

            foreach (array_keys($hasIncomingCalls) as $startKey) {
                if (! isset($refsByKey[$startKey])) {
                    continue;
                }
                $query = TraversalQuery::backwardReachability($refsByKey[$startKey], [RelationType::Calls], $limits);
                $traversal = $explorer->explore($traversalInput, $query);

                $depths = $traversal->subgraph->nodeDepths;
                $impactedNodes = [];
                $impactedKaris = [];
                $seenLocationIds = [];

                foreach ($traversal->reachableNodeIds() as $reachedKey) {
                    if ($reachedKey === $startKey) {
                        continue;
                    }
                    $meta = $nodeMetaByKey[$reachedKey] ?? null;
                    if ($meta === null) {
                        continue;
                    }
                    $depth = $depths[$reachedKey] ?? 1;
                    $linkedKaris = $karisByNodeKey[$reachedKey] ?? [];
                    $kariCodes = [];
                    $kariLocationIds = [];
                    foreach ($linkedKaris as $lk) {
                        $kariCodes[] = (string) $lk['code'];
                        $kariLocationIds[] = (int) $lk['location_id'];
                        if (! isset($seenLocationIds[(int) $lk['location_id']])) {
                            $seenLocationIds[(int) $lk['location_id']] = true;
                            $impactedKaris[] = [
                                'location_id' => (int) $lk['location_id'],
                                'kari_id' => (int) $lk['kari_id'],
                                'code' => (string) $lk['code'],
                                'description' => (string) $lk['description'],
                                'node_id' => $reachedKey,
                                'display_name' => (string) $meta['displayName'],
                                'depth' => $depth,
                                'line' => (int) $lk['line'],
                            ];
                        }
                    }

                    $impactedNodes[] = [
                        'node_id' => $reachedKey,
                        'display_name' => (string) $meta['displayName'],
                        'name' => (string) $meta['name'],
                        'type' => (string) $meta['type'],
                        'path' => (string) $meta['path'],
                        'depth' => $depth,
                        'kari_codes' => $kariCodes,
                        'kari_location_ids' => $kariLocationIds,
                    ];
                }

                $resultByKey[$startKey] = [
                    'engine' => 'g8_graph_explorer',
                    'mode' => 'backward_reachability',
                    'relation' => 'CALLS',
                    'call_direction' => 'caller_to_callee',
                    'impact_direction' => 'callee_to_caller',
                    'outcome' => $traversal->outcome->value,
                    'truncated' => $traversal->limitsReport->explorationTruncated,
                    'impacted_nodes' => $impactedNodes,
                    'impacted_karis' => $impactedKaris,
                ];
            }
        } catch (InvalidArgumentException) {
            foreach (array_keys($hasIncomingCalls) as $startKey) {
                $resultByKey[$startKey] = $this->emptyBackwardImpact('invalid_input', $sourceAnalysisTruncated);
            }
        }

        return $resultByKey;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyBackwardImpact(string $outcome, bool $truncated): array
    {
        return [
            'engine' => 'g8_graph_explorer',
            'mode' => 'backward_reachability',
            'relation' => 'CALLS',
            'call_direction' => 'caller_to_callee',
            'impact_direction' => 'callee_to_caller',
            'outcome' => $outcome,
            'truncated' => $truncated,
            'impacted_nodes' => [],
            'impacted_karis' => [],
        ];
    }

    /**
     * @param  non-empty-string  $separator
     */
    private function shortSegment(string $qualified, string $separator): string
    {
        $parts = explode($separator, $qualified);
        $last = end($parts);

        return $last !== '' ? $last : $qualified;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyResponse(
        Project $project,
        ?Import $import,
        string $status,
        string $message,
        bool $isLatestImport,
        ?GraphRun $run = null,
    ): array {
        $detail = $run !== null && is_array($run->coverage_detail) ? $run->coverage_detail : [];

        return [
            'id' => $import !== null ? "project-{$project->id}-import-{$import->id}" : "project-{$project->id}-none",
            'label' => $import !== null ? "Import #{$import->id} ({$status})" : '未取込み',
            'source_parsed_on_read' => false,
            'is_latest_import' => $isLatestImport,
            'analysis_status' => $status,
            'error_message' => $message,
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
            ],
            'import' => $import === null ? null : [
                'id' => $import->id,
                'status' => $import->status->value,
                'commit_sha' => $import->commit_sha,
                'manifest_sha256' => $import->manifest_sha256,
                'warnings' => $import->warnings ?? [],
                'error_message' => $import->error_message,
                'created_at' => $import->created_at?->toIso8601String(),
            ],
            'snapshot' => [
                'project_id' => $project->id,
                'import_id' => $import?->id,
                'graph_run_id' => $run?->id,
                'revision' => $import?->commit_sha ? substr($import->commit_sha, 0, 12) : $status,
                'full_revision' => $import->commit_sha ?? $status,
                'manifest_sha256' => $import?->manifest_sha256,
                'extractor_version' => $run?->extractor_version,
            ],
            'coverage' => [
                'status' => $status === 'processing' ? 'processing' : ($status === 'failed' ? 'failed' : 'not_generated'),
                'scope' => $detail['scope'] ?? 'app/*.php',
                'parsed_paths' => $detail['parsed_paths'] ?? [],
                'unsupported' => $detail['unsupported'] ?? [],
                'excluded_paths' => $detail['excluded_paths'] ?? [],
                'failed_paths' => $detail['failed_paths'] ?? [],
                'unresolved_references' => $detail['unresolved_references'] ?? [],
                'truncated' => false,
                'diagnostics' => $detail['diagnostics'] ?? [],
            ],
            'declared_context' => [
                'declared_version' => $import?->declared_version,
                'declared_scope' => $import?->declared_scope,
                'evidence_doc_count' => 0,
            ],
            'role_classifier_meta' => null,
            'kari_scan' => ['status' => 'not_analyzed', 'count' => null],
            'candidate_scan' => [
                'status' => 'not_analyzed',
                'count' => null,
                'new_distinct_count' => null,
                'overlap_kari_count' => null,
                'duplicate_same_site_count' => null,
                'g7_rejected_count' => null,
            ],
            'counts' => [
                'known_kari_total' => null,
                'known_kari_in_scope' => null,
                'known_kari_out_of_scope' => null,
                'candidate_total' => null,
                'candidate_new_count' => null,
                'candidate_overlap_count' => null,
                'candidate_duplicate_count' => null,
                'g7_rejected_count' => null,
                'candidate_by_kind' => null,
                'candidate_by_assessment' => null,
                'candidate_by_predicted_role' => null,
            ],
            'nodes' => [],
            'edges' => [],
            'karis' => null,
            'candidates' => null,
        ];
    }
}

<?php

namespace App\Http\Resources;

use App\Models\GraphRun;
use App\Models\Kari;
use App\Models\KariStatusHistory;
use App\Models\Question;
use App\Queries\KariDetails;
use App\Queries\KariWarnings;
use App\Services\AdoptionEvidence;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

/**
 * 仮置きの詳細（docs/api.md 6-2・6-3・6-4 の返り）。6-1 の 1 件分から latest_question を除き、
 * project_id・reason・alternatives・questions・history を足した形。
 * 中身は App\Queries\KariDetails::loadInto() で読み込んでから渡す。
 *
 * @mixin Kari
 */
class KariDetailResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Kari $kari */
        $kari = $this->resource;

        return [
            'id' => $kari->id,
            'project_id' => $kari->project_id,
            'code' => $kari->code,
            'description' => $kari->description ?? '',
            'reason' => $kari->reason ?? '',
            'alternatives' => $kari->alternatives ?? '',
            'status' => $kari->status->value,
            'source_type' => $kari->source_type ?? Kari::SOURCE_MARKER,
            'source_candidate_id' => $kari->source_candidate_id,
            'source_import_id' => $kari->source_import_id,
            'source_commit_sha' => $kari->source_commit_sha,
            'adopted_at' => $kari->adopted_at?->toIso8601String(),
            'reconcile_status' => $kari->reconcile_status,
            'reconcile_note' => $kari->reconcile_note,
            'reconcile_import_id' => $kari->reconcile_import_id,
            'reconcile_commit_sha' => $kari->reconcile_commit_sha,
            'impact_guide' => self::impactGuide($kari),
            'warnings' => KariWarnings::of($kari),
            'locations' => KariResource::locations($kari),
            // 新しい順。中身は 7-5 で見る
            'questions' => $kari->questions->map(fn (Question $question) => [
                'id' => $question->id,
                'status' => $question->status->value,
                'answered' => (bool) $question->getAttribute('answer_exists'),
                'body' => $question->body ?? '',
                'created_at' => $question->created_at?->toIso8601String(),
            ])->all(),
            // 新しい順。最初の行は from_status が null（文字の項目で null になるのはここだけ。API 仕様 1 章）
            'history' => $kari->statusHistories->map(fn (KariStatusHistory $history) => [
                'id' => $history->id,
                'from_status' => $history->from_status?->value,
                'to_status' => $history->to_status->value,
                'cause' => $history->cause->value,
                'changed_by' => $history->changer === null ? null : [
                    'id' => $history->changer->id,
                    'name' => $history->changer->name,
                ],
                'note' => $history->note ?? '',
                'created_at' => $history->created_at?->toIso8601String(),
            ])->all(),
            'first_seen_at' => $kari->firstImport->created_at?->toIso8601String(),
            'updated_at' => $kari->updated_at?->toIso8601String(),
        ];
    }

    /**
     * 回答・構造グラフ・G7 検証済み候補から、変更確認すべき定数・条件・関連処理を読み取り専用で提示する。
     * コードは AI が自動変更しない。
     *
     * @return array<string, mixed>|null
     */
    private static function impactGuide(Kari $kari): ?array
    {
        $latestLoc = KariDetails::lastSeen($kari->locations)->first();
        if ($latestLoc === null) {
            return null;
        }

        $cand = null;
        if ($kari->source_type === Kari::SOURCE_CANDIDATE_ADOPTED) {
            $import = $kari->project->latestSucceededImport;
            $run = $import ? GraphRun::latestPublished($import->id) : null;
            if (! $import || ! $run || $latestLoc->import_id !== $import->id) {
                return null;
            }
            $cand = AdoptionEvidence::candidate($kari, $import, $run);
            if (! $cand) {
                return null;
            }
        }

        $link = DB::table('graph_kari_links')
            ->where('kari_location_id', $latestLoc->id)
            ->orderByDesc('id')
            ->first(['graph_run_id', 'node_id']);

        $nodeId = $link?->node_id;
        $runId = $link?->graph_run_id;
        $enclosingNode = null;
        $callers = [];
        $callees = [];
        if ($nodeId !== null && $runId !== null) {
            $nodeRow = DB::table('graph_nodes')->where('id', (int) $nodeId)->first(['name']);
            $enclosingNode = $nodeRow !== null ? (string) $nodeRow->name : null;

            $edges = DB::table('graph_edges')
                ->where('graph_run_id', (int) $runId)
                ->where('type', 'CALLS')
                ->where(function ($q) use ($nodeId): void {
                    $q->where('source_node_id', (int) $nodeId)
                        ->orWhere('target_node_id', (int) $nodeId);
                })
                ->get(['source_node_id', 'target_node_id']);
            $neighborIds = [];
            foreach ($edges as $e) {
                $neighborIds[] = (int) $e->source_node_id;
                $neighborIds[] = (int) $e->target_node_id;
            }
            if ($neighborIds !== []) {
                $names = DB::table('graph_nodes')
                    ->whereIn('id', array_values(array_unique($neighborIds)))
                    ->pluck('name', 'id')
                    ->all();
                foreach ($edges as $e) {
                    if ((int) $e->target_node_id === (int) $nodeId && isset($names[(int) $e->source_node_id])) {
                        $callers[] = (string) $names[(int) $e->source_node_id];
                    }
                    if ((int) $e->source_node_id === (int) $nodeId && isset($names[(int) $e->target_node_id])) {
                        $callees[] = (string) $names[(int) $e->target_node_id];
                    }
                }
            }
        }

        $answeredQ = $kari->questions->first(fn (Question $q): bool => (bool) $q->getAttribute('answer_exists'));
        $answerText = null;
        if ($answeredQ !== null) {
            $ans = DB::table('answers')
                ->leftJoin('question_options', 'question_options.id', '=', 'answers.question_option_id')
                ->where('answers.question_id', $answeredQ->id)
                ->first(['answers.body as free_body', 'question_options.body as opt_body']);
            if ($ans !== null) {
                $answerText = trim(((string) ($ans->opt_body ?? '')).' '.((string) ($ans->free_body ?? '')));
            }
        }

        return [
            'origin_symbol' => $cand->origin_symbol ?? null,
            'origin_value' => $cand->origin_value ?? null,
            'origin_location' => $cand !== null && $cand->origin_file !== null
                ? "{$cand->origin_file}:{$cand->origin_start_line}"
                : null,
            'use_location' => "{$latestLoc->file_path}:{$latestLoc->line}",
            'comparison_expression' => $cand->comparison_expression ?? $latestLoc->snippet,
            'enclosing_node' => $enclosingNode,
            'related_callers' => array_values(array_unique($callers)),
            'related_callees' => array_values(array_unique($callees)),
            'answer_summary' => $answerText !== '' ? $answerText : null,
            'auto_code_modified' => false,
            'note' => 'AI はコードを自動変更しません。上記の定数・比較条件・関連処理を開発者が確認・修正し、再取込みしてください。',
        ];
    }
}

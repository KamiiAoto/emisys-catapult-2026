<?php

declare(strict_types=1);

namespace App\Queries;

use App\Ai\QuestionGenerationInput;
use App\Models\GraphRun;
use App\Models\Kari;
use App\Models\ReviewPrecedent;
use App\MosaicCode\Evidence\A1CandidateInputBuilder;
use App\MosaicCode\Evidence\CandidateEvidenceMatcher;
use App\MosaicCode\Precedents\PrecedentMatcher;
use App\Services\AdoptionEvidence;
use Illuminate\Support\Facades\DB;

/**
 * 既知 KARI（目印付き・候補採用の双方）に対して、
 * 説明・コード断片を一次根拠とし、保存済みグラフ・G3 候補・根拠文書・蓄積参考事例（評価込み）を統合して
 * 構造化 A1 入力（`a1_candidate_input_v1`）を読取り専用で解決する。
 *
 * - 未承認 G3 候補の自動登録や送付は一切行わない。
 * - 蓄積された参考事例と評価結果はプレビューだけでなく実際の A1 入力にも reference_precedents として反映する。
 * - 過去の正式値・合意は転用しない（facts_transferable = false）。
 */
final class KariStructuredInputResolver
{
    /**
     * @return array<string, mixed>|null
     */
    public static function resolve(Kari $kari, QuestionGenerationInput $baseInput): ?array
    {
        $locations = KariInputHash::locations($kari);
        if ($locations->count() !== 1) {
            return null;
        }
        $location = $locations->first();
        $isAdopted = ($kari->source_type ?? Kari::SOURCE_MARKER) === Kari::SOURCE_CANDIDATE_ADOPTED;
        if ($location === null || (! $location->marker_present && ! $isAdopted)) {
            return null;
        }

        $importId = (int) $location->import_id;
        $import = DB::table('imports')
            ->where('id', $importId)
            ->first(['id', 'commit_sha', 'declared_version', 'declared_scope']);
        $targetVersion = $import !== null && $import->declared_version !== null ? (string) $import->declared_version : null;
        $targetScope = $import !== null && $import->declared_scope !== null ? (string) $import->declared_scope : null;

        $latest = $kari->project->latestSucceededImport()->first();
        if ($latest?->id !== $importId) {
            return null;
        }
        $published = GraphRun::latestPublished($importId);
        if ($isAdopted && $published === null) {
            return null;
        }

        $evidenceDocs = DB::table('import_evidence_documents')
            ->where('import_id', $importId)
            ->orderBy('path')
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

        $candRow = null;
        $enclosingNode = null;
        $calledBy = [];
        $calls = [];

        if ($published !== null) {
            if ($isAdopted) {
                $candRow = AdoptionEvidence::candidate($kari, $latest, $published);
                if ($candRow === null || $published->reviewCandidates()->where('overlaps_kari_code', $kari->code)
                    ->where('g7_verified', true)->where('g7_outcome', 'candidate')->count() !== 1) {
                    return null;
                }
            } else {
                $matches = $published->reviewCandidates()->where('overlaps_kari_code', $kari->code)->limit(2)->get();
                if ($matches->count() > 1) {
                    return null;
                }
                $candRow = $matches->first();
            }

            $link = DB::table('graph_kari_links')
                ->where('graph_run_id', $published->id)
                ->where('kari_location_id', $location->id)
                ->first(['node_id']);

            $nodeId = $candRow->node_id ?? $link?->node_id;
            if ($nodeId !== null) {
                $nodeRow = DB::table('graph_nodes')->where('id', (int) $nodeId)->first(['name']);
                $enclosingNode = $nodeRow !== null ? (string) $nodeRow->name : null;

                $callEdges = DB::table('graph_edges')
                    ->where('graph_run_id', $published->id)
                    ->where('type', 'CALLS')
                    ->where(function ($q) use ($nodeId): void {
                        $q->where('source_node_id', (int) $nodeId)
                            ->orWhere('target_node_id', (int) $nodeId);
                    })
                    ->get(['source_node_id', 'target_node_id']);

                $neighborIds = [];
                foreach ($callEdges as $e) {
                    if ((int) $e->source_node_id === (int) $nodeId) {
                        $neighborIds[] = (int) $e->target_node_id;
                    }
                    if ((int) $e->target_node_id === (int) $nodeId) {
                        $neighborIds[] = (int) $e->source_node_id;
                    }
                }
                if ($neighborIds !== []) {
                    $nodeNames = DB::table('graph_nodes')
                        ->whereIn('id', array_values(array_unique($neighborIds)))
                        ->pluck('name', 'id')
                        ->all();
                    foreach ($callEdges as $e) {
                        if ((int) $e->target_node_id === (int) $nodeId && isset($nodeNames[(int) $e->source_node_id])) {
                            $calledBy[] = (string) $nodeNames[(int) $e->source_node_id];
                        }
                        if ((int) $e->source_node_id === (int) $nodeId && isset($nodeNames[(int) $e->target_node_id])) {
                            $calls[] = (string) $nodeNames[(int) $e->target_node_id];
                        }
                    }
                }
            }
        }

        $originSymbol = $candRow !== null
            ? (string) ($candRow->origin_symbol ?? ($candRow->constant_name !== null ? 'self::'.$candRow->constant_name : $kari->code))
            : (string) $kari->code;

        $siblingCandidates = [];
        if ($published !== null && $candRow !== null) {
            $siblings = DB::table('graph_review_candidates')
                ->where('graph_run_id', $published->id)
                ->where('file_path', (string) $candRow->file_path)
                ->where('start_line', (int) $candRow->start_line)
                ->where('g7_verified', true)
                ->where('id', '!=', (int) $candRow->id)
                ->orderBy('start_offset')
                ->get(['origin_symbol', 'comparison_expression', 'match_kind', 'operator']);
            foreach ($siblings as $sib) {
                $siblingCandidates[] = [
                    'origin_symbol' => (string) ($sib->origin_symbol ?? ''),
                    'comparison_expression' => (string) ($sib->comparison_expression ?? ''),
                    'match_kind' => (string) ($sib->match_kind ?? ''),
                    'operator' => (string) ($sib->operator ?? ''),
                    'relation' => 'same_line_separate_candidate',
                    'included_in_question' => false,
                ];
            }
        }

        $targetExpression = (string) ($candRow->comparison_expression ?? $baseInput->snippet);
        $questionScope = [
            'mode' => $isAdopted ? 'single_candidate_only' : 'default',
            'target_candidate_id' => $candRow !== null ? (int) $candRow->id : null,
            'target_origin_symbol' => $originSymbol,
            'target_comparison_expression' => $targetExpression,
            'target_file' => (string) $location->file_path,
            'target_line' => (int) $location->line,
            'target_offset' => $candRow !== null ? (int) $candRow->start_offset : null,
            'target_version' => $targetVersion ?? ($import !== null && $import->commit_sha ? substr((string) $import->commit_sha, 0, 12) : null),
            'sibling_candidates_excluded' => $siblingCandidates,
            'scope_instruction' => $isAdopted
                ? "質問対象は採用した候補（{$originSymbol} / {$targetExpression}）の未決仕様のみに限定すること。同一行や周辺コードに含まれる別候補・別条件は根拠なく追加質問しない。関連条件は対象候補の仕様確定に不可欠な場合に限り、理由を添えて最小限のみ確認すること。"
                : '質問対象は当該仮置きの未決仕様に限定し、無関係な周辺条件を根拠なく追加質問しないこと。',
        ];

        $candidatePayload = [
            'file' => (string) $location->file_path,
            'start_line' => (int) $location->line,
            'end_line' => (int) $location->line,
            'start_offset' => (int) ($candRow->start_offset ?? 0),
            'end_offset' => (int) ($candRow->end_offset ?? 0),
            'match_kind' => (string) ($candRow->match_kind ?? 'direct'),
            'constant_name' => $candRow->constant_name ?? null,
            'token' => $originSymbol,
            'operator' => $candRow->operator ?? null,
            'side' => $candRow->side ?? null,
            'enclosing_scope' => $candRow->enclosing_scope ?? $enclosingNode,
            'full_line_quote' => $baseInput->snippet,
            'origin_info' => [
                'kind' => (string) ($candRow->origin_kind ?? ($isAdopted ? 'class_const' : 'kari_marker')),
                'symbol' => $originSymbol,
                'value' => $candRow !== null && $candRow->origin_value !== null ? (string) $candRow->origin_value : null,
                'status' => (string) ($candRow->origin_status ?? 'unresolved'),
                'location' => null,
            ],
            'via' => $candRow !== null && $candRow->via_variable !== null ? ['variable' => (string) $candRow->via_variable] : null,
            'comparison' => [
                'expression' => $targetExpression,
            ],
            'question_scope' => $questionScope,
            'g7_verified' => (bool) ($candRow->g7_verified ?? false),
            'g7_outcome' => (string) ($candRow->g7_outcome ?? 'unverified'),
            'g7_classification' => $candRow->g7_classification ?? null,
        ];

        $matcher = new CandidateEvidenceMatcher;
        $evidenceResult = $matcher->match(
            $candidatePayload,
            $evidenceDocs,
            $targetVersion,
            $targetScope,
        );

        // Include the KARI's own description & code snippet as primary evidence, labeling marker vs adopted origin cleanly.
        $primaryText = trim($baseInput->description);
        $primaryStance = $primaryText !== ''
            ? $matcher->classifyDocStance($primaryText)
            : 'unclear';
        $primaryEvidence = [
            'path' => (string) $location->file_path,
            'doc_kind' => $isAdopted ? 'candidate_adopted' : 'kari_marker',
            'title' => $isAdopted ? "候補採用仮置き（目印なし） {$kari->code}" : "既知仮置き（目印付き） {$kari->code}",
            'line_start' => (int) $location->line,
            'line_end' => (int) $location->line,
            'quote' => $primaryText !== '' ? $primaryText : $baseInput->snippet,
            'content_sha256' => hash('sha256', $primaryText."\n".$baseInput->snippet),
            'declared_version' => $targetVersion,
            'declared_scope' => $targetScope,
            'version_match' => $targetVersion !== null ? 'match' : 'unspecified',
            'scope_match' => $targetScope !== null ? 'match' : 'unspecified',
            'match_reasons' => [$isAdopted ? 'candidate_adopted_primary' : 'kari_marker_primary'],
            'doc_stance' => $primaryStance,
            'stance_is_heuristic' => true,
            'usable_for_current_target' => true,
            'exclusion_reason' => null,
        ];

        $combinedUsable = array_merge([$primaryEvidence], $evidenceResult['usable_evidences']);
        $stances = array_column($combinedUsable, 'doc_stance');
        // 個別の合意表現は競合検出にのみ使用し、正式合意には版・範囲を照合した Matcher の判定を使う。
        $hasAgreed = in_array('agreed', $stances, true);
        $hasUndecided = in_array('undecided', $stances, true);
        // 同一対象の異値合意は文書ごとの stance だけでは復元できない。
        $hasConflict = $evidenceResult['assessment_status'] === 'conflicting_evidence'
            || in_array('conflicting', $stances, true)
            || ($hasAgreed && $hasUndecided);
        if ($hasConflict) {
            $assessmentStatus = 'conflicting_evidence';
        } elseif (in_array('technical_non_spec', $stances, true)) {
            $assessmentStatus = 'technical_non_spec';
        } elseif ($hasUndecided) {
            $assessmentStatus = 'undecided';
        } elseif ($evidenceResult['assessment_status'] === 'formal_agreed') {
            $assessmentStatus = 'formal_agreed';
        } else {
            $assessmentStatus = 'insufficient_evidence';
        }

        $statusLabel = match ($assessmentStatus) {
            'conflicting_evidence' => '相反する根拠あり（確認必須）',
            'formal_agreed' => '正式合意済み（根拠あり・要確認）',
            'undecided' => '未決（根拠あり・確認候補）',
            'technical_non_spec' => '技術パラメータ（根拠あり・要確認）',
            default => '根拠不足（保留）',
        };

        $missing = array_values(array_filter(
            $evidenceResult['missing_information'],
            static fn (string $m): bool => ! in_array($m, ['no_same_version_basis_doc', 'formal_spec_vs_tentative_unconfirmed', 'human_confirmation_before_closing', 'decision_maker_confirmation_required'], true),
        ));
        if ($assessmentStatus === 'insufficient_evidence') {
            $missing[] = 'formal_spec_vs_tentative_unconfirmed';
        }
        if ($assessmentStatus === 'formal_agreed' || $assessmentStatus === 'technical_non_spec') {
            $missing[] = 'human_confirmation_before_closing';
        } else {
            $missing[] = 'decision_maker_confirmation_required';
        }

        $evidenceResult['assessment_status'] = $assessmentStatus;
        $evidenceResult['status_label'] = $statusLabel;
        $evidenceResult['usable_evidences'] = $combinedUsable;
        $evidenceResult['missing_information'] = array_values(array_unique($missing));

        // Connect accumulated reference precedents + feedback ratings to ACTUAL normal A1 structured input!
        // Respect PR-B privacy boundary: human precedents are project-private unless explicitly shared,
        // and synthetic pretrain examples require explicit opt-in (`config('graph.include_pretrained_roles', false)`).
        $includePretrained = (bool) config('graph.include_pretrained_roles', false);
        $visiblePrecedents = ReviewPrecedent::query()
            ->with('feedbacks')
            ->where(function ($q) use ($kari, $includePretrained): void {
                $q->where(function ($own) use ($kari): void {
                    $own->where('project_id', $kari->project_id)
                        ->where('role_source', '!=', 'synthetic_pretrain');
                })->orWhere(function ($shared): void {
                    $shared->where('is_shared_pattern', true)
                        ->where('role_source', '!=', 'synthetic_pretrain');
                });
                if ($includePretrained) {
                    $q->orWhere('role_source', 'synthetic_pretrain');
                }
            })
            ->orderByDesc('id')
            ->get();
        foreach ($visiblePrecedents as $pattern) {
            if (! $pattern->is_synthetic && (int) $pattern->project_id !== $kari->project_id) {
                $pattern->question_pattern = null;
                $pattern->conditions_to_verify = [];
                $pattern->effective_evidence_types = [];
                $pattern->title = '共有パターン #'.$pattern->id;
            }
        }
        $precedentGuidance = (new PrecedentMatcher)->match(
            [...$candidatePayload, 'evidence_match' => $evidenceResult],
            $visiblePrecedents,
            projectId: $kari->project_id,
        );

        $built = (new A1CandidateInputBuilder)->build(
            candidate: $candidatePayload,
            evidenceResult: $evidenceResult,
            snapshot: [
                'import_id' => $importId,
                'graph_run_id' => $published?->id,
                'revision' => $import !== null && $import->commit_sha ? substr((string) $import->commit_sha, 0, 12) : 'unknown',
                'full_revision' => $import !== null && $import->commit_sha ? (string) $import->commit_sha : null,
            ],
            usageRelations: [
                'enclosing_node' => $enclosingNode,
                'called_by' => array_values(array_unique($calledBy)),
                'calls' => array_values(array_unique($calls)),
            ],
            precedentGuidance: $precedentGuidance,
        );

        // 採用は人の判断。文書の未決・合意や過去事例の役割推定とは区別する。
        $built['adopted'] = $isAdopted;
        $built['target_unclear'] = $isAdopted && (preg_match('/対象不明|対象が不明|曖昧|旧版|どちらか|または|又は/u', $primaryText) === 1
            || (count($combinedUsable) === 1 && ! preg_match('/予約|受付|開始|終了|時刻|料金|単価|貸出|注文|購入|利用|申込|配送|返却|キャンセル|会員|在庫|割引|送料|支払|期限/u', $primaryText)));
        $built['adopted_subject'] = null;
        if ($isAdopted && $primaryStance === 'unclear' && $evidenceResult['excluded_evidences'] === []
            && count($combinedUsable) === 1
            && preg_match('/^(?:予約|貸出|注文|購入|利用|申込|受付|配送|返却|キャンセル)(?:できる|可能な?|の)?(?:日数|件数|人数|回数|個数|金額|料金|時間|期間|数量|枠)(?:の)?(?:上限|下限|制限|最大値|最小値)$/u', $primaryText)) {
            $built['adopted_subject'] = $primaryText;
        }
        $built['evidence_digest'] = hash('sha256', serialize([$targetVersion, $targetScope, $evidenceDocs]));

        $built['context_hash'] = hash('sha256', serialize($built));

        return $built;
    }
}

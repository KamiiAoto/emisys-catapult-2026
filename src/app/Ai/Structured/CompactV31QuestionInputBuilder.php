<?php

declare(strict_types=1);

namespace App\Ai\Structured;

/**
 * 内部反映情報（`internal_binding`）と外部 AI 送信データ（`ai_payload`）を完全分離する
 * A1 軽量入力版 v3.1（`a1_candidate_input_v3_1`）。
 *
 * - 内部（`internal_binding`）：ファイル・行・バイト位置・シンボル・ノード・版・ハッシュをそのまま保持し、
 *   回答が返った後に開発者が反映箇所を特定できる状態を維持する。
 * - 外部 AI 送信用（`ai_payload`）：定数名・変数名・クラス名・PHP スニペットを一切含めず、
 *   値の役割・用途と根拠本文の業務条件（部屋別料金表など）だけを渡す。
 * - 事例や根拠の自由記述は外部へ転記しない。
 */
final class CompactV31QuestionInputBuilder
{
    public const SCHEMA_VERSION = 'a1_candidate_input_v3_1';

    public function __construct(
        private readonly BusinessTermSanitizer $sanitizer = new BusinessTermSanitizer,
    ) {}

    /**
     * 外部 AI 送信用ペイロード（内部識別子・コード断片 0%）。
     *
     * @param  array<string, mixed>  $v2Input  `A1CandidateInputBuilder::build()` 形式の配列
     * @return array<string, mixed>
     */
    public function projectForAi(array $v2Input, ?string $predictedRole = null): array
    {
        $status = (string) ($v2Input['assessment_status'] ?? 'insufficient_evidence');
        $impl = is_array($v2Input['current_implementation'] ?? null) ? $v2Input['current_implementation'] : [];
        $usage = is_array($v2Input['usage'] ?? null) ? $v2Input['usage'] : [];

        $operator = isset($impl['comparison_operator']) && is_string($impl['comparison_operator'])
            ? $impl['comparison_operator']
            : null;
        $snippet = (string) ($usage['comparison_snippet'] ?? ($impl['comparison_expression'] ?? ''));
        $usageSummary = $this->sanitizer->describeUsage($operator, $snippet, $predictedRole);

        // 外部には固定語彙のみ。引用、値、事例の自由記述、内部バインディングは渡さない。
        $terms = ['予約', '受付開始', '終了時刻', '貸出', '注文', '購入', '利用', '申込', '配送', '返却', 'キャンセル', '刻み幅', '日数', '件数', '人数', '回数', '個数', '金額', '料金', '時間', '期間', '数量', '上限', '下限', '部屋別', '部屋種別', '税込', '税抜', '端数', '平日', '休日'];
        $labels = [];
        foreach ($v2Input['evidences'] ?? [] as $evidence) {
            if (! ($evidence['usable_for_current_target'] ?? true)) {
                continue;
            }
            foreach ($terms as $term) {
                if (str_contains((string) ($evidence['quote'] ?? ''), $term)) {
                    $labels[$term] = true;
                }
            }
        }
        $payload = [
            'status' => $status,
            'target' => implode('・', array_keys($labels)) ?: '対象の業務条件',
            'decision' => $status === 'conflicting_evidence'
                ? '根拠が相反しています。正式な値・単位・適用範囲を中立に確認する'
                : '正式な値と単位を確認する',
            'current' => ['usage' => $usageSummary],
            'scope_note' => '対象の条件だけを確認し、別条件や具体値を推測しない',
        ];
        if (! empty($v2Input['reference_precedents']['matched_precedents'])) {
            $payload['check_hints'] = ['今回の対象版と適用範囲を照合する'];
        }

        return $payload;
    }

    /**
     * 開発者向けの内部反映バインディング情報（外部 AI へは絶対に送らない）。
     *
     * @param  array<string, mixed>  $v2Input
     * @return array<string, mixed>
     */
    public function buildInternalBinding(array $v2Input, ?string $predictedRole = null): array
    {
        $impl = is_array($v2Input['current_implementation'] ?? null) ? $v2Input['current_implementation'] : [];
        $scope = is_array($v2Input['question_scope'] ?? null) ? $v2Input['question_scope'] : [];
        $usage = is_array($v2Input['usage'] ?? null) ? $v2Input['usage'] : [];

        return [
            'source_input_hash' => $v2Input['input_hash'] ?? null,
            'target_candidate_id' => $scope['target_candidate_id'] ?? null,
            'file' => $impl['file'] ?? null,
            'start_line' => $impl['start_line'] ?? null,
            'end_line' => $impl['end_line'] ?? null,
            'start_offset' => $impl['start_offset'] ?? null,
            'end_offset' => $impl['end_offset'] ?? null,
            'origin_symbol' => $impl['origin_symbol'] ?? null,
            'origin_value' => $impl['origin_value'] ?? null,
            'origin_location' => $impl['origin_location'] ?? null,
            'via' => $impl['via'] ?? null,
            'enclosing_node' => $usage['enclosing_node'] ?? null,
            'target_version' => $impl['target_version'] ?? null,
            'target_scope' => $impl['target_scope'] ?? null,
            'commit_sha' => $impl['commit_sha'] ?? null,
            'import_id' => $impl['import_id'] ?? null,
            'graph_run_id' => $impl['graph_run_id'] ?? null,
            'predicted_role' => $predictedRole,
        ];
    }

    /**
     * 内部バインディングと外部 AI 送信用軽量ペイロードを明確に分離した封筒を返す。
     *
     * @param  array<string, mixed>  $v2Input
     * @return array{schema_version: string, internal_binding: array<string, mixed>, ai_payload: array<string, mixed>}
     */
    public function buildEnvelope(array $v2Input, ?string $predictedRole = null): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'internal_binding' => $this->buildInternalBinding($v2Input, $predictedRole),
            'ai_payload' => $this->projectForAi($v2Input, $predictedRole),
        ];
    }
}

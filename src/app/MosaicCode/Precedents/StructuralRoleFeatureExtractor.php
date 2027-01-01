<?php

declare(strict_types=1);

namespace App\MosaicCode\Precedents;

use App\Models\ReviewPrecedent;

/**
 * 比較式・値の由来・演算・用途・包含／呼出関係から、
 * 業務名や具体的な数値に過度に依存しない構造特徴ベクトルを抽出する。
 *
 * - 具体的な数値（例: 9, 10, 18, 30）や時刻リテラル（例: "09:00"）は保持せず、
 *   粗い値型（positive_int / clock_time 等）へ正規化する。
 * - 業務固有語（予約・倉庫・工場等）や定数名は特徴キーに入れない。
 */
final class StructuralRoleFeatureExtractor
{
    /**
     * @var array<string, float>
     */
    private const FEATURE_WEIGHTS = [
        'match_kind:' => 0.7,
        'origin_kind:' => 0.7,
        'op_family:' => 1.3,
        'op_exact:' => 0.8,
        'operand_side:' => 0.4,
        'value_shape:' => 0.6,
        'usage_shape:' => 1.4,
        'expr_has_modulo' => 2.4,
        'expr_has_modulo_zero' => 2.6,
        'expr_has_arithmetic_offset' => 1.3,
        'expr_has_time_extraction' => 2.0,
        'expr_has_count_or_size' => 1.5,
        'expr_has_duration_op' => 1.6,
        'expr_has_array_lookup' => 0.9,
        'expr_has_compound_bool' => 0.6,
        'usage_returns_error_list' => 1.6,
        'usage_is_guard_return' => 1.7,
        'usage_is_retry_or_loop' => 2.2,
        'usage_is_throw_guard' => 1.5,
        'usage_has_callers' => 0.8,
        'usage_has_callees' => 0.7,
        'call_fan_in:' => 0.6,
        'call_fan_out:' => 0.5,
        'ctx_is_technical_guard' => 2.5,
        'ctx_is_temporal_schedule' => 2.0,
        'ctx_is_step_modulus' => 2.2,
        'ctx_is_upper_cap' => 1.4,
        'ctx_is_lower_floor' => 1.4,
        'evidence_stance:' => 1.2,
    ];

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array{enclosing_node?: ?string, called_by?: list<string>, calls?: list<string>}  $usageRelations
     * @return array<string, float>
     */
    public function extract(array $candidate, array $usageRelations = []): array
    {
        $originInfo = is_array($candidate['origin_info'] ?? null) ? $candidate['origin_info'] : [];
        $evidenceMatch = is_array($candidate['evidence_match'] ?? null) ? $candidate['evidence_match'] : [];
        $comparison = is_array($candidate['comparison'] ?? null) ? $candidate['comparison'] : [];

        $matchKind = (string) ($candidate['match_kind'] ?? 'direct');
        $originKind = (string) ($originInfo['kind'] ?? 'class_const');
        $operator = trim((string) ($candidate['operator'] ?? ($comparison['operator'] ?? '')));
        $side = trim((string) ($candidate['side'] ?? ($comparison['side'] ?? '')));
        $expr = (string) ($comparison['expression'] ?? ($candidate['full_line_quote'] ?? ''));
        $fullLine = (string) ($candidate['full_line_quote'] ?? $expr);
        $rawValue = $originInfo['value'] ?? null;
        $stance = (string) ($evidenceMatch['assessment_status'] ?? 'insufficient_evidence');

        // Optional rich context snippet (if caller supplies enclosing block / caller context for offline eval or future AST pass)
        $blockContext = is_string($candidate['usage_context'] ?? null) ? $candidate['usage_context'] : '';
        $syntaxSurface = trim($expr.' '.$fullLine.' '.$blockContext);

        $evText = '';
        foreach ($evidenceMatch['usable_evidences'] ?? [] as $ev) {
            if (is_array($ev)) {
                $evText .= ' '.(string) ($ev['title'] ?? '').' '.(string) ($ev['quote'] ?? '');
            }
        }
        $contextText = trim($evText.' '.$blockContext);

        $features = [];
        // When real PHP AST context features are attached (from StructuralContextAnalyzer at import time),
        // use them directly as the representation-invariant backbone!
        if (is_array($candidate['structural_features_json'] ?? null) && $candidate['structural_features_json'] !== []) {
            foreach ($candidate['structural_features_json'] as $k => $v) {
                if (is_string($k) && (is_int($v) || is_float($v)) && (float) $v > 0.0) {
                    $features[$k] = (float) $v;
                }
            }
            $this->add($features, "evidence_stance:{$stance}");
            $callers = is_array($usageRelations['called_by'] ?? null) ? $usageRelations['called_by'] : [];
            $callees = is_array($usageRelations['calls'] ?? null) ? $usageRelations['calls'] : [];
            if (count($callers) > 0) {
                $this->add($features, 'usage_has_callers');
            }
            if (count($callees) > 0) {
                $this->add($features, 'usage_has_callees');
            }
            ksort($features, SORT_STRING);

            return $features;
        }

        $this->add($features, "match_kind:{$matchKind}");
        $this->add($features, "origin_kind:{$originKind}");
        $this->add($features, 'op_exact:'.($operator !== '' ? $operator : 'unknown'));
        $this->add($features, 'op_family:'.$this->operatorFamily($operator, $expr));
        if ($side === 'left' || $side === 'right') {
            $this->add($features, "operand_side:{$side}");
        }

        $valueShape = $this->valueShape($rawValue);
        $this->add($features, "value_shape:{$valueShape}");
        $this->add($features, 'usage_shape:'.$this->usageShape($matchKind, $operator, $expr, $valueShape));
        $this->add($features, "evidence_stance:{$stance}");

        // Expression syntax features (value- & business-name-agnostic)
        $hasModulo = str_contains($expr, '%') || str_contains($fullLine, '%') || $operator === '%';
        if ($hasModulo) {
            $this->add($features, 'expr_has_modulo');
            if (preg_match('/%\s*[^=!]+\s*(?:===|!==|==|!=)\s*0\b/', $syntaxSurface) === 1) {
                $this->add($features, 'expr_has_modulo_zero');
            }
        }
        if (preg_match('/->(?:modify|add|sub|addDays|subDays|addHours|subHours|addMinutes|subMinutes)\s*\(|[\+\-]\s*\d/', $syntaxSurface) === 1) {
            $this->add($features, 'expr_has_arithmetic_offset');
        }
        if ($valueShape === 'clock_time'
            || preg_match('/->format\s*\(\s*[\'"](?:G|H|i|H:i|H:i:s|G:i)[\'"]\s*\)|DateTimeImmutable|DateTime|Carbon/', $syntaxSurface) === 1) {
            $this->add($features, 'expr_has_time_extraction');
        }
        if (preg_match('/\b(?:count|sizeof|strlen|mb_strlen|array_count_values)\s*\(/', $syntaxSurface) === 1) {
            $this->add($features, 'expr_has_count_or_size');
        }
        if (preg_match('/->(?:minutes|seconds|hours|days|diff|getTimestamp)\s*\(|\btime\s*\(|\bmicrotime\s*\(/', $syntaxSurface) === 1) {
            $this->add($features, 'expr_has_duration_op');
        }
        if (str_contains($syntaxSurface, '[') && str_contains($syntaxSurface, ']') && ! str_contains($syntaxSurface, '[] =')) {
            $this->add($features, 'expr_has_array_lookup');
        }
        if (str_contains($fullLine, '&&') || str_contains($fullLine, '||')) {
            $this->add($features, 'expr_has_compound_bool');
        }

        // Control-flow / usage features (explicit flags or syntax patterns)
        $usageFlags = is_array($candidate['structural_flags'] ?? null) ? $candidate['structural_flags'] : [];
        if (($usageFlags['returns_error_list'] ?? false) === true
            || preg_match('/\$[a-zA-Z_][a-zA-Z0-9_]*\[\]\s*=|errors\[\]\s*=/', $syntaxSurface) === 1) {
            $this->add($features, 'usage_returns_error_list');
        }
        if (($usageFlags['is_guard_return'] ?? false) === true
            || preg_match('/\breturn\s+(?:false|null|true)\s*;/', $syntaxSurface) === 1) {
            $this->add($features, 'usage_is_guard_return');
        }
        if (($usageFlags['is_retry_or_loop'] ?? false) === true
            || preg_match('/\b(?:while|for|do)\s*\(|\b(?:u?sleep|retry|backoff)\s*\(/i', $syntaxSurface) === 1) {
            $this->add($features, 'usage_is_retry_or_loop');
        }
        if (($usageFlags['is_throw_guard'] ?? false) === true
            || preg_match('/\bthrow\s+new\b/', $syntaxSurface) === 1) {
            $this->add($features, 'usage_is_throw_guard');
        }

        // Containment & call-graph relation features
        $callers = is_array($usageRelations['called_by'] ?? null) ? $usageRelations['called_by'] : [];
        $callees = is_array($usageRelations['calls'] ?? null) ? $usageRelations['calls'] : [];
        $callerCount = isset($candidate['caller_count']) ? (int) $candidate['caller_count'] : count($callers);
        $calleeCount = isset($candidate['callee_count']) ? (int) $candidate['callee_count'] : count($callees);

        if ($callerCount > 0) {
            $this->add($features, 'usage_has_callers');
        }
        if ($calleeCount > 0) {
            $this->add($features, 'usage_has_callees');
        }
        $this->add($features, 'call_fan_in:'.$this->bucketCount($callerCount));
        $this->add($features, 'call_fan_out:'.$this->bucketCount($calleeCount));

        // Technical / temporal / step / bound structural context (NO business-domain names)
        $symbol = (string) ($originInfo['symbol'] ?? $candidate['token'] ?? '');
        $roleCueText = $contextText.' '.$symbol;
        if ($stance === 'technical_non_spec'
            || ($usageFlags['technical_guard'] ?? false) === true
            || preg_match('/\b(?:timeout|retry|backoff|ttl|cache|socket|polling|heartbeat|debounce|batch|chunk|health|maintenance|cron|buffer|throttle|wait)\b|技術パラメータ|内部ガード|タイムアウト|リトライ|ポーリング|再試行|待機|ヘルスチェック|メンテナンス/iu', $roleCueText) === 1) {
            $this->add($features, 'ctx_is_technical_guard');
        }
        if ($hasModulo
            || preg_match('/\b(?:slot|step|interval|granularity|modulus|unit)\b|刻み|単位/iu', $roleCueText) === 1) {
            $this->add($features, 'ctx_is_step_modulus');
        }
        if ($valueShape === 'clock_time'
            || ($usageFlags['temporal_schedule'] ?? false) === true
            || preg_match('/\b(?:open|close|opening|closing|deadline|cutoff|window|schedule)\b|締切|期限|開始時刻|終了時刻|営業時間|受付/iu', $roleCueText) === 1) {
            $this->add($features, 'ctx_is_temporal_schedule');
        }
        if (in_array($operator, ['>=', '>'], true)
            || preg_match('/\b(?:max|maximum|limit|cap|ceiling|quota)\b|上限|最大/iu', $roleCueText) === 1) {
            if (! $hasModulo && $valueShape !== 'clock_time' && $valueShape !== 'zero') {
                $this->add($features, 'ctx_is_upper_cap');
            }
        }
        if (in_array($operator, ['<', '<='], true)
            || preg_match('/\b(?:min|minimum|floor|least)\b|下限|最小/iu', $roleCueText) === 1) {
            if (! $hasModulo && $valueShape !== 'clock_time') {
                $this->add($features, 'ctx_is_lower_floor');
            }
        }

        ksort($features, SORT_STRING);

        return $features;
    }

    /**
     * 既存の保存済み ReviewPrecedent（structural_features_json 未保存の古い/架空事例）から
     * 互換用の構造特徴ベクトルを再構築する。
     *
     * @return array<string, float>
     */
    public function fromPrecedent(ReviewPrecedent $precedent): array
    {
        if (is_array($precedent->structural_features_json) && $precedent->structural_features_json !== []) {
            $normalized = [];
            foreach ($precedent->structural_features_json as $k => $v) {
                if ((float) $v > 0.0) {
                    $normalized[$k] = (float) $v;
                }
            }
            if ($normalized !== []) {
                ksort($normalized, SORT_STRING);

                return $normalized;
            }
        }

        $features = [];
        $this->add($features, 'match_kind:'.$precedent->match_kind);
        $this->add($features, 'origin_kind:'.$precedent->origin_kind);
        $this->add($features, 'op_family:'.$precedent->operator_family);
        $this->add($features, 'usage_shape:'.$precedent->usage_shape);
        $this->add($features, 'evidence_stance:'.$precedent->evidence_pattern);

        $valueShape = match ($precedent->value_kind) {
            'time_string' => 'clock_time',
            'integer' => 'positive_int',
            'decimal' => 'decimal',
            default => 'unknown',
        };
        $this->add($features, "value_shape:{$valueShape}");

        if ($precedent->usage_shape === 'modulo_step' || $precedent->operator_family === 'modulo') {
            $this->add($features, 'expr_has_modulo');
            $this->add($features, 'ctx_is_step_modulus');
        }
        if ($precedent->usage_shape === 'time_of_day_bound' || $valueShape === 'clock_time') {
            $this->add($features, 'expr_has_time_extraction');
            $this->add($features, 'ctx_is_temporal_schedule');
        }
        if ($precedent->value_role === 'technical_guard') {
            $this->add($features, 'ctx_is_technical_guard');
        } elseif ($precedent->value_role === 'upper_limit') {
            $this->add($features, 'ctx_is_upper_cap');
        } elseif ($precedent->value_role === 'lower_limit') {
            $this->add($features, 'ctx_is_lower_floor');
        }

        ksort($features, SORT_STRING);

        return $features;
    }

    /**
     * 画面表示用に構造特徴キーを分かりやすい日本語ラベルへ変換する。
     */
    public function describeFeature(string $key): string
    {
        return match ($key) {
            'expr_has_modulo' => '剰余演算（%）あり',
            'expr_has_modulo_zero' => '剰余と0の比較あり',
            'expr_has_arithmetic_offset' => '加減算・期間オフセットあり',
            'expr_has_time_extraction' => '時刻・日時抽出あり',
            'expr_has_count_or_size' => '件数・長さ計測関数あり',
            'expr_has_duration_op' => '経過時間・差分演算あり',
            'expr_has_array_lookup' => '配列キー参照あり',
            'expr_has_compound_bool' => '複合条件（&&/||）内',
            'usage_returns_error_list' => '検証エラー蓄積文脈',
            'usage_is_guard_return' => '早期リターン（ガード）文脈',
            'usage_is_retry_or_loop' => 'ループ・待機・再試行文脈',
            'usage_is_throw_guard' => '例外送出ガード文脈',
            'usage_has_callers' => '呼出元ノードあり',
            'usage_has_callees' => '呼出先ノードあり',
            'ctx_is_technical_guard' => '技術ガード信号あり',
            'ctx_is_temporal_schedule' => '時間境界信号あり',
            'ctx_is_step_modulus' => '刻み・単位信号あり',
            'ctx_is_upper_cap' => '上限方向信号あり',
            'ctx_is_lower_floor' => '下限方向信号あり',
            'cmp_dir:at_or_above_threshold' => '正規化方向: 閾値以上（反転吸収済）',
            'cmp_dir:above_threshold' => '正規化方向: 閾値超過（反転吸収済）',
            'cmp_dir:below_threshold' => '正規化方向: 閾値未満（反転吸収済）',
            'cmp_dir:at_or_below_threshold' => '正規化方向: 閾値以下（反転吸収済）',
            'cmp_dir:equal_to_threshold' => '正規化方向: 一致比較',
            'cmp_dir:not_equal_to_threshold' => '正規化方向: 不一致比較',
            'cmp_dir:modulo_check' => '正規化方向: 剰余比較',
            'peer_shape:count_call' => '比較相手: 件数・長さ呼出し',
            'peer_shape:clock_extract' => '比較相手: 時刻抽出（format）',
            'peer_shape:datetime_offset' => '比較相手: 日時加減算',
            'peer_shape:duration_call' => '比較相手: 時間差分・経過時間',
            'peer_shape:modulo_operand' => '比較相手: 剰余演算',
            'peer_shape:method_call' => '比較相手: メソッド呼出し',
            'peer_shape:var_or_prop' => '比較相手: 変数・プロパティ',
            'cond_split_via_bool_var' => '条件分割（bool変数経由）',
            'cond_in_if' => 'if分岐条件として使用',
            'cond_is_helper_predicate' => '述語メソッドの戻り値',
            'flow_compound_condition' => '複合条件（&&/||）内',
            'flow_in_loop' => 'ループ内判定',
            'flow_has_sleep_call' => '待機（sleep/usleep）あり',
            'effect_appends_list' => '分岐効果: リスト/エラー追記',
            'effect_guard_return' => '分岐効果: ガード早期リターン',
            'effect_throws' => '分岐効果: 例外送出',
            'effect_loop_exit' => '分岐効果: ループ中断/継続',
            'effect_sets_flag' => '分岐効果: 単純代入のみ',
            'calc_op:mul' => '計算演算: 乗算（*）',
            'calc_op:div' => '計算演算: 除算（/）',
            'calc_op:add' => '計算演算: 加算（+）',
            'calc_op:sub' => '計算演算: 減算（-）',
            'calc_is_divisor' => '除数として使用',
            'calc_is_dividend' => '被除数として使用',
            'calc_is_multiplier' => '乗数として使用',
            'calc_is_additive_offset' => '加減オフセットとして使用',
            'calc_is_rounding_result' => '丸め関数（ceil/floor/round）内',
            'calc_is_decimal_factor' => '小数係数',
            'calc_peer_is_duration' => '計算相手に時間量あり',
            'calc_peer_is_count' => '計算相手に件数・長さあり',
            'calc_peer_is_var_or_prop' => '計算相手に変数量あり',
            'calc_is_div_by_duration' => '時間量の除数（単位換算構造）',
            'calc_is_mul_after_div_duration' => '時間除算結果への乗算（単価適用構造）',
            'calc_is_mul_decimal_factor' => '小数による乗算（倍率・料率構造）',
            'calc_in_return' => '戻り値計算式内',
            'calc_has_numeric_return_type' => '数値戻り値メソッド内',
            'calc_op:mod' => '計算演算: 剰余（%）',
            'mod_is_divisor' => '剰余の除数として使用',
            'mod_in_divisibility_check' => '割り切れ判定（% === 0 / !== 0）',
            'mod_in_validation_branch' => '検証分岐内の刻み・単位チェック',
            'mod_in_periodic_action' => 'ループ内の周期・間引き処理',
            'mod_in_value_expr' => '値計算・分割への利用',
            default => $key,
        };
    }

    /**
     * @param  array<string, float>  $features
     */
    private function add(array &$features, string $key): void
    {
        foreach (self::FEATURE_WEIGHTS as $prefix => $weight) {
            if ($key === $prefix || (str_ends_with($prefix, ':') && str_starts_with($key, $prefix))) {
                $features[$key] = $weight;

                return;
            }
        }
        $features[$key] = 1.0;
    }

    private function operatorFamily(string $operator, string $expr): string
    {
        if ($operator === '%' || str_contains($expr, '%')) {
            return 'modulo';
        }

        return match ($operator) {
            '>', '>=' => 'upper_bound',
            '<', '<=' => 'lower_bound',
            '==', '===', '!=', '!==' => 'equality',
            default => 'other',
        };
    }

    private function valueShape(mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'unknown';
        }
        $str = trim((string) $value);
        if (preg_match('/\A\d{1,2}:\d{2}(?::\d{2})?\z/', $str) === 1) {
            return 'clock_time';
        }
        if (preg_match('/\A\d{4}-\d{2}-\d{2}/', $str) === 1) {
            return 'iso_date';
        }
        if ($str === '0' || $str === '0.0') {
            return 'zero';
        }
        if (preg_match('/\A-[1-9]\d*\z/', $str) === 1) {
            return 'negative_int';
        }
        if (preg_match('/\A\d+\z/', $str) === 1) {
            return 'positive_int';
        }
        if (preg_match('/\A-?\d+\.\d+\z/', $str) === 1) {
            return 'decimal';
        }

        return 'other';
    }

    private function usageShape(string $matchKind, string $operator, string $expr, string $valueShape): string
    {
        if ($operator === '%' || str_contains($expr, '%')) {
            return 'modulo_step';
        }
        if ($valueShape === 'clock_time' && in_array($operator, ['<', '<=', '>', '>='], true)) {
            return 'time_of_day_bound';
        }
        if ($matchKind === 'config_hop' && in_array($operator, ['<', '<=', '>', '>='], true)) {
            return 'config_cutoff';
        }
        if ($matchKind === 'local_var_hop' && in_array($operator, ['<', '<=', '>', '>='], true)) {
            return 'derived_numeric_bound';
        }
        if (in_array($operator, ['<', '<=', '>', '>='], true) && in_array($valueShape, ['positive_int', 'negative_int', 'decimal', 'zero'], true)) {
            return 'numeric_threshold';
        }
        if (in_array($operator, ['==', '===', '!=', '!=='], true)) {
            return 'equality_flag';
        }

        return 'generic_comparison';
    }

    private function bucketCount(int $count): string
    {
        if ($count <= 0) {
            return 'none';
        }
        if ($count === 1) {
            return 'single';
        }

        return 'multi';
    }
}

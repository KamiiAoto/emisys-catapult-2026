<?php

declare(strict_types=1);

namespace App\MosaicCode\Precedents;

/**
 * 候補の共通構造（値の由来・使用形態・値の役割・用途・対象版）から、
 * 変数名や業務名を暗記しないドメイン非依存の正規化シグネチャを抽出する。
 * 役割を確信できない場合は無理に推定せず 'unknown' を返す。
 */
final class PrecedentStructureExtractor
{
    /**
     * @param  array<string, mixed>  $candidate
     * @return array{
     *   origin_kind: string,
     *   match_kind: string,
     *   operator_family: string,
     *   value_kind: string,
     *   usage_shape: string,
     *   value_role: string,
     *   evidence_pattern: string,
     *   version_relation: string,
     *   target_version: ?string,
     *   target_scope: ?string
     * }
     */
    public function extract(array $candidate): array
    {
        $originInfo = is_array($candidate['origin_info'] ?? null) ? $candidate['origin_info'] : [];
        $evidenceMatch = is_array($candidate['evidence_match'] ?? null) ? $candidate['evidence_match'] : [];

        $originKind = (string) ($originInfo['kind'] ?? 'class_const');
        $matchKind = (string) ($candidate['match_kind'] ?? 'direct');
        $operator = (string) ($candidate['operator'] ?? ($candidate['comparison']['operator'] ?? ''));
        $rawValue = $originInfo['value'] ?? null;

        $operatorFamily = $this->classifyOperator($operator);
        $valueKind = $this->classifyValue($rawValue);
        $usageShape = $this->classifyUsageShape($matchKind, $operatorFamily, $valueKind);
        $valueRole = $this->classifyValueRole($candidate, $evidenceMatch, $operatorFamily, $valueKind);
        $evidencePattern = (string) ($evidenceMatch['assessment_status'] ?? 'insufficient_evidence');
        $versionRelation = $this->classifyVersionRelation($evidenceMatch);

        $targetVersion = isset($evidenceMatch['target_version_used']) && is_string($evidenceMatch['target_version_used'])
            ? $evidenceMatch['target_version_used']
            : null;
        $targetScope = isset($evidenceMatch['target_scope_used']) && is_string($evidenceMatch['target_scope_used'])
            ? $evidenceMatch['target_scope_used']
            : null;

        return [
            'origin_kind' => $originKind,
            'match_kind' => $matchKind,
            'operator_family' => $operatorFamily,
            'value_kind' => $valueKind,
            'usage_shape' => $usageShape,
            'value_role' => $valueRole,
            'evidence_pattern' => $evidencePattern,
            'version_relation' => $versionRelation,
            'target_version' => $targetVersion,
            'target_scope' => $targetScope,
        ];
    }

    private function classifyOperator(string $operator): string
    {
        return match (trim($operator)) {
            '<', '<=', '>', '>=' => 'range_bound',
            '==', '===', '!=', '!==' => 'equality',
            '%' => 'modulo',
            '=' => 'assignment',
            default => 'other',
        };
    }

    private function classifyValue(mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'unknown';
        }
        $str = trim((string) $value);
        if (preg_match('/\A\d{1,2}:\d{2}(?::\d{2})?\z/', $str) === 1) {
            return 'time_string';
        }
        if (preg_match('/\A-?\d+\z/', $str) === 1) {
            return 'integer';
        }
        if (preg_match('/\A-?\d+\.\d+\z/', $str) === 1) {
            return 'decimal';
        }

        return 'string';
    }

    private function classifyUsageShape(string $matchKind, string $operatorFamily, string $valueKind): string
    {
        if ($operatorFamily === 'modulo') {
            return 'modulo_step';
        }
        if ($valueKind === 'time_string' && $operatorFamily === 'range_bound') {
            return 'time_of_day_bound';
        }
        if ($matchKind === 'config_hop' && $operatorFamily === 'range_bound') {
            return 'config_cutoff';
        }
        if ($matchKind === 'local_var_hop' && $operatorFamily === 'range_bound') {
            return 'derived_numeric_bound';
        }
        if ($operatorFamily === 'range_bound' && in_array($valueKind, ['integer', 'decimal'], true)) {
            return 'numeric_threshold';
        }
        if ($operatorFamily === 'equality') {
            return 'equality_flag';
        }

        return 'generic_comparison';
    }

    /**
     * 値が果たす役割を汎用的な構造・文脈手掛かりから分類する。
     * 同じ時刻でも「業務条件の時間境界」と「技術的ガード」を分け、判断できなければ 'unknown' を返す。
     *
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $evidenceMatch
     */
    private function classifyValueRole(array $candidate, array $evidenceMatch, string $operatorFamily, string $valueKind): string
    {
        $assessment = (string) ($evidenceMatch['assessment_status'] ?? 'insufficient_evidence');
        $originInfo = is_array($candidate['origin_info'] ?? null) ? $candidate['origin_info'] : [];
        $symbol = (string) ($originInfo['symbol'] ?? $candidate['token'] ?? '');
        $expr = (string) ($candidate['comparison']['expression'] ?? $candidate['full_line_quote'] ?? '');
        $scope = (string) ($candidate['enclosing_scope'] ?? '');

        $evText = '';
        foreach ($evidenceMatch['usable_evidences'] ?? [] as $ev) {
            if (is_array($ev)) {
                $evText .= ' '.(string) ($ev['title'] ?? '').' '.(string) ($ev['quote'] ?? '');
            }
        }
        $surface = $symbol.' '.$expr.' '.$scope.' '.$evText;

        // 1. Technical guard takes precedence when evidence or context explicitly indicates internal runtime guard
        if ($assessment === 'technical_non_spec'
            || preg_match('/\b(timeout|retry|backoff|buffer|sleep|ttl|cache|debounce|polling|heartbeat|socket|guard|batch|chunk|health|sync|cron|maintenance)\b|技術パラメータ|技術的な内部|内部ガード|タイムアウト|リトライ|ポーリング|再試行|待機|ヘルスチェック|メンテナンス|バッチ|監視/iu', $surface) === 1) {
            return 'technical_guard';
        }

        // 2. Modulo / step unit
        if ($operatorFamily === 'modulo'
            || preg_match('/\b(slot|step|interval|granularity)\b|刻み|時間単位/iu', $surface) === 1) {
            return 'step_unit';
        }

        // 3. Business time boundary (clock string or explicit schedule/deadline/cutoff context)
        if ($valueKind === 'time_string'
            || preg_match('/\b(deadline|cutoff|open|close|opening|closing|reception|business_hour|window_start|window_end)\b|締切|期限|受付|開始時刻|終了時刻|開館|閉館|営業時間|最終入館|利用開始|利用終了/iu', $surface) === 1) {
            return 'time_boundary';
        }

        // 4. Upper / lower numeric limit
        if ($operatorFamily === 'range_bound' && in_array($valueKind, ['integer', 'decimal'], true)) {
            if (preg_match('/\b(min|minimum|floor|least)\b|下限|最小/iu', $surface) === 1) {
                return 'lower_limit';
            }
            if (preg_match('/\b(max|maximum|limit|cap|ceiling|quota|days_ahead|per_customer|threshold)\b|上限|最大|まで|以内|超過/iu', $surface) === 1) {
                return 'upper_limit';
            }
        }

        // Explicitly unknown when context does not clarify the value's role
        return 'unknown';
    }

    /**
     * @param  array<string, mixed>  $evidenceMatch
     */
    private function classifyVersionRelation(array $evidenceMatch): string
    {
        $usable = is_array($evidenceMatch['usable_evidences'] ?? null) ? $evidenceMatch['usable_evidences'] : [];
        if ($usable !== []) {
            foreach ($usable as $ev) {
                if (is_array($ev) && ($ev['version_match'] ?? '') === 'match') {
                    return 'same_version_match';
                }
            }

            return 'version_unspecified';
        }

        $missing = is_array($evidenceMatch['missing_information'] ?? null) ? $evidenceMatch['missing_information'] : [];
        if (in_array('old_or_other_version_doc_only_found', $missing, true)) {
            return 'other_version_only';
        }

        return 'version_unspecified';
    }
}

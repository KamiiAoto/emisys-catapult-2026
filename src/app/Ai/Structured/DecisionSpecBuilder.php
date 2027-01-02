<?php

declare(strict_types=1);

namespace App\Ai\Structured;

/**
 * 質問生成前に、根拠と用途から「決定事項（Decision Spec）」を構造化するビルダー。
 *
 * - 整理する 4 要素: 質問対象（subject）、決める値または条件（decision_item）、単位（unit）、対象範囲（scope）
 * - 根拠に書かれていない条件は追加しない（推測で「対象業務」「バージョン」「有効期間」等を生やさない）。
 * - 単純な決定事項は `route_mode = 'direct_template'`（外部 AI 不要で直接質問案を組み立て可能）、
 *   複雑な条件や相反する根拠は `route_mode = 'use_ai'`（AI 活用）、
 *   正式合意・根拠不足・技術値は `route_mode = 'developer_only'`（顧客質問なし）へ振り分ける。
 * - 開発者は `subject` / `decision_item` / `unit` / `scope` を確認・修正して再生成できる。
 */
final class DecisionSpecBuilder
{
    public const SCHEMA_VERSION = 'decision_spec_v1';

    /** @var list<string> 根拠にあるときに抽出する単位の優先リスト */
    private const UNIT_PATTERNS = [
        '円', '時間', '営業日', '分', '秒', '日', '週間', 'か月', 'ヶ月', '年',
        '件', '回', '人', '名', '台', '個', 'kg', 'g', 'MB', 'GB', 'KB', '%', '％',
    ];

    public function __construct(
        private readonly BusinessTermSanitizer $sanitizer = new BusinessTermSanitizer,
        private readonly QuestionPurposeRouter $router = new QuestionPurposeRouter,
        private readonly CompactV31QuestionInputBuilder $v31 = new CompactV31QuestionInputBuilder,
    ) {}

    /**
     * @param  array<string, mixed>  $v2Input
     * @param  array{subject?: string, decision_item?: string, unit?: string, scope?: list<string>}  $overrides
     * @return array<string, mixed>
     */
    public function build(array $v2Input, ?string $predictedRole = null, array $overrides = []): array
    {
        $routing = $this->router->route($v2Input);
        $status = (string) ($v2Input['assessment_status'] ?? 'insufficient_evidence');
        $impl = is_array($v2Input['current_implementation'] ?? null) ? $v2Input['current_implementation'] : [];
        $usage = is_array($v2Input['usage'] ?? null) ? $v2Input['usage'] : [];

        $operator = isset($impl['comparison_operator']) && is_string($impl['comparison_operator'])
            ? $impl['comparison_operator']
            : null;
        $snippet = (string) ($usage['comparison_snippet'] ?? ($impl['comparison_expression'] ?? ''));
        if ($operator === null && $snippet !== '') {
            if (str_contains($snippet, '%')) {
                $operator = '%';
            } elseif (str_contains($snippet, '>=')) {
                $operator = '>=';
            } elseif (str_contains($snippet, '<=')) {
                $operator = '<=';
            } elseif (preg_match('/(?<![=\->])>(?!=)/', $snippet) === 1) {
                $operator = '>';
            } elseif (preg_match('/<(?!=)/', $snippet) === 1) {
                $operator = '<';
            } elseif (str_contains($snippet, '*')) {
                $operator = '*';
            }
        }
        $effectiveRole = $predictedRole ?? match ($operator) {
            '%' => 'step_unit',
            '>=', '>' => 'upper_limit',
            '<=', '<' => 'lower_limit',
            '*' => 'unit_rate',
            default => null,
        };

        $evidences = $this->extractUsableEvidences($v2Input);
        $combinedText = $this->combineText($evidences);

        $subject = $this->deriveSubject($evidences, $effectiveRole);
        $unit = $this->extractUnit($combinedText, $impl['origin_value'] ?? null);
        if (isset($v2Input['adopted_subject'])) {
            $subject = $v2Input['adopted_subject'];
            $unit = '';
            foreach (['日数' => '日', '人数' => '人', '件数' => '件', '回数' => '回', '個数' => '個'] as $quantity => $suffix) {
                if (str_contains($subject, $quantity)) {
                    $unit = $suffix;
                }
            }
        }
        $scope = $this->extractScope($evidences);
        $hasConditionalComplexity = $this->hasConditionalComplexity($evidences, $scope);
        $decisionItem = $this->deriveDecisionItem($status, $effectiveRole, $operator, $hasConditionalComplexity);

        // 開発者による確認・修正を反映（空でない場合のみ上書き）
        $developerEdited = false;
        if (isset($overrides['subject']) && trim($overrides['subject']) !== '') {
            $subject = $this->sanitizer->sanitizeText($overrides['subject']);
            $developerEdited = true;
        }
        if (isset($overrides['decision_item']) && trim($overrides['decision_item']) !== '') {
            $decisionItem = $this->sanitizer->sanitizeText($overrides['decision_item']);
            $developerEdited = true;
        }
        if (array_key_exists('unit', $overrides)) {
            $unit = $this->sanitizer->sanitizeText($overrides['unit']);
            $developerEdited = true;
        }
        if (array_key_exists('scope', $overrides)) {
            $cleanScope = [];
            foreach ($overrides['scope'] as $s) {
                $trimmed = $this->sanitizer->sanitizeText($s);
                if ($trimmed !== '' && ! in_array($trimmed, $cleanScope, true)) {
                    $cleanScope[] = $trimmed;
                }
            }
            $scope = $cleanScope;
            $developerEdited = true;
        }

        // 複雑度・経路の決定（根拠と QuestionPurposeRouter の結果に基づく）
        $onlyRawMarker = count($evidences) === 1
            && $evidences[0]['doc_kind'] === 'kari_marker'
            && ! $developerEdited;
        if (! $routing['generate_customer_question']) {
            $complexity = 'suppressed';
            $routeMode = 'developer_only';
            $routeReason = $routing['reason'];
        } elseif ($status === 'conflicting_evidence') {
            $complexity = 'conflicting';
            $routeMode = 'use_ai';
            $routeReason = '根拠間で相反する記述があるため、AI（v3.1）を活用して両論併記の質問案を組み立てます。';
        } elseif (count($evidences) >= 2 || $hasConditionalComplexity || $unit === '') {
            $complexity = 'complex';
            $routeMode = 'use_ai';
            $routeReason = $unit === ''
                ? ($onlyRawMarker
                    ? '目印コメントのみで単位や構造が曖昧なため、AI（v3.1）を活用して質問案を組み立てます。'
                    : '根拠に単位が明記されていないため、定型文で誤誘導せず AI（v3.1）を活用して質問案を組み立てます。')
                : '根拠に条件差・区分別（例：種別別・部屋別・複数条件）の記述があるため、AI（v3.1）を活用して質問案を組み立てます。';
        } else {
            $complexity = 'simple';
            $routeMode = 'direct_template';
            $routeReason = '単一の値と明確な対象・単位が整理できたため、外部 AI を使わず（利用枠 0）構造化情報から直接質問案を組み立てます。';
        }

        $missing = [];
        if ($unit === '' && $routing['generate_customer_question']) {
            $missing[] = '単位が根拠に明記されていません（開発者確認または質問で明示）';
        }
        if ($evidences === []) {
            $missing[] = '適用可能な根拠文書が見つかりません';
        }

        $provisionalValue = (isset($impl['origin_value']) && $impl['origin_value'] !== '')
            ? (string) $impl['origin_value']
            : $this->extractProvisionalValue($combinedText, $unit);

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'context_hash' => $v2Input['context_hash'] ?? null,
            'adopted' => $v2Input['adopted'] ?? false,
            'subject' => $subject,
            'decision_item' => $decisionItem,
            'unit' => $unit,
            'scope' => $scope,
            'provisional_value' => $provisionalValue,
            'usage_summary' => $this->sanitizer->describeUsage($operator, $snippet, $effectiveRole),
            'assessment_status' => $status,
            'complexity' => $complexity,
            'route_mode' => $routeMode,
            'route_reason' => $routeReason,
            'missing_or_ambiguous' => $missing,
            'developer_edited' => $developerEdited,
            'editable_fields' => ['subject', 'decision_item', 'unit', 'scope'],
            'evidence_quotes' => array_map(
                static fn (array $ev): array => ['title' => $ev['title'], 'quote' => $ev['quote']],
                $evidences,
            ),
            'internal_binding' => $this->v31->buildInternalBinding($v2Input, $effectiveRole),
        ];
    }

    /**
     * @param  array<string, mixed>  $v2Input
     * @return list<array{title: string, quote: string, stance: string, doc_kind: string}>
     */
    private function extractUsableEvidences(array $v2Input): array
    {
        $raw = is_array($v2Input['evidences'] ?? null) ? $v2Input['evidences'] : [];
        $out = [];
        foreach ($raw as $ev) {
            if (! is_array($ev) || ($ev['usable_for_current_target'] ?? true) !== true) {
                continue;
            }
            $title = $this->sanitizer->sanitizeText((string) ($ev['title'] ?? ''));
            $quote = $this->sanitizer->sanitizeEvidenceQuote((string) ($ev['quote'] ?? ''));
            if ($title === '' && $quote === '') {
                continue;
            }
            $out[] = [
                'title' => $title,
                'quote' => $quote,
                'stance' => isset($ev['doc_stance']) && is_string($ev['doc_stance']) ? $ev['doc_stance'] : '',
                'doc_kind' => isset($ev['doc_kind']) && is_string($ev['doc_kind']) ? $ev['doc_kind'] : '',
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{title: string, quote: string, stance: string}>  $evidences
     */
    private function combineText(array $evidences): string
    {
        $parts = [];
        foreach ($evidences as $ev) {
            $parts[] = $ev['title'];
            $parts[] = $ev['quote'];
        }

        return implode("\n", $parts);
    }

    /**
     * @param  list<array{title: string, quote: string, stance: string}>  $evidences
     */
    private function deriveSubject(array $evidences, ?string $predictedRole): string
    {
        $base = $this->sanitizer->deriveTargetLabel($evidences, $predictedRole);
        // タイトル先頭の「1時間あたり」「同時」などの対象範囲語は scope へ分離し、subject を簡潔にする
        $clean = preg_replace('/^(?:\d+(?:時間|日|人|回|件)あたり|顧客1人あたり|同時(?:に)?)\s*/u', '', $base) ?? $base;
        $clean = preg_replace('/^[\s\x{3000}・\/]+|[\s\x{3000}・\/]+$/u', '', $clean) ?? $clean;

        return $clean !== '' ? $clean : $base;
    }

    private function extractUnit(string $text, mixed $provisionalValue): string
    {
        // 数値の直後に付く単位（例: 30 分, 1,000 円, 3 件, 120 kg）を優先抽出
        if (is_string($provisionalValue) || is_int($provisionalValue) || is_float($provisionalValue)) {
            $valStr = (string) $provisionalValue;
            $valFormatted = is_numeric($valStr) ? number_format((float) $valStr) : $valStr;
            foreach (self::UNIT_PATTERNS as $unit) {
                $uEsc = preg_quote($unit, '/');
                $v1 = preg_quote($valStr, '/');
                $v2 = preg_quote($valFormatted, '/');
                if (preg_match("/(?:{$v1}|{$v2})\s*{$uEsc}/u", $text) === 1) {
                    return $unit === '％' ? '%' : $unit;
                }
            }
        }

        // 「ひとまず 30 分」「暫定で 3 件」「仮で 1,000 円」などの暫定値表現から抽出
        foreach (self::UNIT_PATTERNS as $unit) {
            $uEsc = preg_quote($unit, '/');
            if (preg_match("/(?:ひとまず|暫定で?|仮で?|仮置きで?)\s*[0-9][0-9,]*\s*{$uEsc}/u", $text) === 1) {
                return $unit === '％' ? '%' : $unit;
            }
        }

        // 「何分単位」「分単位」「30 分刻み」などの明示表現から抽出
        foreach (self::UNIT_PATTERNS as $unit) {
            $uEsc = preg_quote($unit, '/');
            if (preg_match("/(?:何|\d[\d,]*)\s*{$uEsc}\s*(?:単位|刻み|あたり)/u", $text) === 1
                || preg_match("/(?:^|[\s、。])$uEsc\s*(?:単位|刻み|あたり)/u", $text) === 1) {
                return $unit === '％' ? '%' : $unit;
            }
        }

        return '';
    }

    private function extractProvisionalValue(string $text, string $unit): ?string
    {
        if ($unit === '') {
            return null;
        }
        $uEsc = preg_quote($unit, '/');
        if (preg_match("/(?:ひとまず|暫定で?|仮で?|仮置きで?)\s*([0-9][0-9,]*)\s*{$uEsc}/u", $text, $m) === 1) {
            return str_replace(',', '', $m[1]);
        }

        return null;
    }

    /**
     * 根拠に実在する対象範囲表現のみを抽出する。根拠にない条件は絶対に追加しない。
     *
     * @param  list<array{title: string, quote: string, stance: string}>  $evidences
     * @return list<string>
     */
    private function extractScope(array $evidences): array
    {
        $scopes = [];
        $add = static function (string $item) use (&$scopes): void {
            $trimmed = trim($item);
            if ($trimmed !== '' && ! in_array($trimmed, $scopes, true)) {
                $scopes[] = $trimmed;
            }
        };

        $text = $this->combineText($evidences);

        // 1. 「XX別」（例: 部屋別、プラン別、倉庫別、種別別）
        if (preg_match_all('/([^\s、。・（）()「」:：]{1,6}別)(?:の|に|で|料金|単価|上限|下限|設定|条件)?/u', $text, $m) > 0) {
            foreach ($m[1] as $hit) {
                if (! in_array($hit, ['個別', '特別', '差別', '区別'], true)) {
                    $add($hit);
                }
            }
        }

        // 2. 「XとYで条件が異なる」（例: 冷蔵倉庫と常温倉庫で条件が異なる）
        if (preg_match_all('/([^\s、。・（）()]{1,8}と[^\s、。・（）()]{1,8}で(?:条件が)?異なる)/u', $text, $m) > 0) {
            foreach ($m[1] as $hit) {
                $add($hit);
            }
        }

        // 3. 「顧客1人あたり」「1人あたり」「1時間あたり」「1日あたり」など
        if (preg_match_all('/((?:顧客|会員|利用者|ユーザー)?\d*(?:人|時間|日|回|件|台|社)あたり)/u', $text, $m) > 0) {
            foreach ($m[1] as $hit) {
                $add($hit);
            }
        }
        // 「1人が同時に…」のような主語＋同時表現を「顧客1人あたり」「同時」に正規化
        if (preg_match('/(?:^|[\s、。])1人が/u', $text) === 1 && ! in_array('1人あたり', $scopes, true) && ! in_array('顧客1人あたり', $scopes, true)) {
            $add('1人あたり');
        }
        if (preg_match('/同時(?:に)?/u', $text) === 1) {
            $add('同時');
        }

        // 4. 税込・税抜の明記がある場合のみ保持
        if (preg_match('/税込(?:み)?/u', $text) === 1) {
            $add('税込');
        }
        if (preg_match('/税抜(?:き)?/u', $text) === 1) {
            $add('税抜');
        }

        return $scopes;
    }

    /**
     * @param  list<array{title: string, quote: string, stance: string}>  $evidences
     * @param  list<string>  $scope
     */
    private function hasConditionalComplexity(array $evidences, array $scope): bool
    {
        foreach ($scope as $s) {
            if (str_ends_with($s, '別') || str_contains($s, '異なる')) {
                return true;
            }
        }
        $text = $this->combineText($evidences);

        return preg_match('/異なる|例外|ただし|場合によって|未受領/u', $text) === 1;
    }

    private function deriveDecisionItem(string $status, ?string $predictedRole, ?string $operator, bool $conditional): string
    {
        if ($status === 'conflicting_evidence') {
            return '相反する根拠間の正式仕様';
        }
        $base = match ($predictedRole) {
            'step_unit' => '刻み幅の値',
            'unit_rate' => '単価の金額',
            'multiplier' => '倍率・係数',
            'upper_limit' => '上限値',
            'lower_limit' => '下限値',
            'time_boundary' => '期限・時刻の境界',
            default => match ($operator) {
                '%' => '刻み幅の値',
                '*', '/' => '単価・係数の値',
                '>=', '>' => '上限値',
                '<=', '<' => '下限値',
                default => '正式な値または条件',
            },
        };

        return $conditional ? "{$base}（条件別）" : $base;
    }
}

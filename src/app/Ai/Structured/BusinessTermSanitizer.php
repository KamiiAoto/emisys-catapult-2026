<?php

declare(strict_types=1);

namespace App\Ai\Structured;

/**
 * コード上の内部識別子（`self::CONST` / `Class::CONST` / `$var` / `UPPER_SNAKE_CASE` /
 * バッククォート囲みのコード名）を外部 AI 送信用テキストから除去・分離し、
 * 役割・演算子・使用形状から自然な日本語の用途表現を組み立てるヘルパー。
 *
 * 特定の業務名・変数名・定数名の辞書は持たず、構文と役割ラベルのみで動作する。
 */
final class BusinessTermSanitizer
{
    /** @var array<string, string> */
    private const ROLE_LABELS = [
        'step_unit' => '刻み幅の単位',
        'unit_rate' => '単価',
        'multiplier' => '倍率・係数',
        'upper_limit' => '上限値',
        'lower_limit' => '下限値',
        'time_boundary' => '時間・期限の境界',
        'technical_conversion' => '換算係数',
        'technical_guard' => '技術的な制御値',
    ];

    /**
     * 演算子・使用スニペット・補助推定役割から、コード断片を含まない自然な用途説明を返す。
     */
    public function describeUsage(?string $operator, string $snippet, ?string $predictedRole = null): string
    {
        $parts = [];
        $roleLabel = ($predictedRole !== null && isset(self::ROLE_LABELS[$predictedRole]))
            ? self::ROLE_LABELS[$predictedRole]
            : null;

        $opPhrase = match ($operator) {
            '%' => '割り切れ判定（刻み幅の確認）',
            '*' => '掛け算による計算',
            '/' => '割り算による計算',
            '+' => '加算による計算',
            '-' => '減算による計算',
            '>=' => '上限以上の判定',
            '>' => '上限超過の判定',
            '<=' => '下限以下の判定',
            '<' => '下限未満の判定',
            '===', '==' => '一致判定',
            '!==', '!=' => '不一致判定',
            default => null,
        };

        if ($roleLabel !== null) {
            $parts[] = $roleLabel;
        }
        if ($opPhrase !== null) {
            $parts[] = $opPhrase;
        }

        if (preg_match('/\bceil\s*\(/', $snippet) === 1) {
            $parts[] = '切り上げ';
        } elseif (preg_match('/\bfloor\s*\(/', $snippet) === 1) {
            $parts[] = '切り捨て';
        } elseif (preg_match('/\bround\s*\(/', $snippet) === 1) {
            $parts[] = '四捨五入';
        }

        return $parts !== [] ? implode('・', $parts) : '業務判定・計算に利用';
    }

    /**
     * 根拠タイトルまたは役割ラベルから、内部識別子を含まない対象名（target）を組み立てる。
     */
    public function deriveTargetLabel(array $sanitizedEvidences, ?string $predictedRole = null): string
    {
        foreach ($sanitizedEvidences as $ev) {
            $title = trim((string) ($ev['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $clean = preg_replace('/^(?:Issue|PR)\s*#\d+\s*[:：]\s*/iu', '', $title) ?? $title;
            $clean = preg_replace('/^(?:既知仮置き|候補採用仮置き)(?:[（(][^）)]*[）)])?\s*[QC]-\d+\s*$/u', '', $clean) ?? $clean;
            $clean = preg_replace('/\b[QC]-\d{3,}\b/u', '', $clean) ?? $clean;
            $clean = preg_replace('/が?未決(?:のため仮置き)?$/u', '', $clean) ?? $clean;
            $clean = preg_replace('/^[\s\x{3000}:：()（）]+|[\s\x{3000}:：()（）]+$/u', '', $clean) ?? $clean;
            if ($clean !== '' && ! self::containsInternalIdentifier($clean)) {
                return $clean;
            }
        }

        if ($predictedRole !== null && isset(self::ROLE_LABELS[$predictedRole])) {
            return self::ROLE_LABELS[$predictedRole];
        }

        return '未決の設定値';
    }

    /**
     * テキストから内部シンボル・変数名・クラス定数参照・バッククォートコード表現を除去する。
     */
    public function sanitizeText(string $text): string
    {
        // 1. バッククォートで囲まれたコード識別子を含む括弧書き（例: （`PriceCalculator` / `$yenPerHour`））を除去
        $out = preg_replace('/[（(]\s*`[^`]+`(?:\s*[\/／・,、]\s*`[^`]+`)*\s*[）)]/u', '', $text) ?? $text;
        // 2. 残りのバッククォートコード表記と直後の助詞「は」等の不自然な残骸を整理
        $out = preg_replace('/`(?:self::|\$|[A-Za-z_][A-Za-z0-9_\\\\]*::)?[A-Za-z0-9_$\\\\:]+`\s*(?:は|を|が)?\s*/u', '', $out) ?? $out;
        // 3. 生の self::CONST / Class::CONST / $var / UPPER_SNAKE_CASE を除去
        $out = preg_replace('/\bself::[A-Za-z_][A-Za-z0-9_]*\s*/u', '', $out) ?? $out;
        $out = preg_replace('/\b[A-Za-z_][A-Za-z0-9_]*::[A-Za-z_][A-Za-z0-9_]*\s*/u', '', $out) ?? $out;
        $out = preg_replace('/\$[A-Za-z_][A-Za-z0-9_]*\s*(?:は|を|が)?\s*/u', '', $out) ?? $out;
        $out = preg_replace('/\b[A-Z][A-Z0-9]*_[A-Z0-9_]+\b\s*/u', '', $out) ?? $out;
        // 4. 空になった括弧や余分な空白・句読点を整える
        $out = preg_replace('/[（(]\s*(?:[\/／・,、]\s*)*[）)]/u', '', $out) ?? $out;
        $out = preg_replace('/\(\s*=\s*([^)]+)\)/u', '$1', $out) ?? $out;
        $out = preg_replace('/\s{2,}/u', ' ', $out) ?? $out;
        $out = preg_replace('/、\s*。/u', '。', $out) ?? $out;

        return trim($out);
    }

    /**
     * 根拠本文からメタデータ行と「コード定数を後から更新する予定」等の実装作業メモ行を除き、
     * 業務上の条件・制約・未決理由だけを保持してサニタイズする。
     */
    public function sanitizeEvidenceQuote(string $quote): string
    {
        $lines = preg_split("/\r\n|\n|\r/", $quote);
        if (! is_array($lines)) {
            return $this->sanitizeText($quote);
        }

        $kept = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            if (preg_match('/^-\s*(?:version|scope|status|owner|date)\s*:/i', $trimmed) === 1) {
                continue;
            }
            // コード上の識別子を更新・確定するだけの作業メモ行は顧客向け資料から分離する
            if (self::containsInternalIdentifier($trimmed)
                && preg_match('/更新する予定|確定する。?$|差し替える。?$|更新する。?$/u', $trimmed) === 1
                && preg_match('/未受領|部屋別|種別|時間|料金|条件|例外|範囲|単位|上限|下限|以上|以下|未満|超過|税込|税抜|端数/u', $trimmed) !== 1) {
                continue;
            }
            $cleaned = $this->sanitizeText($trimmed);
            if ($cleaned !== '' && $cleaned !== '。') {
                $kept[] = $cleaned;
            }
        }

        return implode("\n", $kept);
    }

    /**
     * 外部 AI ペイロード文字列に内部識別子やコード断片が混入していないか検査する。
     */
    public static function containsInternalIdentifier(string $text): bool
    {
        return preg_match('/self::|\$[A-Za-z_][A-Za-z0-9_]*|\b[A-Z][A-Z0-9]*_[A-Z0-9_]+\b|\b[A-Za-z_][A-Za-z0-9_]*::[A-Za-z_][A-Za-z0-9_]*|->|\b(?:ceil|floor|round)\s*\(/', $text) === 1;
    }
}

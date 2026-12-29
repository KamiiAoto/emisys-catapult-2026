<?php

declare(strict_types=1);

namespace App\Ai\Structured;

/**
 * 質問生成の前に「誰に・何を確認するか（目的）」を 3 値で決定するルーター。
 *
 * U08 のような「確定済みなのに AI が『仮置き対象から除外してよいか』と顧客向け質問を出す」失敗を
 * 個別の文言ブラックリストで抑止するのではなく、生成前の目的分離で構造的に防ぐ。
 *
 * 3 つの目的区分:
 * - developer_evidence_check:  正式合意（または技術値）の根拠がある → 顧客質問は生成せず、必要なら開発者が根拠を確認。
 * - developer_review_required: 根拠不足・適用対象不明 → 開発者の確認事項として表示。自動除外はしない。
 * - customer_question:         業務仕様の未決（または根拠の相反）が確認された → 顧客向けに正式値・単位・条件を聞く質問を生成。
 *
 * いずれの区分でも自動確定・自動除外・自動送付は行わず、人の確認（requires_human_confirmation=true）を必須とする。
 */
final class QuestionPurposeRouter
{
    public const PURPOSE_CUSTOMER_QUESTION = 'customer_question';

    public const PURPOSE_DEVELOPER_EVIDENCE_CHECK = 'developer_evidence_check';

    public const PURPOSE_DEVELOPER_REVIEW_REQUIRED = 'developer_review_required';

    /**
     * @param  array<string, mixed>  $structuredInput
     * @return array{
     *   purpose: 'customer_question'|'developer_evidence_check'|'developer_review_required',
     *   generate_customer_question: bool,
     *   reason: string,
     *   warning: ?string,
     *   auto_excluded: false,
     *   auto_confirmed: false,
     *   sendable: false,
     *   requires_human_confirmation: true
     * }
     */
    public function route(array $structuredInput): array
    {
        $status = (string) ($structuredInput['assessment_status'] ?? 'insufficient_evidence');
        $impl = is_array($structuredInput['current_implementation'] ?? null) ? $structuredInput['current_implementation'] : [];
        $missing = is_array($structuredInput['missing_information'] ?? null) ? $structuredInput['missing_information'] : [];
        $targetVersion = isset($impl['target_version']) && is_string($impl['target_version']) && $impl['target_version'] !== ''
            ? $impl['target_version']
            : null;

        if ($status === 'formal_agreed') {
            $reason = $targetVersion !== null
                ? "対象版（{$targetVersion}）に正式合意の根拠があるため、顧客への質問は生成しません。必要なら開発者が適用範囲と現行コードとの一致を確認してください。"
                : '正式合意の根拠があるため、顧客への質問は生成しません。必要なら開発者が適用範囲と現行コードとの一致を確認してください。';

            return [
                'purpose' => self::PURPOSE_DEVELOPER_EVIDENCE_CHECK,
                'generate_customer_question' => false,
                'reason' => $reason,
                'warning' => '機械的な根拠分類だけでは仕様確定・候補除外をしません。該当箇所と適用範囲が現行仕様と一致しているか開発者が確認してください。',
                'auto_excluded' => false,
                'auto_confirmed' => false,
                'sendable' => false,
                'requires_human_confirmation' => true,
            ];
        }

        if ($status === 'technical_non_spec') {
            return [
                'purpose' => self::PURPOSE_DEVELOPER_EVIDENCE_CHECK,
                'generate_customer_question' => false,
                'reason' => '純粋な技術パラメータであり業務仕様の暫定値ではない旨の根拠があるため、顧客への質問は生成しません。',
                'warning' => '機械的な根拠分類だけでは除外を確定しません。業務上の制約へ影響しないか開発者が確認してください。',
                'auto_excluded' => false,
                'auto_confirmed' => false,
                'sendable' => false,
                'requires_human_confirmation' => true,
            ];
        }

        $scopeUnknown = ($structuredInput['target_unclear'] ?? false) || in_array('target_scope_unknown', $missing, true)
            || in_array('other_scope_doc_found_excluded', $missing, true);

        $adopted = $status === 'insufficient_evidence' && ($structuredInput['adopted'] ?? false)
            && ! empty($structuredInput['adopted_subject']);
        if ((! $adopted && ! in_array($status, ['undecided', 'conflicting_evidence'], true)) || $scopeUnknown
            || in_array('old_or_other_version_doc_only_found', $missing, true)) {
            return [
                'purpose' => self::PURPOSE_DEVELOPER_REVIEW_REQUIRED,
                'generate_customer_question' => false,
                'reason' => '同版・同対象の業務根拠が不足または適用対象が不明なため、顧客への質問は生成せず開発者の確認事項として表示します。自動除外はしません。',
                'warning' => '根拠不足・適用対象不明のため送付経路へ進めません。開発者が仕様背景・対象範囲を確認してから対応を判断してください（自動除外なし）。',
                'auto_excluded' => false,
                'auto_confirmed' => false,
                'sendable' => false,
                'requires_human_confirmation' => true,
            ];
        }

        return [
            'purpose' => self::PURPOSE_CUSTOMER_QUESTION,
            'generate_customer_question' => true,
            'reason' => $status === 'conflicting_evidence'
                ? '同版・同対象の根拠間で相反が確認されたため、顧客向けに正式値・単位・条件を確認する質問を生成します。'
                : ($adopted ? '開発者が仮置きとして採用した業務条件の正式値を確認します。文書による未決の確認はありません。' : '業務仕様の未決が確認されたため、顧客向けに正式値・単位・条件を確認する質問を生成します。'),
            'warning' => null,
            'auto_excluded' => false,
            'auto_confirmed' => false,
            'sendable' => false,
            'requires_human_confirmation' => true,
        ];
    }
}

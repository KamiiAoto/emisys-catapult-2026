<?php

declare(strict_types=1);

namespace App\Ai\Structured;

use App\Http\Requests\StoreQuestionRequest;
use Illuminate\Support\Str;
use JsonException;
use stdClass;

/**
 * 構造化質問生成の生 JSON 応答を決定論的に検証し、
 * `question_needed` / `no_question` / `generation_failed` の 3 値へ厳密に分類する。
 *
 * 既存 `ValidatedQuestionGenerator` が通してしまう以下の欠陥を拒否する:
 * - U08 型: draft_question への「確認不要です」「送付は不要です」等の非質問文混入
 * - no_question なのに draft_question / suggested_options が空でない
 * - 内部定数名・変数名の露出（入力から動的に収集し、業務名は暗記しない）
 * - 現行仮値の単なる Yes/No 確認のみの質問
 * - 「その他」「自由記述」「別途指定」「空欄」などの禁止選択肢
 */
final class StructuredQuestionValidator
{
    public const MAX_RAW_BYTES = 1024 * 1024;

    public function __construct(
        private readonly QuestionPurposeRouter $router = new QuestionPurposeRouter,
    ) {}

    /**
     * @param  array<string, mixed>  $structuredInput
     */
    public function validate(
        string $rawJson,
        array $structuredInput,
        string $provider,
        string $model,
        string $promptVersion = StructuredQuestionPromptBuilder::PROMPT_VERSION,
        bool $externalAiCalled = false,
    ): StructuredQuestionResult {
        $evidenceCategory = $this->normalizeCategory($structuredInput['assessment_status'] ?? 'insufficient_evidence');
        $routing = $this->router->route($structuredInput);
        $inputHash = isset($structuredInput['input_hash']) && is_string($structuredInput['input_hash'])
            ? $structuredInput['input_hash']
            : null;

        // Pre-generation purpose gate: even if an AI returns a customer-facing draft
        // (e.g. asking to exclude a formal_agreed item from tentative tracking),
        // it is NEVER allowed to become question_needed or enter the send path.
        if (! $routing['generate_customer_question']) {
            $decodedForAudit = strlen($rawJson) <= self::MAX_RAW_BYTES ? json_decode($rawJson, false, 32) : null;
            $warnings = [];
            if ($routing['warning'] !== null) {
                $warnings[] = $routing['warning'];
            }
            $suppressed = false;
            if ($decodedForAudit instanceof stdClass) {
                if (is_array($decodedForAudit->warnings ?? null)) {
                    foreach ($decodedForAudit->warnings as $w) {
                        if (is_string($w) && $this->nonBlank($w, 300) && ! in_array($w, $warnings, true)) {
                            $warnings[] = $w;
                        }
                    }
                }
                if (($decodedForAudit->outcome ?? null) === 'question_needed') {
                    $suppressed = true;
                    $warnings[] = '生成前判定で顧客への質問対象外とされたため、AI の質問案を顧客質問へ進めず開発者確認へ留めました。';
                }
            }

            return new StructuredQuestionResult(
                outcome: 'no_question',
                evidenceCategory: $evidenceCategory,
                draftQuestion: '',
                suggestedOptions: [],
                noQuestionReason: $routing['reason'],
                warnings: $warnings,
                qualityViolations: [],
                failureReason: null,
                provider: $provider,
                model: $model,
                promptVersion: $promptVersion,
                inputHash: $inputHash,
                externalAiCalled: $externalAiCalled,
                sendable: false,
                autoConfirmed: false,
                autoExcluded: false,
                requiresHumanConfirmation: true,
                purpose: $routing['purpose'],
                aiOutputSuppressed: $suppressed,
            );
        }

        if (strlen($rawJson) > self::MAX_RAW_BYTES) {
            return $this->fail('oversized_output', $evidenceCategory, $provider, $model, $promptVersion, $inputHash, $externalAiCalled);
        }

        try {
            $decoded = json_decode($rawJson, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->fail('invalid_json', $evidenceCategory, $provider, $model, $promptVersion, $inputHash, $externalAiCalled);
        }

        if (self::hasDuplicateKeys($rawJson)) {
            return $this->fail('duplicate_keys', $evidenceCategory, $provider, $model, $promptVersion, $inputHash, $externalAiCalled);
        }

        if (! $decoded instanceof stdClass
            || ! $this->hasKeys($decoded, ['outcome', 'draft_question', 'suggested_options', 'no_question_reason', 'warnings'])
            || ! is_string($decoded->outcome)
            || ! is_string($decoded->draft_question)
            || ! is_array($decoded->suggested_options)
            || ! (is_string($decoded->no_question_reason) || $decoded->no_question_reason === null)
            || ! is_array($decoded->warnings)) {
            return $this->fail('schema_violation', $evidenceCategory, $provider, $model, $promptVersion, $inputHash, $externalAiCalled);
        }

        $warnings = [];
        foreach ($decoded->warnings as $w) {
            if (! is_string($w) || ! $this->nonBlank($w, 300)) {
                return $this->fail('invalid_warning', $evidenceCategory, $provider, $model, $promptVersion, $inputHash, $externalAiCalled);
            }
            $warnings[] = $w;
        }

        if ($decoded->outcome === 'no_question') {
            if ($decoded->draft_question !== '' || $decoded->suggested_options !== []) {
                return $this->fail('non_empty_draft_in_no_question', $evidenceCategory, $provider, $model, $promptVersion, $inputHash, $externalAiCalled, $warnings);
            }
            if ($decoded->no_question_reason === null || ! $this->nonBlank($decoded->no_question_reason, 300)) {
                return $this->fail('missing_no_question_reason', $evidenceCategory, $provider, $model, $promptVersion, $inputHash, $externalAiCalled, $warnings);
            }

            return new StructuredQuestionResult(
                outcome: 'no_question',
                evidenceCategory: $evidenceCategory,
                draftQuestion: '',
                suggestedOptions: [],
                noQuestionReason: $decoded->no_question_reason,
                warnings: $warnings,
                qualityViolations: [],
                failureReason: null,
                provider: $provider,
                model: $model,
                promptVersion: $promptVersion,
                inputHash: $inputHash,
                externalAiCalled: $externalAiCalled,
                sendable: false,
                autoConfirmed: false,
                autoExcluded: false,
                requiresHumanConfirmation: true,
                purpose: $routing['purpose'],
                aiOutputSuppressed: false,
            );
        }

        if ($decoded->outcome !== 'question_needed') {
            return $this->fail('invalid_outcome', $evidenceCategory, $provider, $model, $promptVersion, $inputHash, $externalAiCalled, $warnings);
        }

        if (! $this->nonBlank($decoded->draft_question, 500)) {
            return $this->fail('blank_or_oversized_question', $evidenceCategory, $provider, $model, $promptVersion, $inputHash, $externalAiCalled, $warnings);
        }

        if (count($decoded->suggested_options) > StoreQuestionRequest::MAX_OPTIONS) {
            return $this->fail('too_many_options', $evidenceCategory, $provider, $model, $promptVersion, $inputHash, $externalAiCalled, $warnings);
        }

        $options = [];
        foreach ($decoded->suggested_options as $opt) {
            if (! $opt instanceof stdClass
                || ! $this->hasKeys($opt, ['label', 'value', 'kind'])
                || ! is_string($opt->label) || ! $this->nonBlank($opt->label, 200)
                || ! is_string($opt->value) || ! $this->nonBlank($opt->value, 200)
                || $opt->kind !== 'suggested') {
                return $this->fail('invalid_option_schema', $evidenceCategory, $provider, $model, $promptVersion, $inputHash, $externalAiCalled, $warnings);
            }
            $options[] = ['label' => $opt->label, 'value' => $opt->value, 'kind' => 'suggested'];
        }

        // Semantic / quality guard checks (never let broken drafts masquerade as valid questions!)
        $violations = $this->checkQuality($decoded->draft_question, $options, $structuredInput);
        if ($violations !== []) {
            return new StructuredQuestionResult(
                outcome: 'generation_failed',
                evidenceCategory: $evidenceCategory,
                draftQuestion: '',
                suggestedOptions: [],
                noQuestionReason: null,
                warnings: $warnings,
                qualityViolations: $violations,
                failureReason: $violations[0],
                provider: $provider,
                model: $model,
                promptVersion: $promptVersion,
                inputHash: $inputHash,
                externalAiCalled: $externalAiCalled,
                sendable: false,
                autoConfirmed: false,
                autoExcluded: false,
                requiresHumanConfirmation: true,
            );
        }

        return new StructuredQuestionResult(
            outcome: 'question_needed',
            evidenceCategory: $evidenceCategory,
            draftQuestion: $decoded->draft_question,
            suggestedOptions: $options,
            noQuestionReason: null,
            warnings: $warnings,
            qualityViolations: [],
            failureReason: null,
            provider: $provider,
            model: $model,
            promptVersion: $promptVersion,
            inputHash: $inputHash,
            externalAiCalled: $externalAiCalled,
            sendable: false,
            autoConfirmed: false,
            autoExcluded: false,
            requiresHumanConfirmation: true,
            purpose: $routing['purpose'],
            aiOutputSuppressed: false,
        );
    }

    /**
     * @param  list<array{label: string, value: string, kind: 'suggested'}>  $options
     * @param  array<string, mixed>  $structuredInput
     * @return list<string>
     */
    private function checkQuality(string $question, array $options, array $structuredInput): array
    {
        $violations = [];

        if (($structuredInput['assessment_status'] ?? '') === 'conflicting_evidence'
            && (! preg_match('/正式|正しい/u', $question) || ! str_contains($question, '単位')
                || ! preg_match('/範囲|条件|対象/u', $question))) {
            $violations[] = 'missing_conflict_confirmation';
        }

        if (preg_match('/(?:正式(?:値|な値|仕様)|確定値)(?:は|として)\s*[0-9０-９]+[^？?。]*(?:です。|とします。|で確定)/u', $question)) {
            $violations[] = 'asserted_formal_value';
        }

        // 1. Reject U08-style "no confirmation needed" sentences stuffed into draft_question
        if (preg_match('/確認は?不要|追加の?確認は?不要|質問の?送付は?不要|送付は?不要です|再質問は?不要/u', $question) === 1) {
            $violations[] = 'no_question_text_in_draft';
        }

        // 2. Reject exposed internal identifiers collected dynamically from structuredInput
        $impl = is_array($structuredInput['current_implementation'] ?? null) ? $structuredInput['current_implementation'] : [];
        $forbiddenTokens = [];
        $originSymbol = isset($impl['origin_symbol']) && is_string($impl['origin_symbol']) ? $impl['origin_symbol'] : '';
        if (str_starts_with($originSymbol, 'self::')) {
            $forbiddenTokens[] = substr($originSymbol, strlen('self::'));
            $forbiddenTokens[] = $originSymbol;
        }
        if (isset($impl['constant_name']) && is_string($impl['constant_name']) && $impl['constant_name'] !== '') {
            $forbiddenTokens[] = $impl['constant_name'];
        }
        if (is_array($impl['via'] ?? null) && isset($impl['via']['variable']) && is_string($impl['via']['variable'])) {
            $forbiddenTokens[] = $impl['via']['variable'];
        }
        $surface = $question.' '.implode(' ', array_map(static fn (array $o): string => $o['label'].' '.$o['value'], $options));
        foreach (array_unique($forbiddenTokens) as $tok) {
            if (strlen($tok) >= 3 && stripos($surface, $tok) !== false) {
                $violations[] = 'internal_identifier_exposed';
                break;
            }
        }
        if (! in_array('internal_identifier_exposed', $violations, true)
            && preg_match('/\b[A-Z][A-Z0-9]*_[A-Z0-9_]+\b/', $surface) === 1) {
            $violations[] = 'internal_identifier_exposed';
        }

        // 3. Reject provisional Yes/No-only confirmation without asking for formal value/condition
        $isYesNoPrompt = preg_match('/(?:確定して|そのまま|変更します|変更なしで|仮値で)(?:よろしい|よい|いい)ですか|変更しますか\s*[？?]?$/u', $question) === 1
            && preg_match('/何|どれ|いくつ|いつ|どのような|どの単位|正式な(?:値|上限|期限|時刻|単位|仕様|条件)/u', $question) !== 1;
        $labels = array_map(static fn (array $o): string => trim($o['label']), $options);
        $isYesNoOptions = count($labels) === 2
            && (
                (in_array('はい', $labels, true) && in_array('いいえ', $labels, true))
                || (in_array('yes', array_map('strtolower', $labels), true) && in_array('no', array_map('strtolower', $labels), true))
            );
        if ($isYesNoPrompt || ($isYesNoOptions && preg_match('/正式な(?:値|上限|期限|時刻|単位|仕様|条件)|何|どれ|いくつ/u', $question) !== 1)) {
            $violations[] = 'provisional_yes_no_only';
        }

        // 4. Reject catch-all options ("その他", "自由記述", etc.)
        foreach ($options as $opt) {
            if (preg_match('/^(?:その他|自由記述|別途指定|空欄|特になし)$/u', trim($opt['label'])) === 1) {
                $violations[] = 'forbidden_catchall_option';
                break;
            }
        }

        return array_values(array_unique($violations));
    }

    /**
     * @param  list<string>  $warnings
     */
    private function fail(
        string $reason,
        string $evidenceCategory,
        string $provider,
        string $model,
        string $promptVersion,
        ?string $inputHash,
        bool $externalAiCalled,
        array $warnings = [],
    ): StructuredQuestionResult {
        return new StructuredQuestionResult(
            outcome: 'generation_failed',
            evidenceCategory: $evidenceCategory,
            draftQuestion: '',
            suggestedOptions: [],
            noQuestionReason: null,
            warnings: $warnings,
            qualityViolations: [$reason],
            failureReason: $reason,
            provider: $provider,
            model: $model,
            promptVersion: $promptVersion,
            inputHash: $inputHash,
            externalAiCalled: $externalAiCalled,
            sendable: false,
            autoConfirmed: false,
            autoExcluded: false,
            requiresHumanConfirmation: true,
        );
    }

    /**
     * @return 'undecided'|'formal_agreed'|'technical_non_spec'|'insufficient_evidence'|'conflicting_evidence'
     */
    private function normalizeCategory(mixed $raw): string
    {
        return match ($raw) {
            'undecided' => 'undecided',
            'formal_agreed' => 'formal_agreed',
            'technical_non_spec' => 'technical_non_spec',
            'conflicting_evidence' => 'conflicting_evidence',
            default => 'insufficient_evidence',
        };
    }

    /** @param list<string> $expected */
    private function hasKeys(stdClass $object, array $expected): bool
    {
        $keys = array_keys(get_object_vars($object));

        return count($keys) === count($expected) && array_diff($expected, $keys) === [];
    }

    private function nonBlank(string $value, int $max): bool
    {
        $visible = preg_replace('/['.Str::INVISIBLE_CHARACTERS.']/u', '', $value) ?? '';

        return preg_match('/[^\s\p{Z}\p{C}]/u', $visible) === 1 && mb_strlen($value) <= $max;
    }

    private static function hasDuplicateKeys(string $json): bool
    {
        preg_match_all('/"(?:[^"\\\\]++|\\\\.)*+"|[{}\[\]:]/u', $json, $matches);
        $tokens = $matches[0];
        /** @var list<array<array-key, true>|null> $stack */
        $stack = [];
        foreach ($tokens as $i => $token) {
            if ($token === '{') {
                $stack[] = [];
            } elseif ($token === '[') {
                $stack[] = null;
            } elseif ($token === '}' || $token === ']') {
                array_pop($stack);
            } elseif ($token[0] === '"' && ($tokens[$i + 1] ?? null) === ':' && $stack !== [] && end($stack) !== null) {
                $key = (string) json_decode($token);
                $top = array_key_last($stack);
                if (isset($stack[$top][$key])) {
                    return true;
                }
                $stack[$top][$key] = true;
            }
        }

        return false;
    }
}

<?php

declare(strict_types=1);

namespace App\Ai\Structured;

/**
 * 構造化入力ベースの質問プレビュー結果。
 * 既存 QuestionController の送付可能な下書き（questions テーブル）とは完全に分離する。
 *
 * outcome は 3 値のみ:
 * - question_needed: 仕様解消に必要な質問あり（draftQuestion 非空）
 * - no_question:     追加質問なし（draftQuestion === '' / suggestedOptions === [] 必須）
 * - generation_failed: 出力検証失敗・生成失敗（draftQuestion === '' / suggestedOptions === [] 必須）
 */
final readonly class StructuredQuestionResult
{
    /**
     * @param  'question_needed'|'no_question'|'generation_failed'  $outcome
     * @param  'undecided'|'formal_agreed'|'technical_non_spec'|'insufficient_evidence'|'conflicting_evidence'  $evidenceCategory
     * @param  list<array{label: string, value: string, kind: 'suggested'}>  $suggestedOptions
     * @param  list<string>  $warnings
     * @param  list<string>  $qualityViolations
     */
    public function __construct(
        public string $outcome,
        public string $evidenceCategory,
        public string $draftQuestion,
        public array $suggestedOptions,
        public ?string $noQuestionReason,
        public array $warnings,
        public array $qualityViolations,
        public ?string $failureReason,
        public string $provider,
        public string $model,
        public string $promptVersion,
        public ?string $inputHash,
        public bool $externalAiCalled = false,
        public bool $sendable = false,
        public bool $autoConfirmed = false,
        public bool $autoExcluded = false,
        public bool $requiresHumanConfirmation = true,
        public string $purpose = QuestionPurposeRouter::PURPOSE_CUSTOMER_QUESTION,
        public bool $aiOutputSuppressed = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'outcome' => $this->outcome,
            'purpose' => $this->purpose,
            'evidence_category' => $this->evidenceCategory,
            'draft_question' => $this->draftQuestion,
            'suggested_options' => $this->suggestedOptions,
            'no_question_reason' => $this->noQuestionReason,
            'warnings' => $this->warnings,
            'quality_violations' => $this->qualityViolations,
            'failure_reason' => $this->failureReason,
            'provider' => $this->provider,
            'model' => $this->model,
            'prompt_version' => $this->promptVersion,
            'input_hash' => $this->inputHash,
            'external_ai_called' => $this->externalAiCalled,
            'ai_output_suppressed' => $this->aiOutputSuppressed,
            'sendable' => $this->sendable,
            'auto_confirmed' => $this->autoConfirmed,
            'auto_excluded' => $this->autoExcluded,
            'requires_human_confirmation' => $this->requiresHumanConfirmation,
        ];
    }
}

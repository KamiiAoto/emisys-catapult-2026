<?php

namespace App\Queries;

use App\Enums\AiRequestStatus;
use App\Enums\QuestionStatus;
use App\Models\AiRequest;
use App\Models\Question;
use App\Models\QuestionOption;

/**
 * 下書きの draft_version と ai_stale（docs/api.md 7-5）。どちらも仮置きの情報の指紋（KariInputHash）を使うので、ここで 1 回だけ作る。
 *
 * - draft_version：次の 5 つを決まった順の JSON にして SHA-256 にした 16 進の文字（docs/ai.md 4.4 の input_hash と同じやり方）。
 *   ①質問の ID ②body ③選択肢の文（並べた順。ID と label は入れない）④ai_request_id ⑤仮置きの情報の指紋（AI の案が入った下書きだけ。無ければ ""）。
 *   dev_note は入れない。下書きでなければ ""
 * - ai_stale：AI の案が入った下書きで、案を作ったときの指紋（ai_requests.input_hash）と今の指紋が違う、
 *   または同じ仮置きに対して後から no_question が返っている（再確認前の送付を禁止）
 *
 * 呼ぶ側は、仮置き→質問の順にロックした後で呼ぶ（比べてから保存・送るまでの間に変わらないように。docs/api.md 7-4）
 */
final class DraftState
{
    private function __construct(
        public readonly string $version,
        public readonly bool $aiStale,
        public readonly bool $requiresRegeneration = false,
    ) {}

    public static function of(Question $question): self
    {
        if ($question->status !== QuestionStatus::Draft) {
            return new self('', false);
        }

        $structured = isset($question->aiRequest?->response['decision_spec']);
        $current = $question->ai_request_id === null ? null : KariInput::read($question->kari, $structured);
        $kariHash = $current->hash ?? '';
        $context = $current?->toAi?->structuredInput['context_hash'] ?? null;
        $options = $question->options
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->map(fn (QuestionOption $option) => (string) $option->body)
            ->values()
            ->all();

        $input = [$question->id, $question->body ?? '', $options, $question->ai_request_id, $kariHash];
        $version = hash('sha256', (string) json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $hasNewerNoQuestion = $question->ai_request_id !== null
            && AiRequest::query()
                ->where('kari_id', $question->kari_id)
                ->where('id', '>', $question->ai_request_id)
                ->where('status', AiRequestStatus::NoQuestion->value)
                ->exists();
        $aiStale = $question->aiRequest !== null
            && ($question->aiRequest->input_hash !== $kariHash || $hasNewerNoQuestion);

        $requiresRegeneration = $structured && ($hasNewerNoQuestion || $context === null
            || ($question->aiRequest?->response['decision_spec']['context_hash'] ?? null) !== $context);

        return new self($version, $aiStale || $requiresRegeneration, $requiresRegeneration);
    }
}

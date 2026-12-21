<?php

declare(strict_types=1);

namespace App\Ai;

use JsonException;

/**
 * AI の API に、説明と目印の下の 1 行だけを送り、返事の生の文字列を受け取る（docs/ai.md 2.3）。
 * 返事が正しい形かどうかは見ない（ValidatedQuestionGenerator が見る）
 */
interface QuestionDraftTransport
{
    /**
     * @param  array{description: string, snippet: string}  $input
     *
     * @throws QuestionDraftTimeout 待ちきれなかった
     * @throws \RuntimeException そのほかの通信・提供元の失敗。例外のメッセージに秘密値を入れない
     * @throws JsonException 送る文字列を JSON にできない（不正な UTF-8 など）
     */
    public function request(array $input): QuestionDraftReply;
}

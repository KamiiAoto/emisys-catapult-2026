<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;

/**
 * お客様の回答の API（docs/api.md 8 章）を、回答ページと同じく、リンクの文字を X-Answer-Token ヘッダーに入れて呼ぶ
 */
trait UsesAnswerLink
{
    /** 8-1 質問を見る */
    protected function getAnswerForm(string $token): TestResponse
    {
        return $this->getJson('/api/answer', ['X-Answer-Token' => $token]);
    }

    /**
     * 8-2 回答する
     *
     * @param  array<string, mixed>  $input
     */
    protected function postAnswer(string $token, int|string $questionId, array $input = []): TestResponse
    {
        return $this->postJson("/api/answer/questions/{$questionId}", $input, ['X-Answer-Token' => $token]);
    }

    /** answer_url（/answer#文字）の、リンクの文字 */
    protected static function answerTokenIn(string $url): string
    {
        return (string) parse_url($url, PHP_URL_FRAGMENT);
    }
}

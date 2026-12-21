<?php

declare(strict_types=1);

namespace App\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Groq の Chat Completions（OpenAI 互換）に質問案を頼む（A1 #178）。
 * 送る本文は QuestionPromptBuilder が作る。やり直し・別のモデルへの切り替え・リダイレクトの追従はしない
 */
final readonly class GroqQuestionDraftTransport implements QuestionDraftTransport
{
    public const ENDPOINT = 'https://api.groq.com/openai/v1/chat/completions';

    public function __construct(
        private string $apiKey,
        private string $model,
        private int $timeoutSeconds,
        private QuestionPromptBuilder $builder = new QuestionPromptBuilder,
    ) {}

    public function request(array $input): QuestionDraftReply
    {
        $payload = $this->builder->build($input['description'], $input['snippet'])
            ->toChatCompletionsPayload($this->model);

        try {
            $response = Http::withToken($this->apiKey)
                ->acceptJson()
                ->timeout($this->timeoutSeconds)
                ->withoutRedirecting()
                ->post(self::ENDPOINT, $payload);
        } catch (ConnectionException $e) {
            // cURL の 28 番が「時間切れ」。メッセージにはキーが入らないが、念のため外には出さない
            if (str_contains($e->getMessage(), 'cURL error 28') || str_contains($e->getMessage(), 'timed out')) {
                throw new QuestionDraftTimeout('AI の返事を待ちきれませんでした');
            }
            throw new RuntimeException('AI の API につながりませんでした');
        }

        if (! $response->successful()) {
            throw new RuntimeException('AI の API がエラーを返しました（HTTP '.$response->status().'）');
        }

        $content = $response->json('choices.0.message.content');
        if (! is_string($content)) {
            throw new RuntimeException('AI の API の返事に本文がありませんでした');
        }

        return new QuestionDraftReply(
            $content,
            $this->tokens($response->json('usage.prompt_tokens')),
            $this->tokens($response->json('usage.completion_tokens')),
        );
    }

    private function tokens(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }
}

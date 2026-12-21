<?php

declare(strict_types=1);

namespace App\Ai;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Groq の Chat Completions（OpenAI 互換）に質問案を頼む（A1 #178）。
 * 送る本文は QuestionPromptBuilder が作る。やり直し・別のモデルへの切り替え・リダイレクトの追従はしない。
 * 失敗はすべて QuestionDraftTimeout・QuestionDraftOversized・RuntimeException のどれかにして返す（メッセージにキーを入れない）
 */
final readonly class GroqQuestionDraftTransport implements QuestionDraftTransport
{
    public const ENDPOINT = 'https://api.groq.com/openai/v1/chat/completions';

    /**
     * 受け取る HTTP の本文の上限。content は JSON の中で 1 文字が最大 6 バイト（\u0000）になるので、
     * これを超える本文の content は、必ず ValidatedQuestionGenerator::MAX_RAW_BYTES を超える
     */
    public const MAX_BODY_BYTES = 6 * ValidatedQuestionGenerator::MAX_RAW_BYTES + 64 * 1024;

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
            $response = $this->post($payload);
        } catch (ConnectionException|HttpClientException|GuzzleException $e) {
            // つながらない・時間切れ・エラーの返事の本文が途中で切れた（RequestException）など
            throw $this->classify($e);
        } catch (InvalidArgumentException) {
            // キーに改行が混ざっているなど。例外のメッセージや引数にキーが入るので、外に出さない
            throw new RuntimeException('AI の API に送る頼みを作れませんでした');
        }

        if (! $response->successful()) {
            throw new RuntimeException('AI の API がエラーを返しました（HTTP '.$response->status().'）');
        }

        $choice = $response->json('choices.0');
        if (! is_array($choice)) {
            throw new RuntimeException('AI の API の返事に本文がありませんでした');
        }

        // content が空（null）なのは、推論で出力の枠を使い切ったときなど。使えない返事として扱い、トークン数は残す
        $content = $choice['message']['content'] ?? null;

        return new QuestionDraftReply(
            is_string($content) ? $content : '',
            $this->tokens($response->json('usage.prompt_tokens')),
            $this->tokens($response->json('usage.completion_tokens')),
        );
    }

    /** @param  array<string, mixed>  $payload */
    private function post(array $payload): Response
    {
        return Http::withToken($this->apiKey)
            ->acceptJson()
            ->timeout($this->timeoutSeconds)
            ->withoutRedirecting()
            ->withOptions([
                // 大きすぎる返事は、読み終える前に切る（cURL error 63）
                'curl' => [CURLOPT_MAXFILESIZE_LARGE => self::MAX_BODY_BYTES],
                'on_headers' => function ($response) {
                    $length = $response->getHeaderLine('Content-Length');
                    if ($length !== '' && (int) $length > self::MAX_BODY_BYTES) {
                        throw new QuestionDraftOversized('AI の API の返事が大きすぎます');
                    }
                },
            ])
            ->post(self::ENDPOINT, $payload);
    }

    private function classify(Throwable $e): RuntimeException
    {
        // on_headers で投げたものは、Guzzle が包んで返す
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof QuestionDraftOversized) {
                return new QuestionDraftOversized('AI の API の返事が大きすぎます');
            }
        }

        // cURL の 28 番は時間切れ、63 番は上限より大きい返事
        $message = $e->getMessage();
        if (str_contains($message, 'cURL error 28') || str_contains($message, 'timed out')) {
            return new QuestionDraftTimeout('AI の返事を待ちきれませんでした');
        }
        if (str_contains($message, 'cURL error 63')) {
            return new QuestionDraftOversized('AI の API の返事が大きすぎます');
        }

        return new RuntimeException('AI の API とのやり取りに失敗しました');
    }

    private function tokens(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }
}

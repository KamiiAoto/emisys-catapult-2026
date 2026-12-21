<?php

declare(strict_types=1);

namespace App\Ai;

/**
 * config/ai.php の設定から、使う QuestionGenerator を選ぶ。
 * 設定がそろっていなければ NotConfiguredQuestionGenerator（外へは送らない）
 */
final class QuestionGeneratorFactory
{
    /** @param  array<string, mixed>  $config  config('ai') */
    public static function make(array $config): QuestionGenerator
    {
        $provider = self::text($config['provider'] ?? null);
        $model = self::text($config['model'] ?? null);
        $apiKey = self::text($config['api_key'] ?? null);

        if ($provider !== 'groq' || $model === '' || $apiKey === '') {
            return new NotConfiguredQuestionGenerator;
        }

        return new ValidatedQuestionGenerator(
            new GroqQuestionDraftTransport($apiKey, $model, max(1, (int) ($config['timeout_seconds'] ?? 30))),
            (int) ($config['monthly_limit'] ?? 0),
            $provider,
            $model,
            QuestionPromptBuilder::PROMPT_VERSION,
        );
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}

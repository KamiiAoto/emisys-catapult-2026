<?php

declare(strict_types=1);

namespace App\Ai;

use App\Ai\Structured\StructuredQuestionPromptBuilder;

/**
 * config/ai.php の設定から、使う QuestionGenerator を選ぶ。
 * 設定がそろっていなければ NotConfiguredQuestionGenerator（外へは送らない）
 */
final class QuestionGeneratorFactory
{
    /**
     * @param  array<string, mixed>  $config  config('ai')
     * @param  int  $userId  1 日の上限を数える利用者。外へは送らない
     */
    public static function make(array $config, int $userId = 0): QuestionGenerator
    {
        $provider = self::text($config['provider'] ?? null);
        $model = self::text($config['model'] ?? null);
        $apiKey = self::text($config['api_key'] ?? null);
        $promptMode = self::text($config['prompt_mode'] ?? 'v1') ?: 'v1';

        // 改行などの制御文字が混ざったキーは使えない（送るときに例外になり、その引数にキーが入る）
        if ($provider !== 'groq' || $model === '' || $apiKey === '' || preg_match('/[\x00-\x1F\x7F]/', $apiKey) === 1) {
            return new NotConfiguredQuestionGenerator;
        }

        $structured = $promptMode === 'structured';

        return new ValidatedQuestionGenerator(
            new GroqQuestionDraftTransport($apiKey, $model, max(1, (int) ($config['timeout_seconds'] ?? 30))),
            (int) ($config['monthly_limit'] ?? 0),
            $provider,
            $model,
            $structured ? StructuredQuestionPromptBuilder::PROMPT_VERSION : QuestionPromptBuilder::PROMPT_VERSION,
            structuredMode: $structured,
            dailyLimit: new DailyAiLimit($userId, (int) ($config['daily_limit_per_user'] ?? 0), (int) ($config['daily_limit'] ?? 0)),
        );
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}

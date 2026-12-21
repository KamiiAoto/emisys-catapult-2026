<?php

namespace App\Ai;

use App\Enums\AiRequestStatus;

/**
 * AI をまだつないでいないときの実装。外へは送らず、いつも not_configured を返す（docs/ai.md 4.3）。
 * AI の設定（config/ai.php）がそろっていないときに QuestionGeneratorFactory が選ぶ
 */
final class NotConfiguredQuestionGenerator implements QuestionGenerator
{
    public function generate(QuestionGenerationInput $input, int $projectId): GeneratedQuestion
    {
        return new GeneratedQuestion(AiRequestStatus::NotConfigured);
    }
}

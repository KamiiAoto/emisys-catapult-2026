<?php

namespace App\Ai;

use App\Enums\AiRequestStatus;
use App\Models\Kari;

/**
 * AI をまだつないでいないときの実装。外へは送らず、いつも not_configured を返す（docs/ai.md 4.3）。
 * A1（#28）で本物の実装ができたら、QuestionGenerator の #[Bind] をそちらに替える
 */
final class NotConfiguredQuestionGenerator implements QuestionGenerator
{
    public function generate(Kari $kari): GeneratedQuestion
    {
        return new GeneratedQuestion(AiRequestStatus::NotConfigured);
    }
}

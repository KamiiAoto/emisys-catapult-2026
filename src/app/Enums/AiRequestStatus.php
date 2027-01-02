<?php

namespace App\Enums;

/**
 * AI を呼んだ結果（ai_requests.status。docs/ai.md 4.3。stale は保存しない）
 */
enum AiRequestStatus: string
{
    case Candidate = 'candidate';
    case NoQuestion = 'no_question';
    case NotConfigured = 'not_configured';
    case InvalidInput = 'invalid_input';
    case InvalidOutput = 'invalid_output';
    case Timeout = 'timeout';
    case ProviderError = 'provider_error';
    case BudgetExceeded = 'budget_exceeded';
}

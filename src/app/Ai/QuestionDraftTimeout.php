<?php

declare(strict_types=1);

namespace App\Ai;

use RuntimeException;

/**
 * AI の API の返事を、AI_TIMEOUT_SECONDS まで待っても受け取れなかった（ai_requests.status は timeout）
 */
final class QuestionDraftTimeout extends RuntimeException {}

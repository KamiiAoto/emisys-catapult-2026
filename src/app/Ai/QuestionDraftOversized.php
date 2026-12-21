<?php

declare(strict_types=1);

namespace App\Ai;

use RuntimeException;

/**
 * AI の API の返事が大きすぎて、読まずに捨てた（ai_requests.status は invalid_output）
 */
final class QuestionDraftOversized extends RuntimeException {}

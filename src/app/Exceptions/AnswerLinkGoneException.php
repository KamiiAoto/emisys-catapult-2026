<?php

namespace App\Exceptions;

use App\Enums\AnswerLinkGoneReason;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * もう使えない回答リンクを開いた・送ったとき。410 と理由を返す（docs/api.md 8-1・8-2）
 */
final class AnswerLinkGoneException extends RuntimeException
{
    public function __construct(public readonly AnswerLinkGoneReason $reason)
    {
        parent::__construct($reason->message());
    }

    /**
     * お客様の操作で起きるふつうのことなので、ログに残さない（true を返すと「報告は済んだ」の意味になる）
     */
    public function report(): bool
    {
        return true;
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'reason' => $this->reason->value,
        ], 410);
    }
}

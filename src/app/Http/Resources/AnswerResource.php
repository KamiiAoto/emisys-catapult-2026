<?php

namespace App\Http\Resources;

use App\Models\Answer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 回答（docs/api.md 8-2 の返事。7-5 の answer も同じ形）。空の項目は "" で返す
 */
class AnswerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Answer $answer */
        $answer = $this->resource;

        return self::fields($answer);
    }

    /**
     * 質問の詳細（7-5）の中に入れるときも、同じ形にするために使う
     *
     * @return array{option_label: string, option_body: string, body: string, respondent_name: string, created_at: string|null}
     */
    public static function fields(Answer $answer): array
    {
        return [
            'option_label' => $answer->option->label ?? '',
            'option_body' => $answer->option->body ?? '',
            'body' => $answer->body ?? '',
            'respondent_name' => $answer->respondent_name ?? '',
            'created_at' => $answer->created_at?->toIso8601String(),
        ];
    }
}

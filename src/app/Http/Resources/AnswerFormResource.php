<?php

namespace App\Http\Resources;

use App\Models\Question;
use App\Models\QuestionOption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * お客様の回答フォームに出すもの（docs/api.md 8-1）。お客様に見せてよいものだけを返す。
 * コードの場所・AI の案・開発者のメモ・仮置きの理由とほかの候補は、ここに足さない
 */
class AnswerFormResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Question $question */
        $question = $this->resource;

        return [
            'project_name' => $question->kari->project->name,
            'question' => [
                'body' => $question->body ?? '',
                'options' => $question->options->map(fn (QuestionOption $option) => [
                    'id' => $option->id,
                    'label' => $option->label,
                    'body' => $option->body,
                ])->all(),
            ],
            'expires_at' => $question->answer_token_expires_at?->toIso8601String(),
        ];
    }
}

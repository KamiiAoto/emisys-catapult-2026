<?php

namespace App\Http\Resources;

use App\Models\Project;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Support\AnswerLink;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * お客様の回答フォームに出すもの（docs/api.md 8-1）。お客様に見せてよいものだけを返す。
 * コードの場所・AI の案・開発者のメモ・仮置きの理由とほかの候補は、ここに足さない。
 * openQuestions（答えられる質問）とその options、sentQuestions とその answer を読み込んでから渡す
 */
class AnswerFormResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Project $project */
        $project = $this->resource;

        return [
            'project_name' => $project->name,
            'questions' => $project->openQuestions->map(fn (Question $question) => [
                'id' => $question->id,
                'body' => $question->body ?? '',
                'options' => $question->options->map(fn (QuestionOption $option) => [
                    'id' => $option->id,
                    'label' => $option->label,
                    'body' => $option->body,
                ])->all(),
                'expires_at' => $question->answer_token_expires_at?->toIso8601String(),
            ])->all(),
            'gone_questions' => $project->sentQuestions
                ->map(fn (Question $question) => ['id' => $question->id, 'reason' => AnswerLink::goneReason($question)?->value])
                ->whereNotNull('reason')
                ->values()
                ->all(),
        ];
    }
}

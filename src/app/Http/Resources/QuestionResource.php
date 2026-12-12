<?php

namespace App\Http\Resources;

use App\Enums\QuestionStatus;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Queries\KariInputHash;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 質問の詳細（docs/api.md 7-5）。7-1〜7-3・7-6 も同じ形で返す。回答用のリンクそのものは返さない
 */
class QuestionResource extends JsonResource
{
    /** 一緒に読むもの（N+1 にしないため） */
    public const RELATIONS = ['kari', 'options', 'aiRequest', 'creator:id,name', 'sender:id,name', 'answer.option'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Question $question */
        $question = $this->resource;
        $kari = $question->kari;
        $answer = $question->answer;

        return [
            'id' => $question->id,
            'kari' => [
                'id' => $kari->id,
                'code' => $kari->code,
                'description' => $kari->description ?? '',
                'status' => $kari->status->value,
            ],
            'status' => $question->status->value,
            'ai_body' => $question->ai_body ?? '',
            'body' => $question->body ?? '',
            'dev_note' => $question->dev_note ?? '',
            'options' => $question->options->map(fn (QuestionOption $option) => [
                'id' => $option->id,
                'label' => $option->label,
                'body' => $option->body,
            ])->all(),
            'ai_warnings' => self::aiWarnings($question),
            'ai_stale' => self::aiStale($question),
            'created_by' => [
                'id' => $question->creator->id,
                'name' => $question->creator->name,
            ],
            'created_at' => $question->created_at?->toIso8601String(),
            'sent_by' => $question->sender === null ? null : [
                'id' => $question->sender->id,
                'name' => $question->sender->name,
            ],
            'sent_at' => $question->sent_at?->toIso8601String(),
            // 取り下げた後も消さずに返す（#74 のレビュー）
            'answer_url_expires_at' => $question->answer_token_expires_at?->toIso8601String(),
            'answer' => $answer === null ? null : [
                'option_label' => $answer->option->label ?? '',
                'option_body' => $answer->option->body ?? '',
                'body' => $answer->body ?? '',
                'respondent_name' => $answer->respondent_name ?? '',
                'created_at' => $answer->created_at?->toIso8601String(),
            ],
        ];
    }

    /**
     * 今の下書きに入っている AI 案の注意。AI を使っていなければ []（いつも配列）
     *
     * @return list<string>
     */
    private static function aiWarnings(Question $question): array
    {
        $warnings = $question->aiRequest?->response['warnings'] ?? [];

        return is_array($warnings) ? array_values(array_filter($warnings, is_string(...))) : [];
    }

    /**
     * AI の案を作った後で、仮置きの情報が変わったか。下書きで、AI の案を使っているときだけ見る（7-5）
     */
    private static function aiStale(Question $question): bool
    {
        if ($question->status !== QuestionStatus::Draft || $question->aiRequest === null) {
            return false;
        }

        return $question->aiRequest->input_hash !== KariInputHash::of($question->kari);
    }
}

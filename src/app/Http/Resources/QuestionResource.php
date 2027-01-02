<?php

namespace App\Http\Resources;

use App\Models\Question;
use App\Models\QuestionOption;
use App\Queries\DraftState;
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
        $draft = DraftState::of($question);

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
            'ai_stale' => $draft->aiStale,
            ...($draft->requiresRegeneration ? ['requires_regeneration' => true] : []),
            'draft_version' => $draft->version,
            'generation_source' => self::generationSource($question),
            'external_ai_called' => (bool) ($question->aiRequest?->response['external_ai_called'] ?? ($question->ai_request_id !== null && $question->aiRequest?->provider !== 'decision-direct-template')),
            'generation_provider' => (string) ($question->aiRequest->provider ?? ''),
            'generation_prompt_version' => (string) ($question->aiRequest->prompt_version ?? ''),
            'decision_spec' => is_array($question->aiRequest?->response['decision_spec'] ?? null)
                ? $question->aiRequest->response['decision_spec']
                : null,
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
            'answer' => $answer === null ? null : AnswerResource::fields($answer),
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

    private static function generationSource(Question $question): string
    {
        if ($question->ai_request_id === null || $question->aiRequest === null) {
            return 'manual';
        }
        $explicit = $question->aiRequest->response['generation_source'] ?? null;
        if (is_string($explicit) && $explicit !== '') {
            return $explicit;
        }
        if ($question->aiRequest->provider === 'decision-direct-template') {
            return 'decision_direct_template';
        }
        $pv = (string) ($question->aiRequest->prompt_version ?? '');
        if (str_contains($pv, 'v3.1')) {
            return 'ai_v3_1';
        }
        if (str_contains($pv, 'v2.0')) {
            return 'ai_v2';
        }

        return 'ai_v1';
    }
}

<?php

namespace App\Http\Resources;

use App\Models\Kari;
use App\Models\KariStatusHistory;
use App\Models\Question;
use App\Queries\KariWarnings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 仮置きの詳細（docs/api.md 6-2・6-3・6-4 の返り）。6-1 の 1 件分から latest_question を除き、
 * project_id・reason・alternatives・questions・history を足した形。
 * 中身は App\Queries\KariDetails::loadInto() で読み込んでから渡す。
 *
 * @mixin Kari
 */
class KariDetailResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Kari $kari */
        $kari = $this->resource;

        return [
            'id' => $kari->id,
            'project_id' => $kari->project_id,
            'code' => $kari->code,
            'description' => $kari->description ?? '',
            'reason' => $kari->reason ?? '',
            'alternatives' => $kari->alternatives ?? '',
            'status' => $kari->status->value,
            'warnings' => KariWarnings::of($kari),
            'locations' => KariResource::locations($kari),
            // 新しい順。中身は 7-5 で見る
            'questions' => $kari->questions->map(fn (Question $question) => [
                'id' => $question->id,
                'status' => $question->status->value,
                'answered' => (bool) $question->getAttribute('answer_exists'),
                'body' => $question->body ?? '',
                'created_at' => $question->created_at?->toIso8601String(),
            ])->all(),
            // 新しい順。最初の行は from_status が null（文字の項目で null になるのはここだけ。API 仕様 1 章）
            'history' => $kari->statusHistories->map(fn (KariStatusHistory $history) => [
                'id' => $history->id,
                'from_status' => $history->from_status?->value,
                'to_status' => $history->to_status->value,
                'cause' => $history->cause->value,
                'changed_by' => $history->changer === null ? null : [
                    'id' => $history->changer->id,
                    'name' => $history->changer->name,
                ],
                'note' => $history->note ?? '',
                'created_at' => $history->created_at?->toIso8601String(),
            ])->all(),
            'first_seen_at' => $kari->firstImport->created_at?->toIso8601String(),
            'updated_at' => $kari->updated_at?->toIso8601String(),
        ];
    }
}

<?php

namespace App\Http\Resources;

use App\Models\Kari;
use App\Models\KariLocation;
use App\Queries\KariDetails;
use App\Queries\KariWarnings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 仮置き一覧の 1 件（docs/api.md 6-1）。中身は App\Queries\KariDetails::applyTo() で読み込んでから渡す。
 *
 * @mixin Kari
 */
class KariResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Kari $kari */
        $kari = $this->resource;
        $latest = $kari->latestQuestion;

        return [
            'id' => $kari->id,
            'code' => $kari->code,
            'description' => $kari->description ?? '',
            'status' => $kari->status->value,
            'source_type' => $kari->source_type ?? Kari::SOURCE_MARKER,
            'source_candidate_id' => $kari->source_candidate_id,
            'source_commit_sha' => $kari->source_commit_sha,
            'warnings' => KariWarnings::of($kari),
            'locations' => self::locations($kari),
            'latest_question' => $latest === null ? null : [
                'id' => $latest->id,
                'status' => $latest->status->value,
            ],
            'first_seen_at' => $kari->firstImport->created_at?->toIso8601String(),
            'updated_at' => $kari->updated_at?->toIso8601String(),
        ];
    }

    /**
     * 最後に見つかった取込みの場所（6 章）。抜粋のハッシュはサーバの中で判定に使うだけなので返さない
     *
     * @return list<array<string, mixed>>
     */
    public static function locations(Kari $kari): array
    {
        return KariDetails::lastSeen($kari->locations)
            ->map(fn (KariLocation $location) => [
                'id' => $location->id,
                'import_id' => $location->import_id,
                'file_path' => $location->file_path,
                'line' => $location->line,
                'snippet' => $location->snippet,
                'marker_present' => $location->marker_present,
            ])
            ->all();
    }
}

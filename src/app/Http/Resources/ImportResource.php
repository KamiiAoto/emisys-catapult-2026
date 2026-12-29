<?php

namespace App\Http\Resources;

use App\Enums\ImportStatus;
use App\Models\Import;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 取込みの結果（docs/api.md 5-7。例：resources/api-examples/imports/show.json）。
 * 数は ImportController::withCounts() で数えたものを使う。途中・失敗は 0
 *
 * @mixin Import
 */
class ImportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Import $import */
        $import = $this->resource;
        $succeeded = $import->status === ImportStatus::Succeeded;

        return [
            'id' => $import->id,
            'project_id' => $import->project_id,
            'status' => $import->status->value,
            'source_type' => $import->source_type,
            'source' => $import->source,
            'commit_sha' => $import->commit_sha ?? '',
            'imported_by' => [
                'id' => $import->importer->id,
                'name' => $import->importer->name,
            ],
            'marker_count' => $succeeded ? (int) $import->getAttribute('marker_count') : 0,
            'new_kari_count' => $succeeded ? (int) $import->getAttribute('new_kari_count') : 0,
            'fixed_kari_count' => $succeeded ? (int) $import->getAttribute('fixed_kari_count') : 0,
            'warnings' => $succeeded ? ($import->warnings ?? []) : [],
            'error_message' => $import->error_message ?? '',
            'created_at' => $import->created_at?->toIso8601String(),
        ];
    }
}

<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** プロジェクト全体構造マップ DTO を公開する Resource（Eloquent モデルは直接渡さない）。 */
class ProjectStructureMapResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $data */
        $data = $this->resource;

        return array_intersect_key($data, array_flip([
            'id',
            'label',
            'source_parsed_on_read',
            'is_latest_import',
            'analysis_status',
            'error_message',
            'project',
            'import',
            'snapshot',
            'coverage',
            'declared_context',
            'role_classifier_meta',
            'kari_scan',
            'candidate_scan',
            'counts',
            'nodes',
            'edges',
            'karis',
            'candidates',
        ]));
    }
}

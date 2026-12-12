<?php

namespace App\Http\Resources;

use App\Enums\KariStatus;
use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * プロジェクト（docs/api.md 5-1 の1件分。members を読み込んであれば 5-3 の形）。
 * 数は App\Queries\ProjectSummary で読み込んでから渡す。
 *
 * @mixin Project
 */
class ProjectResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Project $project */
        $project = $this->resource;
        $lastImportedAt = $project->getAttribute('last_imported_at');

        $kariCounts = [];
        foreach (KariStatus::cases() as $status) {
            $kariCounts[$status->value] = (int) $project->getAttribute("kari_{$status->value}_count");
        }

        return [
            'id' => $project->id,
            'name' => $project->name,
            'description' => $project->description ?? '',
            'repository_url' => $project->repository_url ?? '',
            'created_by' => [
                'id' => $project->creator->id,
                'name' => $project->creator->name,
            ],
            'member_count' => (int) $project->getAttribute('members_count'),
            'kari_counts' => $kariCounts,
            // 警告の付け方は K3（#31）で決まる（docs/api.md 2 章・未決）。決まったら、その計算を呼ぶ形に替える
            'warning_count' => 0,
            'last_imported_at' => $lastImportedAt === null ? null : Carbon::parse($lastImportedAt)->toIso8601String(),
            'created_at' => $project->created_at?->toIso8601String(),
            'members' => MemberResource::collection($this->whenLoaded('members')),
        ];
    }
}

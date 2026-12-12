<?php

namespace App\Queries;

use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;

/**
 * 一覧のカードに出す数（メンバーの数・状態ごとの仮置きの数・最後に成功した取込みの日時）を、
 * プロジェクトと一緒に読む（docs/api.md 5-1・5-3）。
 * 一覧（クエリ）と1件（読み込み済みのモデル）で、数え方を1か所にそろえるためのクラス。
 */
final class ProjectSummary
{
    /**
     * @param  Builder<Project>  $query
     * @return Builder<Project>
     */
    public static function applyTo(Builder $query): Builder
    {
        return $query
            ->with('creator:id,name')
            ->withCount(self::counts())
            ->withMax(self::lastImport(), 'created_at');
    }

    public static function loadInto(Project $project, bool $withMembers = false): Project
    {
        $project->load('creator:id,name')
            ->loadCount(self::counts())
            ->loadMax(self::lastImport(), 'created_at');

        if ($withMembers) {
            // 足した順（作った人が先頭）
            $project->load(['members' => fn ($q) => $q->orderByPivot('created_at')->orderBy('users.id')]);
        }

        return $project;
    }

    /**
     * members_count と、kari_<状態>_count（unasked・asked・answered・fixed）
     *
     * @return array<int|string, mixed>
     */
    private static function counts(): array
    {
        $counts = ['members'];

        foreach (KariStatus::cases() as $status) {
            $counts["karis as kari_{$status->value}_count"] = fn ($q) => $q->where('status', $status->value);
        }

        return $counts;
    }

    /**
     * 最後に「成功した」取込み（processing・failed は数えない）
     *
     * @return array<string, mixed>
     */
    private static function lastImport(): array
    {
        return [
            'imports as last_imported_at' => fn ($q) => $q->where('status', ImportStatus::Succeeded->value),
        ];
    }
}

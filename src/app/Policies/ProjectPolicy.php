<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;

/**
 * プロジェクトを見る・変えるのは、メンバーだけ（docs/api.md 1章「権限」）。
 * メンバーの中に役割の違いはない。メンバーを足すのも、メンバーなら誰でもできる。
 *
 * URL にプロジェクトが無い API（仮置き・質問・取込み）は、親のプロジェクトで確かめる。
 * 例：Gate::authorize('view', $kari->project);
 * 違えば 403（{ "message": "This action is unauthorized." }）。
 */
class ProjectPolicy
{
    public function view(User $user, Project $project): bool
    {
        return $project->hasMember($user);
    }

    public function update(User $user, Project $project): bool
    {
        return $project->hasMember($user);
    }
}

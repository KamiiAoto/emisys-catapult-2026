<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProjectRequest;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Models\User;
use App\Queries\ProjectSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * プロジェクトの一覧・作成・詳細（docs/api.md 5-1〜5-3）
 */
class ProjectController extends Controller
{
    /**
     * 5-1 自分がメンバーのプロジェクトだけを、新しい順で返す
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();

        $projects = ProjectSummary::applyTo(
            Project::query()->whereHas('members', fn ($q) => $q->whereKey($user->getKey()))
        )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return ProjectResource::collection($projects);
    }

    /**
     * 5-2 プロジェクトを作る。作った人もメンバーに入る
     */
    public function store(StoreProjectRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $project = DB::transaction(function () use ($request, $user) {
            $project = Project::create([
                'name' => $request->validated('name'),
                'description' => $request->validated('description'),
                'repository_url' => $request->validated('repository_url'),
                'created_by' => $user->getKey(),
            ]);
            $project->members()->attach($user->getKey());

            return $project;
        });

        return (new ProjectResource(ProjectSummary::loadInto($project, withMembers: true)))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * 5-3 プロジェクトの詳細。メンバーでなければ 403
     */
    public function show(Request $request, Project $project): ProjectResource
    {
        // B1（#20）でメンバーか確かめる Policy ができたら、Gate::authorize('view', $project) に替える
        Gate::allowIf(fn (User $user) => $project->members()->whereKey($user->getKey())->exists());

        return new ProjectResource(ProjectSummary::loadInto($project, withMembers: true));
    }
}

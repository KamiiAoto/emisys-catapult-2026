<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * お客様用の回答リンク（docs/api.md 5-8）
 */
class ProjectAnswerLinkController extends Controller
{
    /**
     * 5-8 作り直す。前のリンクは、この時から使えなくなる（404）。質問と回答は変えない
     */
    public function store(Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        $project->renewAnswerLink();

        return response()->json(['data' => ['answer_url' => $project->answerUrl()]]);
    }
}

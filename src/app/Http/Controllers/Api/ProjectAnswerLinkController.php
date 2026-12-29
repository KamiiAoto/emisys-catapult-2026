<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * お客様用の回答リンク（docs/api.md 5-8）
 */
class ProjectAnswerLinkController extends Controller
{
    /**
     * 5-8 作り直す。前のリンクは、この時から使えなくなる（404）。質問と回答は変えない。
     * 画面が見ていたリンクが今のリンクと違えば、作り直さない（409）。ほかのメンバーが作ったばかりのリンクを止めないため
     */
    public function store(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        // 読めなくなったリンクは ""（5-3）。空の文字は、ここに届く前に null になっている
        $seen = $request->validate(['answer_url' => ['present', 'nullable', 'string']])['answer_url'] ?? '';

        $project = DB::transaction(function () use ($project, $seen): Project {
            $current = Project::query()->lockForUpdate()->findOrFail($project->id);
            abort_if($current->answerUrl() !== $seen, 409, '回答ページの URL は、もう新しくなっています。');
            $current->renewAnswerLink();

            return $current;
        });

        return response()->json(['data' => ['answer_url' => $project->answerUrl()]]);
    }
}

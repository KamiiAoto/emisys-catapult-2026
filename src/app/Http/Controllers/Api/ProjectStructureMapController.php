<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectStructureMapResource;
use App\Models\Project;
use App\Queries\ProjectStructureMapQuery;
use App\Support\Graph\GraphInputException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * プロジェクト全体のコード構造マップ読取り専用 API。
 * 既存のプロジェクト閲覧権限（ProjectPolicy::view）に従い、既存の部分グラフ API は維持する。
 */
class ProjectStructureMapController extends Controller
{
    public function show(Request $request, Project $project, ProjectStructureMapQuery $query): ProjectStructureMapResource
    {
        Gate::authorize('view', $project);

        $importId = null;
        $rawImportId = $request->query('import_id');
        if ($rawImportId !== null && $rawImportId !== '') {
            $parsed = filter_var($rawImportId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parsed === false) {
                throw ValidationException::withMessages(['import_id' => 'import_id は正の整数で指定してください。']);
            }
            $importId = $parsed;
        }

        $rawIncludePretrained = $request->query('include_pretrained');
        $includePretrained = ($rawIncludePretrained === null || $rawIncludePretrained === '')
            ? (bool) config('graph.include_pretrained_roles', false)
            : in_array(strtolower((string) $rawIncludePretrained), ['1', 'true', 'yes'], true);

        try {
            return new ProjectStructureMapResource($query->get($project, $importId, $includePretrained));
        } catch (GraphInputException $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }
    }

    /**
     * 候補に対する構造化 A1 入力 JSON を返す（読取り専用・外部 AI API は呼び出さない）。
     */
    public function a1Input(Request $request, Project $project, int $candidate, ProjectStructureMapQuery $query): JsonResponse
    {
        Gate::authorize('view', $project);

        $rawIncludePretrained = $request->query('include_pretrained');
        $includePretrained = ($rawIncludePretrained === null || $rawIncludePretrained === '')
            ? (bool) config('graph.include_pretrained_roles', false)
            : in_array(strtolower((string) $rawIncludePretrained), ['1', 'true', 'yes'], true);

        try {
            return response()->json(['data' => $query->getA1Input($project, $candidate, $includePretrained)]);
        } catch (GraphInputException $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }
    }
}

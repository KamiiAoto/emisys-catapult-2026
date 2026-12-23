<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectStructureMapResource;
use App\Models\Project;
use App\Queries\ProjectStructureMapQuery;
use App\Support\Graph\GraphInputException;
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

        try {
            return new ProjectStructureMapResource($query->get($project, $importId));
        } catch (GraphInputException $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }
    }
}

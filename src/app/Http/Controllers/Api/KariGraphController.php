<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\KariGraphResource;
use App\Models\Kari;
use App\Queries\KariGraphQuery;
use App\Support\Graph\GraphCapacityException;
use App\Support\Graph\GraphInputException;
use App\Support\Graph\GraphRequestOptions;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;

class KariGraphController extends Controller
{
    public function show(Request $request, Kari $kari, KariGraphQuery $query): KariGraphResource
    {
        Gate::authorize('view', $kari->project);
        try {
            $input = GraphRequestOptions::parse((string) $request->server('QUERY_STRING', ''));
        } catch (GraphInputException $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }
        try {
            return new KariGraphResource($query->get($kari, $input['location_id'], $input['options']));
        } catch (GraphInputException $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        } catch (GraphCapacityException $e) {
            abort(503, 'グラフが大きすぎるため表示できません。');
        } catch (InvalidArgumentException $e) {
            if ($e->getMessage() === 'max_nodes_below_seed_count') {
                throw ValidationException::withMessages(['max_nodes' => '照合候補をすべて表示できる件数を指定してください。']);
            }
            report($e);
            abort(500, 'グラフを取得できませんでした。');
        } catch (DomainException|JsonException $e) {
            report($e);
            abort(500, 'グラフを取得できませんでした。');
        }
    }
}

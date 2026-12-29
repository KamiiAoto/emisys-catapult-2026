<?php

namespace App\Http\Controllers\Api;

use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Http\Controllers\Controller;
use App\Http\Resources\ImportResource;
use App\Jobs\RunImport;
use App\Models\Import;
use App\Models\Project;
use App\Models\User;
use App\Services\GithubRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * 取込み（docs/api.md 5-5〜5-7。K2 #30）
 */
class ImportController extends Controller
{
    /**
     * これより長く processing のままの取込みは、ジョブが止まったとみなして failed にする
     * （そのままだと、ずっと 409 になって取り込み直せないため）
     */
    public const STALE_AFTER_MINUTES = 15;

    /**
     * 5-5 コードを取り込む。すぐに 202 を返し、取込みはキューのジョブ（RunImport）で行う。
     * repository_url を送ると、プロジェクトの repository_url をその値に書き換えてから取り込む
     */
    public function store(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        $data = $request->validate([
            'repository_url' => ['nullable', 'string', 'max:1024'],
        ], [
            'repository_url.max' => 'URL は 1024 文字までにしてください。',
        ]);
        // zip の取込みは、予備に残すかが決まっていない（Q1）。黙って URL から取り込まないよう、断る
        if ($request->hasFile('file') || $request->has('file')) {
            throw ValidationException::withMessages(['file' => 'zip の取込みは、まだできません。GitHub の URL から取り込んでください。']);
        }

        $url = filled($data['repository_url'] ?? null) ? trim($data['repository_url']) : $project->repository_url;
        if (blank($url)) {
            throw ValidationException::withMessages(['repository_url' => '取り込む GitHub のリポジトリの URL を入力してください。']);
        }
        if (GithubRepository::parse($url) === null) {
            throw ValidationException::withMessages(['repository_url' => 'GitHub のリポジトリの URL（https://github.com/持ち主/名前）を入力してください。']);
        }

        /** @var User $user */
        $user = $request->user();

        $import = DB::transaction(function () use ($project, $url, $user) {
            // 同じプロジェクトの取込みが同時に 2 つ始まらないよう、プロジェクトの行で順番にする
            Project::query()->whereKey($project->id)->lockForUpdate()->first();

            $this->failStaleImports($project);
            if ($project->imports()->where('status', ImportStatus::Processing)->exists()) {
                abort(409, 'このプロジェクトは今、取り込んでいる途中です。終わってから、もう一度取り込んでください。');
            }

            if ($project->repository_url !== $url) {
                $project->update(['repository_url' => $url]);
            }

            return $project->imports()->create([
                'imported_by' => $user->id,
                'source_type' => 'git',
                'source' => $url,
                'status' => ImportStatus::Processing,
            ]);
        });

        // コミットした後で積む（ジョブが、まだ見えない行を読まないように）
        RunImport::dispatch($import->id)->afterCommit();

        // 返すのは積んだ時点の形（processing。数は 0）。結果は 5-7 で見る
        return (new ImportResource($import->setRelation('importer', $user)))->response()->setStatusCode(202);
    }

    /**
     * 5-6 取込みの履歴（新しい順）
     */
    public function index(Project $project): AnonymousResourceCollection
    {
        Gate::authorize('view', $project);

        $imports = self::withCounts($project->imports()->getQuery())
            ->latest()
            ->latest('id')
            ->get();

        return ImportResource::collection($imports);
    }

    /**
     * 5-7 取込みの結果。画面は processing でなくなるまで 2 秒ごとに呼ぶ
     */
    public function show(Import $import): ImportResource
    {
        Gate::authorize('view', $import->project);

        $import = self::withCounts(Import::query())->findOrFail($import->id);

        return new ImportResource($import);
    }

    /**
     * marker_count＝その回に目印があった場所の数、new_kari_count＝その回に初めて見つかった番号の数、
     * fixed_kari_count＝その回に「修正済み」になった仮置きの数。
     * 履歴は取込みと同じトランザクションで書かれ、同じプロジェクトの取込みは同時に 2 つ動かないので、
     * 取込みが始まってから終わるまでの間の、取込みがきっかけの履歴を数える
     *
     * @param  Builder<Import>  $query
     * @return Builder<Import>
     */
    private static function withCounts(Builder $query): Builder
    {
        return $query->with('importer:id,name')->withCount([
            'kariLocations as marker_count' => fn (Builder $q) => $q->where('marker_present', true),
            'firstKaris as new_kari_count',
            'kariStatusHistories as fixed_kari_count' => fn (Builder $q) => $q
                ->where('kari_status_histories.to_status', KariStatus::Fixed)
                ->where('kari_status_histories.cause', KariStatusCause::Import)
                ->whereColumn('kari_status_histories.created_at', '>=', 'imports.created_at')
                ->whereColumn('kari_status_histories.created_at', '<=', 'imports.updated_at'),
        ]);
    }

    private function failStaleImports(Project $project): void
    {
        /** @var HasMany<Import, Project> $stale */
        $stale = $project->imports()
            ->where('status', ImportStatus::Processing)
            ->where('created_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES));

        foreach ($stale->get() as $import) {
            RunImport::markFailed($import, '取り込みが時間内に終わりませんでした。もう一度取り込んでください。');
        }
    }
}

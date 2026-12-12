<?php

namespace App\Http\Controllers\Api;

use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Http\Controllers\Controller;
use App\Http\Requests\IndexKariRequest;
use App\Http\Requests\UpdateKariRequest;
use App\Http\Requests\UpdateKariStatusRequest;
use App\Http\Resources\KariDetailResource;
use App\Http\Resources\KariResource;
use App\Models\Kari;
use App\Models\Project;
use App\Models\User;
use App\Queries\KariDetails;
use App\Queries\KariWarnings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * 仮置きの一覧・詳細・理由の更新・状態の更新（docs/api.md 6-1〜6-4）
 */
class KariController extends Controller
{
    /** 番号の形（docs/marker.md 1 章）。次の番号を出すのに使う */
    private const CODE_PATTERN = '/^Q-(\d{3})$/';

    /**
     * 6-1 仮置きの一覧。番号の順。絞り込み（status・warning・q）はどれも省いてよい
     */
    public function index(IndexKariRequest $request, Project $project): AnonymousResourceCollection
    {
        $query = KariDetails::applyTo($project->karis()->getQuery())->orderBy('code');

        if ($statuses = $request->statuses()) {
            $query->whereIn('status', $statuses);
        }
        $keyword = trim((string) $request->query('q', ''));
        if ($keyword !== '') {
            // % と _ は文字として探す。エスケープの文字は、MySQL でも SQLite（テスト）でも同じに動く ! にする
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keyword).'%';
            $query->where(fn ($q) => $q->whereRaw("code LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("description LIKE ? ESCAPE '!'", [$like]));
        }

        $karis = $query->get();
        // 警告は取込みの記録から計算する（K3）ので、読んだ後で絞る
        if ($request->query('warning') === '1') {
            $karis = $karis->filter(fn (Kari $kari) => KariWarnings::of($kari) !== [])->values();
        }

        return KariResource::collection($karis)->additional([
            'meta' => ['next_code' => $this->nextCode($project)],
        ]);
    }

    /**
     * 6-2 仮置きの詳細。メンバーでなければ 403
     */
    public function show(Request $request, Kari $kari): KariDetailResource
    {
        // B1（#20）でメンバーか確かめる Policy ができたら、Gate::authorize('view', $kari->project) に替える
        Gate::allowIf(fn (User $user) => $kari->project->hasMember($user));

        return new KariDetailResource(KariDetails::loadInto($kari));
    }

    /**
     * 6-3 理由とほかの候補を直す。送った項目だけ変える（番号と説明はコードの目印から読む物なので、ここでは直せない）
     */
    public function update(UpdateKariRequest $request, Kari $kari): KariDetailResource
    {
        $kari->fill($request->validated())->save();

        return new KariDetailResource(KariDetails::loadInto($kari));
    }

    /**
     * 6-4 修正済みにする（answered → fixed）・取り消す（fixed → answered）。ほかの移り方は 409
     */
    public function updateStatus(UpdateKariStatusRequest $request, Kari $kari): KariDetailResource
    {
        $to = KariStatus::from($request->validated('status'));
        $note = $request->validated('note');
        /** @var User $user */
        $user = $request->user();

        DB::transaction(function () use ($kari, $to, $note, $user) {
            // 同時に押されても、今の状態を読み直してから決める（履歴が 2 行入らないように）
            $current = Kari::query()->lockForUpdate()->findOrFail($kari->getKey());
            $from = $to === KariStatus::Fixed ? KariStatus::Answered : KariStatus::Fixed;
            if ($current->status !== $from) {
                abort(409, $to === KariStatus::Fixed
                    ? '「回答済み・未修正」の仮置きだけ、修正済みにできます。'
                    : '「修正済み」の仮置きだけ、取り消せます。');
            }
            $current->changeStatus($to, KariStatusCause::Manual, $user, $note);
        });

        return new KariDetailResource(KariDetails::loadInto($kari->refresh()));
    }

    /**
     * 次に使える番号（6-1 の meta.next_code）。そのプロジェクトの番号の最大＋1。
     * まだ仮置きが無ければ Q-001。Q-999 まで使い切っていれば ""（番号はアプリが発行しない。2026-12-08 の決定）
     */
    private function nextCode(Project $project): string
    {
        $max = 0;
        foreach ($project->karis()->pluck('code') as $code) {
            if (preg_match(self::CODE_PATTERN, $code, $m) === 1) {
                $max = max($max, (int) $m[1]);
            }
        }

        return $max >= 999 ? '' : sprintf('Q-%03d', $max + 1);
    }
}

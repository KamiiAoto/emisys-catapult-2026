<?php

namespace App\Queries;

use App\Enums\ImportStatus;
use App\Models\Kari;
use App\Models\KariLocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 仮置きの一覧（6-1）と詳細（6-2）で返すものを、仮置きと一緒に読む。
 * 一覧（クエリ）と 1 件（読み込み済みのモデル）で、読み方を 1 か所にそろえるためのクラス（B2 の ProjectSummary と同じ形）。
 */
final class KariDetails
{
    /**
     * 一覧で使うもの
     *
     * @param  Builder<Kari>  $query
     * @return Builder<Kari>
     */
    public static function applyTo(Builder $query): Builder
    {
        return $query->with([
            'firstImport:id,created_at',
            'latestQuestion:id,kari_id,status',
            'locations' => self::succeededLocations(...),
            // 警告（KariWarnings）の計算に使う。同じプロジェクトの仮置きは、同じ取込みを 1 回だけ読む
            'project.latestSucceededImport',
        ]);
    }

    /**
     * 詳細で使うもの（一覧のものに、質問と履歴を足す）
     */
    public static function loadInto(Kari $kari): Kari
    {
        return $kari->load([
            'firstImport:id,created_at',
            'locations' => self::succeededLocations(...),
            'project.latestSucceededImport',
            // 新しい順。answered は回答が来たか（answer の行があるか）
            'questions' => fn ($q) => $q->withExists('answer')->latest()->latest('id'),
            'statusHistories' => fn ($q) => $q->with('changer:id,name')->latest()->latest('id'),
        ]);
    }

    /**
     * 「その仮置きが最後に見つかった取込みの記録」（6 章）。成功した取込みの記録のうち、
     * いちばん新しい取込みの分だけを返す。ふつうは 1 件で、同じ番号が 2 か所にあるとき（duplicate_code）だけ 2 件以上。
     *
     * @param  Collection<int, KariLocation>  $locations  成功した取込みの、この仮置きの記録すべて
     * @return Collection<int, KariLocation>
     */
    public static function lastSeen(Collection $locations): Collection
    {
        $lastImportId = $locations->max('import_id');

        return $locations->where('import_id', $lastImportId)->values();
    }

    /**
     * @param  HasMany<KariLocation, Kari>  $query
     */
    private static function succeededLocations($query): void
    {
        $query->whereHas('import', fn ($q) => $q->where('status', ImportStatus::Succeeded->value))
            ->orderBy('file_path')
            ->orderBy('line')
            ->orderBy('id');
    }
}

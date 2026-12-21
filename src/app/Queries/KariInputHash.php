<?php

namespace App\Queries;

use App\Enums\ImportStatus;
use App\Models\Kari;
use App\Models\KariLocation;
use Illuminate\Database\Eloquent\Collection;

/**
 * AI に渡す仮置きの情報の指紋（ai_requests.input_hash）。7-5 の ai_stale は、案を作ったときの指紋と今の指紋を比べる。
 *
 * 入れるのは 7-1 で AI に渡すもの（番号・説明・理由・ほかの候補・最後に見つかった場所のファイルと 1 行）。
 * 外へ送るのは説明と 1 行だけだが、理由とほかの候補を直したときも「古い」にする（docs/ai.md 2.3・4.2）。
 * 空は NULL でも "" でも同じに扱う（6-3 で空にしただけで古くならないように）。
 *
 * 決まりは仮。A1・A2 で正式に決まったら、ここだけ直す（docs/ai.md 7 章「input_hash の対象・正規化規則」）
 */
final class KariInputHash
{
    public static function of(Kari $kari): string
    {
        return self::from($kari, self::locations($kari));
    }

    /**
     * 指紋に入れる場所（成功した取込みのうち、最後に見つかった取込みの場所）を読む
     *
     * @return Collection<int, KariLocation>
     */
    public static function locations(Kari $kari): Collection
    {
        return KariDetails::lastSeen($kari->locations()
            ->whereHas('import', fn ($q) => $q->where('status', ImportStatus::Succeeded->value))
            ->orderBy('file_path')->orderBy('line')->orderBy('id')
            ->get());
    }

    /**
     * もう読んである場所（locations() の結果）から指紋を作る。AI に渡す 1 行と同じ読み取りから作るときに使う（KariInput）
     *
     * @param  Collection<int, KariLocation>  $locations
     */
    public static function from(Kari $kari, Collection $locations): string
    {
        $input = [
            'code' => $kari->code,
            'description' => $kari->description ?? '',
            'reason' => $kari->reason ?? '',
            'alternatives' => $kari->alternatives ?? '',
            'locations' => $locations
                ->map(fn (KariLocation $l) => ['file' => $l->file_path, 'snippet' => $l->snippet ?? ''])
                ->all(),
        ];

        return hash('sha256', (string) json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}

<?php

namespace App\Services;

use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Models\Import;
use App\Models\Kari;

/**
 * 回答の後に、コードが本当に直ったかを git の差分で判定する（X2 #44。docs/db.md §4 の 9）。
 *
 * 取込み（K2）のたびに、回答済み（answered）の仮置きだけを見て、次の 3 つがそろえば「修正済み」にする。
 * 1. 基準の取込み（回答した時より前の、最後に成功した取込み）にあった仮置きの行が、今回の取込みまでの差分で消された・書き換えられた
 * 2. 今回の取込みで、目印が消えた（目印だけ消えた・要確認ではない）
 * 3. 差分が分かった（GitHub に聞けた・そのファイルの中身の差分が返った）
 *
 * GitHub に聞くのは、DB のロックの外（fetch()。RunImport が反映の前に呼ぶ）。判定は、反映のトランザクションの中（ImportApplier）。
 */
class FixDetector
{
    /** 1 回の取込みで、GitHub に差分を聞く回数の上限（基準のコミットごとに 1 回）。取込みのジョブの時間切れ（300 秒）に収まるように絞る */
    public const MAX_COMPARES = 3;

    /** 自動で「修正済み」にしたときの履歴のメモ（docs/api.md 2 章） */
    public const NOTE = '以前の取り込みと比べて、この仮置きのコードの行が変わったか無くなっていて、目印も消えていたため、自動で「修正済み」にしました';

    public function __construct(private readonly GithubRepository $github) {}

    /**
     * 今回の取込みで目印が見つからなかった回答済みの仮置きについて、基準のコミットから今回のコミットまでの差分を GitHub に聞く。
     * - 目印が残っている仮置き（$markedCodes の番号）は、どのみち「修正済み」にしないので聞かない（上限の回数を使わない）
     * - 基準のコミットが同じなら 1 回だけ聞く。上限（MAX_COMPARES）を超えた分は、新しい基準から順に聞き、残りは聞かない
     * - 聞けなかった基準は入れない（その基準の仮置きは、判定しない）
     *
     * @param  list<string>  $markedCodes  今回の取込みで目印が見つかった番号（ImportApplier::read() の markers）
     * @return array<int, array<string, list<int>|null>> 基準の取込みの id => GithubRepository::compare() の形
     */
    public function fetch(Import $import, string $headSha, array $markedCodes = []): array
    {
        $bases = Kari::query()
            ->where('project_id', $import->project_id)
            ->where('status', KariStatus::Answered->value)
            ->whereNotIn('code', $markedCodes)
            ->get()
            ->map(fn (Kari $kari) => self::baseline($kari, $import))
            ->filter()
            ->unique('id')
            ->sortByDesc('id')
            ->groupBy('commit_sha')
            ->take(self::MAX_COMPARES);

        $token = $import->importer?->github_token;
        $changes = [];
        foreach ($bases as $sha => $sameCommit) {
            $diff = $this->github->compare($import->source, $token, (string) $sha, $headSha);
            if ($diff === null) {
                continue;
            }
            foreach ($sameCommit as $base) {
                $changes[$base->id] = $diff;
            }
        }

        return $changes;
    }

    /**
     * 基準の取込み：最後に回答済み（answered）になった時より前の、最後に成功した取込み（コミットが分かるもの）。
     * 「修正済み」を取り消したとき（fixed → answered）も、取り消した時を新しい基準の時にする
     * （そうしないと、次の取込みで、前と同じ差分でまた「修正済み」に戻ってしまう）
     */
    public static function baseline(Kari $kari, Import $current): ?Import
    {
        $answeredAt = $kari->statusHistories()
            ->where('to_status', KariStatus::Answered->value)
            ->orderByDesc('id')
            ->value('created_at');
        if ($answeredAt === null) {
            return null;
        }

        return Import::query()
            ->where('project_id', $kari->project_id)
            ->where('status', ImportStatus::Succeeded->value)
            ->whereKeyNot($current->id)
            ->whereNotNull('commit_sha')
            ->where('created_at', '<=', $answeredAt)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * 基準の取込みの目印の場所のどれかが、差分で消された・書き換えられたか。
     * 基準に目印が無い（回答の前に消えていた）とき、場所のファイルの差分が分からないときは false（自動では決めない）
     *
     * @param  array<string, list<int>|null>  $changes  GithubRepository::compare() の形
     */
    public static function isFixed(Kari $kari, Import $base, array $changes): bool
    {
        $locations = $kari->locations()
            ->where('import_id', $base->id)
            ->where('marker_present', true)
            ->get();
        if ($locations->isEmpty()) {
            return false;
        }

        $touched = false;
        foreach ($locations as $location) {
            if (! array_key_exists($location->file_path, $changes)) {
                continue;
            }
            $lines = $changes[$location->file_path];
            if ($lines === null) {
                return false;
            }
            $touched = $touched || in_array($location->line, $lines, true);
        }

        return $touched;
    }
}

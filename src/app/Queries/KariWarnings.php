<?php

namespace App\Queries;

use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * 仮置きの警告（docs/api.md 2 章「仮置きの警告」。K3 #31）を 1 か所で計算する。
 * 仮置き一覧・詳細の warnings（B3）と、プロジェクトの warning_count（B2）は、ここを呼ぶ。
 *
 * 警告は DB に保存せず、取込みの記録から計算する。元になる記録（kari_locations の marker_present・
 * imports.warnings の removal_unclear など）は K2（ImportApplier）が残す。
 *
 * - 「最新」：プロジェクトの、最後に成功した取込み
 * - 「前回」：最新より前で、この仮置きの kari_locations が最後に記録された取込み（docs/marker.md 6 章）
 * - 要確認が 1 つでもあれば、消えた・目印だけ消えた・中身が変わったは付けない（PR #54 の突き合わせの順）
 * - fixed（修正済み）の仮置きには付けない
 */
final class KariWarnings
{
    /** 返す順（docs/api.md 2 章の表の順） */
    public const ORDER = [
        'marker_removed',
        'marker_only_removed',
        'snippet_changed',
        'duplicate_code',
        'no_snippet',
        'invalid_format',
        'unreadable_file',
        'unsupported_file',
        'removal_unclear',
    ];

    /** 最新の取込みの警告（imports.warnings）に、この番号（code）付きで出ていれば要確認にするもの */
    private const NEEDS_CHECK_FROM_IMPORT = ['duplicate_code', 'no_snippet', 'invalid_format', 'removal_unclear'];

    /**
     * @return list<string>
     */
    public static function of(Kari $kari): array
    {
        if ($kari->status === KariStatus::Fixed) {
            return [];
        }

        $kari->loadMissing('project.latestSucceededImport');
        if (! $kari->relationLoaded('locations')) {
            $kari->load(['locations' => self::succeededLocations(...)]);
        }

        $latest = $kari->project->latestSucceededImport;
        if ($latest === null) {
            return [];
        }

        /** @var Collection<int, KariLocation> $rows */
        $rows = $kari->locations;
        $current = $rows->where('import_id', $latest->id);
        $previousImportId = $rows->where('import_id', '<', $latest->id)->max('import_id');
        $previous = $previousImportId === null ? collect() : $rows->where('import_id', $previousImportId);

        $present = $current->filter(fn (KariLocation $l) => $l->marker_present);

        $needsCheck = self::needsCheck($kari, $latest, $previous, $present->isNotEmpty());
        if ($needsCheck !== []) {
            return self::ordered($needsCheck);
        }

        // 目印なしの候補採用仮置きは、元々目印が無いため marker_only_removed / marker_removed を付けない
        if (($kari->source_type ?? Kari::SOURCE_MARKER) === Kari::SOURCE_CANDIDATE_ADOPTED) {
            return [];
        }

        // 目印だけ消えた（K2 が前と同じコードを近くに見つけ、marker_present = false で記録した）
        if ($current->contains(fn (KariLocation $l) => ! $l->marker_present)) {
            return ['marker_only_removed'];
        }

        if ($present->isEmpty()) {
            // 前に見つかったことがあるのに、最新に無い。
            // 一度も場所の記録が無い仮置き（警告にだけ出てきた番号）は、消えたとは言えないので付けない
            return $previous->isNotEmpty() ? ['marker_removed'] : [];
        }

        // 中身が変わった：最新の目印のすぐ下の 1 行（抜粋）のハッシュが、前回のどれとも違う。
        // 前回 2 か所（duplicate_code）で今回 1 か所に戻ったとき、残った方が前回のどちらかと同じなら変わっていない
        if ($previous->isNotEmpty() && array_diff(self::hashes($present), self::hashes($previous)) !== []) {
            return ['snippet_changed'];
        }

        return [];
    }

    /**
     * 警告が 1 つ以上ある仮置きの数（docs/api.md 5-1 の warning_count）
     */
    public static function countFor(Project $project): int
    {
        $project->loadMissing('latestSucceededImport');
        if ($project->latestSucceededImport === null) {
            return 0;
        }

        return $project->karis()
            ->where('status', '!=', KariStatus::Fixed->value)
            ->with(['locations' => self::succeededLocations(...)])
            ->get()
            ->each(fn (Kari $kari) => $kari->setRelation('project', $project))
            ->filter(fn (Kari $kari) => self::of($kari) !== [])
            ->count();
    }

    /**
     * 要確認の理由（2 つ以上あれば全部）
     *
     * @param  Collection<int, KariLocation>  $previous
     * @return list<string>
     */
    private static function needsCheck(Kari $kari, Import $latest, Collection $previous, bool $hasMarker): array
    {
        /** @var list<array{type?: string, code?: string, file?: string}> $warnings */
        $warnings = $latest->warnings ?? [];

        $types = [];
        $unreadable = [];
        foreach ($warnings as $w) {
            $type = $w['type'] ?? null;
            if ($type === 'unreadable_file') {
                $unreadable[] = (string) ($w['file'] ?? '');
            } elseif ($type === 'unsupported_file') {
                // 読める場所に目印があれば、説明の .html などに同じ番号が出てくるだけかもしれないので付けない
                if (! $hasMarker && ($w['code'] ?? null) === $kari->code) {
                    $types[] = $type;
                }
            } elseif (($w['code'] ?? null) === $kari->code && in_array($type, self::NEEDS_CHECK_FROM_IMPORT, true)) {
                $types[] = (string) $type;
            }
        }

        // 前回の場所のファイルが、最新の取込みで読めなかった（/ で終わる file は、そのフォルダの下がすべて当たる）
        if ($previous->contains(fn (KariLocation $l) => self::isUnreadable($l->file_path, $unreadable))) {
            $types[] = 'unreadable_file';
        }

        return array_values(array_unique($types));
    }

    /**
     * @param  list<string>  $unreadable
     */
    private static function isUnreadable(string $path, array $unreadable): bool
    {
        foreach ($unreadable as $u) {
            if ($u === $path || (str_ends_with($u, '/') && str_starts_with($path, $u))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, KariLocation>  $locations
     * @return list<string>
     */
    private static function hashes(Collection $locations): array
    {
        return $locations->pluck('snippet_hash')->sort()->values()->all();
    }

    /**
     * @param  list<string>  $types
     * @return list<string>
     */
    private static function ordered(array $types): array
    {
        return array_values(array_filter(self::ORDER, fn ($t) => in_array($t, $types, true)));
    }

    /**
     * 成功した取込みの記録だけ（KariDetails と同じ）
     *
     * @param  HasMany<KariLocation, Kari>  $query
     */
    private static function succeededLocations($query): void
    {
        $query->whereHas('import', fn ($q) => $q->where('status', ImportStatus::Succeeded->value));
    }
}

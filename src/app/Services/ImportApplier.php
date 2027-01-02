<?php

namespace App\Services;

use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Support\ImportManifest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 読み取り（K1）の結果を DB に反映する（K2 #30。docs/db.md §4・docs/marker.md 6 章）。
 *
 * - 取込みごとに kari_locations を足す（前回の行は書き換えない）
 * - DB にない番号は仮置きを作る
 * - 目印が見つからない仮置きは、前回の場所の近くで前と同じコードを探し、「目印だけ消えた」（marker_present = false）か
 *   「判断できない」（imports.warnings に removal_unclear）かを決める。要確認の仮置きは探さない
 *
 * 警告（消えた・中身が変わった など）の判定そのものは K3（KariWarnings）。ここでは、その元になる記録だけを残す。
 * 目印ごと消えた回答済みの仮置きは、git の差分で行が書き換えられていれば「修正済み」にする（X2。FixDetector）。
 */
class ImportApplier
{
    /** 目印が消えたとき、前回の行の前後何行で同じコードを探すか（docs/marker.md 6 章） */
    public const SEARCH_RADIUS = 10;

    /**
     * 「要確認」にする、番号つきの読み取りの警告（docs/db.md §4 の 4-2）。
     * 読める場所に目印が無い番号にだけ使うので、unsupported_file も入れてよい（目印が残っているのに「修正済み」にしない）
     */
    private const NEEDS_CHECK_TYPES = ['duplicate_code', 'no_snippet', 'invalid_format', 'unsupported_file'];

    /** 番号つきで出ていたら、まだ DB にない番号でも仮置きを作る警告（docs/db.md §4 の 3） */
    private const CREATES_KARI_TYPES = ['no_snippet', 'invalid_format', 'duplicate_code'];

    /** 前回の場所を読み直すときの、ファイルの大きさの上限（K1 と同じ） */
    private const MAX_FILE_BYTES = 1024 * 1024;

    /**
     * DB の TEXT の列（kari_locations.snippet・description、karis.description）に入る大きさ（バイト）。
     * MySQL の TEXT は 65,535 バイトまでで、超えると取込み全体が失敗する（SQLite は止めないので、テストでは出ない）
     */
    public const MAX_TEXT_BYTES = 65_535;

    /** kari_locations.file_path（VARCHAR(1024)）に入る文字数 */
    public const MAX_PATH_CHARS = 1024;

    public function __construct(private readonly MarkerScanner $scanner) {}

    /**
     * $root のフォルダを読み取り、$import に反映して succeeded にする。
     * $import は processing のまま渡す。commit_sha など、読み方で決まる項目は呼ぶ側が先に入れておく
     *
     * @param  array<int, array<string, list<int>|null>>  $changes  基準の取込みからの git の差分（FixDetector::fetch()）。
     *                                                              空なら、回答済みの仮置きを「修正済み」にする判定（X2）をしない
     */
    public function apply(Import $import, string $root, array $changes = []): void
    {
        $this->applyRead($import, $root, $this->read($root), $changes);
    }

    /**
     * 読み取り（K1）と、ファイルの指紋。DB は触らないので、トランザクションの外で呼ぶ。
     * RunImport は、これで今回の目印の番号を先に知ってから、GitHub に差分を聞く（FixDetector::fetch()）
     *
     * @return array{
     *     result: array{
     *         markers: list<array{code: string, file: string, line: int, snippet: string, snippet_hash: string, description: string}>,
     *         warnings: list<array{type: string, file: string, line: int, code?: string}>
     *     },
     *     manifest: string
     * }
     */
    public function read(string $root): array
    {
        return ['result' => $this->scanner->scan($root), 'manifest' => ImportManifest::of($root)];
    }

    /**
     * read() の結果を $import に反映する（apply() の後半）
     *
     * @param  array{
     *     result: array{
     *         markers: list<array{code: string, file: string, line: int, snippet: string, snippet_hash: string, description: string}>,
     *         warnings: list<array{type: string, file: string, line: int, code?: string}>
     *     },
     *     manifest: string
     * }  $read
     * @param  array<int, array<string, list<int>|null>>  $changes  apply() と同じ
     */
    public function applyRead(Import $import, string $root, array $read, array $changes = []): void
    {
        $result = $read['result'];
        $manifest = $read['manifest'];

        DB::transaction(function () use ($import, $root, $result, $manifest, $changes) {
            // 時間切れで failed にされた取込みは、反映しない（キューで長く待ったジョブが、あとから動いたとき）。
            // 行をロックしておくので、反映している間に failed にされることもない（RunImport::markFailed）
            $locked = Import::query()->lockForUpdate()->find($import->id);
            if ($locked === null || $locked->status !== ImportStatus::Processing) {
                return;
            }

            $warnings = $result['warnings'];
            $markersByCode = collect($result['markers'])->groupBy('code');
            $warningsByCode = collect($warnings)->filter(fn (array $w) => isset($w['code']))->groupBy('code');

            /** @var Collection<string, Kari> $karis */
            $karis = Kari::query()->where('project_id', $import->project_id)->lockForUpdate()->get()->keyBy('code');

            // 1. 新しい番号は仮置きを作る（目印のある番号と、要確認の警告にだけ出てくる番号）
            $newCodes = $markersByCode->keys()
                ->merge($warningsByCode->filter(fn (Collection $ws) => $ws->contains(fn ($w) => in_array($w['type'], self::CREATES_KARI_TYPES, true)))->keys())
                ->unique()
                ->reject(fn ($code) => $karis->has($code))
                ->sort()
                ->values();
            foreach ($newCodes as $code) {
                $karis[$code] = $this->createKari($import, (string) $code, $markersByCode->get($code)?->first()['description'] ?? null);
            }

            // 2. 目印のある場所は、判定に関係なく marker_present = true で記録する。説明は最新で上書き
            foreach ($markersByCode as $code => $markers) {
                $kari = $karis[$code];
                foreach ($markers as $m) {
                    $kari->locations()->create([
                        'import_id' => $import->id,
                        'file_path' => self::fitPath($m['file']),
                        'line' => $m['line'],
                        'snippet' => self::fitText($m['snippet']),
                        'snippet_hash' => $m['snippet_hash'],
                        'description' => self::fitText($m['description']),
                        'marker_present' => true,
                    ]);
                }
                $kari->update(['description' => self::fitText($markers->first()['description'])]);
            }

            // 3. 目印が見つからなかった仮置き：前回の場所の近くで、前と同じコードを探す
            $unreadable = collect($warnings)->where('type', 'unreadable_file')->pluck('file')->all();
            /** @var list<Kari> $markerGone 目印ごと消えた仮置き（要確認でも、目印だけ消えたでもない） */
            $markerGone = [];
            foreach ($karis as $code => $kari) {
                if ($kari->source_type === Kari::SOURCE_CANDIDATE_ADOPTED
                    || $markersByCode->has($code)
                    || $newCodes->contains($code)) {
                    continue;
                }
                $previous = $this->previousLocations($kari, $import);
                if ($previous->isEmpty()) {
                    continue;
                }
                // 要確認（読み取り不能・番号つきの警告）なら、消えた・目印だけ消えたを決めない
                if ($previous->contains(fn (KariLocation $l) => $this->isUnreadable($l->file_path, $unreadable))) {
                    continue;
                }
                if (($warningsByCode->get($code) ?? collect())->contains(fn ($w) => in_array($w['type'], self::NEEDS_CHECK_TYPES, true))) {
                    continue;
                }

                $found = $this->findSameCode($root, $previous);
                if (count($found) === 1) {
                    $hit = $found[0];
                    $kari->locations()->create([
                        'import_id' => $import->id,
                        'file_path' => $hit['file'],
                        'line' => $hit['line'],
                        'snippet' => self::fitText($hit['snippet']),
                        'snippet_hash' => $hit['snippet_hash'],
                        'description' => $hit['description'],
                        'marker_present' => false,
                    ]);
                } elseif (count($found) >= 2) {
                    $first = $previous->first();
                    $warnings[] = ['type' => 'removal_unclear', 'code' => (string) $code, 'file' => $first->file_path, 'line' => $first->line];
                } else {
                    // 0 か所：目印ごと消えた。行は作らない
                    $markerGone[] = $kari;
                }
            }

            // 4. 目印ごと消えた回答済みの仮置きは、基準の取込みからの差分で行が書き換えられていれば「修正済み」にする（X2 #44）
            foreach ($markerGone as $kari) {
                if ($kari->status !== KariStatus::Answered) {
                    continue;
                }
                $base = FixDetector::baseline($kari, $import);
                if ($base !== null && isset($changes[$base->id]) && FixDetector::isFixed($kari, $base, $changes[$base->id])) {
                    $kari->changeStatus(KariStatus::Fixed, KariStatusCause::Import, note: FixDetector::NOTE, import: $import);
                }
            }

            // K1 と同じ並び（file の順・同じファイルの中は line の順）。usort は同じ値の順を変えない
            usort($warnings, fn (array $a, array $b) => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);

            $import->fill([
                'status' => ImportStatus::Succeeded,
                'warnings' => $warnings,
                'manifest_sha256' => $manifest,
                'error_message' => null,
            ])->save();
        });
    }

    /**
     * TEXT の列に入るように、UTF-8 の文字の途中で切らずに切り詰める。
     * snippet_hash は K1 が全文から作った物をそのまま使うので、前回との突き合わせには影響しない
     */
    public static function fitText(string $text): string
    {
        return strlen($text) <= self::MAX_TEXT_BYTES ? $text : mb_strcut($text, 0, self::MAX_TEXT_BYTES, 'UTF-8');
    }

    /**
     * file_path の列に入るように切り詰める。切り詰めたパスのファイルは無いので、次の取込みで「目印だけ消えた」を探せない（まれなので限界とする）
     */
    public static function fitPath(string $path): string
    {
        return mb_strlen($path, 'UTF-8') <= self::MAX_PATH_CHARS ? $path : mb_substr($path, 0, self::MAX_PATH_CHARS, 'UTF-8');
    }

    private function createKari(Import $import, string $code, ?string $description): Kari
    {
        $kari = Kari::create([
            'project_id' => $import->project_id,
            'code' => $code,
            'description' => $description === null ? null : self::fitText($description),
            'status' => KariStatus::Unasked,
            'first_import_id' => $import->id,
        ]);
        // 取込みで作った（docs/api.md 2 章。前の状態は無い）
        $kari->statusHistories()->create([
            'from_status' => null,
            'to_status' => KariStatus::Unasked,
            'cause' => KariStatusCause::Import,
            'import_id' => $import->id,
        ]);

        return $kari;
    }

    /**
     * 前回＝この仮置きの kari_locations が最後に記録された、成功した取込みの行（docs/marker.md 6 章）。
     * 前回 2 か所以上に記録されていた番号（duplicate_code）は、その全部の近くを探す（docs/db.md §4 の 5）
     *
     * @return Collection<int, KariLocation>
     */
    private function previousLocations(Kari $kari, Import $current): Collection
    {
        $locations = $kari->locations()
            ->where('import_id', '!=', $current->id)
            ->whereHas('import', fn ($q) => $q->where('status', ImportStatus::Succeeded))
            ->get();
        $lastImportId = $locations->max('import_id');

        return $locations->where('import_id', $lastImportId)->sortBy('id')->values();
    }

    /**
     * @param  list<string>  $unreadable  unreadable_file の file。/ で終わるものはフォルダ（その下がすべて当たる）
     */
    private function isUnreadable(string $path, array $unreadable): bool
    {
        foreach ($unreadable as $u) {
            if ($u === $path || (str_ends_with($u, '/') && str_starts_with($path, $u))) {
                return true;
            }
        }

        return false;
    }

    /**
     * 前回と同じファイルの、前回の行の前後 SEARCH_RADIUS 行で、前回の snippet_hash と同じ行を探す。
     * 同じ行を 2 回数えない（前回の場所が 2 つあり、探す範囲が重なるとき）
     *
     * @param  Collection<int, KariLocation>  $previous
     * @return list<array{file: string, line: int, snippet: string, snippet_hash: string, description: string|null}>
     */
    private function findSameCode(string $root, Collection $previous): array
    {
        $found = [];
        foreach ($previous as $prev) {
            $lines = $this->readLines($root, $prev->file_path);
            if ($lines === null) {
                continue;
            }
            $from = max(1, $prev->line - self::SEARCH_RADIUS);
            $to = min(count($lines), $prev->line + self::SEARCH_RADIUS);
            for ($n = $from; $n <= $to; $n++) {
                $snippet = trim($lines[$n - 1]);
                if ($snippet === '' || hash('sha256', $snippet) !== $prev->snippet_hash) {
                    continue;
                }
                $found["{$prev->file_path}:{$n}"] = [
                    'file' => $prev->file_path,
                    'line' => $n,
                    'snippet' => $snippet,
                    'snippet_hash' => $prev->snippet_hash,
                    'description' => $prev->description,
                ];
            }
        }

        return array_values($found);
    }

    /**
     * @return list<string>|null 読めない・無い・大きすぎるときは null（そのファイルでは見つからなかったことにする）
     */
    private function readLines(string $root, string $path): ?array
    {
        // DB の file_path は K1 が出した相対パス。念のため、フォルダの外を指すものは読まない
        if ($path === '' || str_starts_with($path, '/') || in_array('..', explode('/', $path), true)) {
            return null;
        }
        $full = "{$root}/{$path}";
        if (! is_file($full) || is_link($full) || filesize($full) > self::MAX_FILE_BYTES) {
            return null;
        }
        $content = @file_get_contents($full);
        if ($content === false) {
            return null;
        }
        // 行の分け方は K1 と同じ（\n で分け、\r は trim で取れる）。K1 は BOM を外して読む
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        return explode("\n", $content);
    }
}

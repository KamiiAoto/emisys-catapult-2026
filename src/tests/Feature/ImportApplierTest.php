<?php

namespace Tests\Feature;

use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Jobs\RunImport;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use App\Services\ImportApplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * K2 #30：読み取りの結果を DB に反映する（docs/db.md §4・docs/marker.md 6 章）
 */
class ImportApplierTest extends TestCase
{
    use RefreshDatabase;

    private const SAMPLE = 'samples/reservation-app';

    private Project $project;

    /** @var list<string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = Project::factory()->create();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            File::deleteDirectory($dir);
        }
        parent::tearDown();
    }

    #[Test]
    public function 初めての取込みで_仮置きを作り_場所を記録する(): void
    {
        $import = $this->importFrom(base_path(self::SAMPLE.'/marked'));

        $this->assertSame(ImportStatus::Succeeded, $import->status);
        $this->assertSame(64, strlen((string) $import->manifest_sha256));
        $expected = json_decode((string) file_get_contents(base_path(self::SAMPLE.'/expected/marked.json')), true);
        $this->assertSame($expected['warnings'], $import->warnings);

        $this->assertSame(10, Kari::count());
        $this->assertSame(10, $import->firstKaris()->count());
        $q001 = Kari::where('code', 'Q-001')->firstOrFail();
        $this->assertSame(KariStatus::Unasked, $q001->status);
        $this->assertNotSame('', (string) $q001->description);
        // 取込みで作った履歴（前の状態は無い）
        $this->assertSame([[null, 'unasked', 'import']], $q001->statusHistories->map(
            fn ($h) => [$h->from_status?->value, $h->to_status->value, $h->cause->value])->all());

        $this->assertSame(10, $import->kariLocations()->where('marker_present', true)->count());
        $location = $q001->locations()->firstOrFail();
        $this->assertSame('app/ReservationRules.php', $location->file_path);
        $this->assertSame(13, $location->line);
    }

    #[Test]
    public function 二回目の取込みは_新しい取込みの行として場所が増え_前の行は変えない(): void
    {
        $first = $this->importFrom(base_path(self::SAMPLE.'/marked'));
        $firstRows = KariLocation::orderBy('id')->get()->toArray();

        $second = $this->importFrom(base_path(self::SAMPLE.'/marked'));

        $this->assertSame(10, Kari::count());
        $this->assertSame(0, $second->firstKaris()->count());
        $this->assertSame(10, $first->kariLocations()->count());
        $this->assertSame(10, $second->kariLocations()->where('marker_present', true)->count());
        $this->assertSame(20, KariLocation::count());
        $this->assertSame($firstRows, KariLocation::where('import_id', $first->id)->orderBy('id')->get()->toArray());
        // 中身が同じなら、ファイル一覧の指紋も同じ
        $this->assertSame($first->manifest_sha256, $second->manifest_sha256);
    }

    #[Test]
    public function 目印だけ消した版では_前と同じ場所を_marker_present_false_で記録する(): void
    {
        $this->importFrom(base_path(self::SAMPLE.'/marked'));
        $second = $this->importFrom(base_path(self::SAMPLE.'/unmarked'));

        $rows = $second->kariLocations()->with('kari')->get();
        $this->assertSame(10, $rows->count());
        $this->assertTrue($rows->every(fn (KariLocation $l) => $l->marker_present === false));
        // 目印の行が消えたぶん、行番号は 1 つ上がる（Q-001 は 13 行目 → 12 行目）
        $q001 = $rows->firstOrFail(fn (KariLocation $l) => $l->kari->code === 'Q-001');
        $this->assertSame(['app/ReservationRules.php', 12], [$q001->file_path, $q001->line]);
        $this->assertSame([], $second->warnings);
    }

    #[Test]
    public function 目印だけ消えた状態が続けば_次の取込みでも_marker_present_false_で記録する(): void
    {
        $this->importFrom(base_path(self::SAMPLE.'/marked'));
        $this->importFrom(base_path(self::SAMPLE.'/unmarked'));
        $third = $this->importFrom(base_path(self::SAMPLE.'/unmarked'));

        $this->assertSame(10, $third->kariLocations()->where('marker_present', false)->count());
    }

    #[Test]
    public function 回答前のリファクタリングで_コードも変わった目印は記録しない(): void
    {
        $this->importFrom(base_path(self::SAMPLE.'/marked'));
        $second = $this->importFrom(base_path(self::SAMPLE.'/refactored'));

        $codes = fn (bool $present) => $second->kariLocations()->where('marker_present', $present)
            ->join('karis', 'karis.id', '=', 'kari_locations.kari_id')->orderBy('code')->pluck('code')->all();
        // Q-001・Q-004：目印ごと消えた（コードも変わったので、目印だけ消えたではない）
        $this->assertSame(['Q-002', 'Q-003', 'Q-005', 'Q-006', 'Q-007', 'Q-008', 'Q-009', 'Q-010'], $codes(true));
        $this->assertSame([], $codes(false));

        // Q-006：目印は残ったが、すぐ下の行が変わった
        $q006 = Kari::where('code', 'Q-006')->firstOrFail()->locations()->orderBy('id')->get();
        $this->assertNotSame($q006[0]->snippet_hash, $q006[1]->snippet_hash);
    }

    #[Test]
    public function 読まない種類のファイルの目印は_警告だけ残して仮置きを作らない(): void
    {
        $import = $this->importFrom($this->tree(['public/a.html' => "<!-- KARI(Q-001): 説明 -->\n<p>x</p>\n"]));

        $this->assertSame([['type' => 'unsupported_file', 'code' => 'Q-001', 'file' => 'public/a.html', 'line' => 1]], $import->warnings);
        $this->assertSame(0, Kari::count());
    }

    #[Test]
    public function 前の場所の近くに同じコードが2か所あれば_記録せず_removal_unclear_を足す(): void
    {
        $this->importFrom($this->tree(['app/a.php' => "<?php\n// KARI(Q-001): 仮\nreturn false;\n"]));
        $second = $this->importFrom($this->tree(['app/a.php' => "<?php\nreturn false;\nfoo();\nreturn false;\n"]));

        $this->assertSame(0, $second->kariLocations()->count());
        $this->assertSame([['type' => 'removal_unclear', 'code' => 'Q-001', 'file' => 'app/a.php', 'line' => 3]], $second->warnings);
    }

    #[Test]
    public function 前の場所から10行より離れた同じコードは_目印だけ消えたにしない(): void
    {
        $this->importFrom($this->tree(['app/a.php' => "<?php\n// KARI(Q-001): 仮\nreturn 1;\n"]));
        // 前回は 3 行目。11 行先（14 行目）は探さない
        $second = $this->importFrom($this->tree(['app/a.php' => "<?php\n".str_repeat("x();\n", 12)."return 1;\n"]));

        $this->assertSame(0, $second->kariLocations()->count());
        $this->assertSame([], $second->warnings);
    }

    #[Test]
    public function 前の場所からちょうど10行先の同じコードは_目印だけ消えたにする(): void
    {
        $this->importFrom($this->tree(['app/a.php' => "<?php\n// KARI(Q-001): 仮\nreturn 1;\n"]));
        // 前回は 3 行目。10 行先（13 行目）までは探す
        $second = $this->importFrom($this->tree(['app/a.php' => "<?php\n".str_repeat("x();\n", 11)."return 1;\n"]));

        $this->assertSame([[13, false]], $second->kariLocations()->get()->map(fn ($l) => [$l->line, $l->marker_present])->all());
    }

    #[Test]
    public function 番号つきの警告がある仮置きは_要確認なので_前のコードを探さない(): void
    {
        $this->importFrom($this->tree(['app/a.php' => "<?php\n// KARI(Q-001): 仮\nreturn 1;\n"]));
        // 目印の下にコードがない（no_snippet）。前のコード（return 1;）は近くに残っている
        $second = $this->importFrom($this->tree(['app/a.php' => "<?php\nreturn 1;\n// KARI(Q-001): 仮\n"]));

        $this->assertSame(0, $second->kariLocations()->count());
        $this->assertSame(['no_snippet'], array_column($second->warnings ?? [], 'type'));
    }

    #[Test]
    public function 前の場所のファイルが読めなければ_要確認なので_前のコードを探さない(): void
    {
        $this->importFrom($this->tree(['app/a.php' => "<?php\n// KARI(Q-001): 仮\nreturn 1;\n"]));
        // 1 MB を超えるファイルは読み取りで unreadable_file になる
        $second = $this->importFrom($this->tree(['app/a.php' => "<?php\nreturn 1;\n".str_repeat('/'.str_repeat('x', 99)."\n", 11000)]));

        $this->assertSame(0, $second->kariLocations()->count());
        $this->assertSame([['type' => 'unreadable_file', 'file' => 'app/a.php', 'line' => 0]], $second->warnings);
    }

    #[Test]
    public function 警告にしか出てこない新しい番号も_仮置きを作る_場所の行は作らない(): void
    {
        $import = $this->importFrom($this->tree(['app/a.php' => "<?php\n// KARI(Q-002): 下にコードがない\n"]));

        $kari = Kari::where('code', 'Q-002')->firstOrFail();
        $this->assertSame($import->id, $kari->first_import_id);
        $this->assertSame(0, $kari->locations()->count());
        $this->assertSame(1, $kari->statusHistories()->where('cause', KariStatusCause::Import)->count());
    }

    #[Test]
    public function 同じ番号が2か所なら_両方を記録する(): void
    {
        $import = $this->importFrom($this->tree(['app/a.php' => "<?php\n// KARI(Q-001): 1\nf();\n// KARI(Q-001): 2\ng();\n"]));

        $this->assertSame(1, Kari::count());
        $this->assertSame([3, 5], $import->kariLocations()->orderBy('line')->pluck('line')->all());
        $this->assertSame(['duplicate_code'], array_column($import->warnings ?? [], 'type'));
    }

    #[Test]
    public function 仮置きの説明は_最新の目印の説明で上書きする(): void
    {
        $this->importFrom($this->tree(['app/a.php' => "<?php\n// KARI(Q-001): 古い説明\nf();\n"]));
        $this->importFrom($this->tree(['app/a.php' => "<?php\n// KARI(Q-001): 新しい説明\nf();\n"]));

        $this->assertSame('新しい説明', Kari::where('code', 'Q-001')->value('description'));
    }

    /**
     * MySQL の TEXT（65,535 バイト）に入らない長さの行（#113 のレビュー A）。SQLite は止めないので、長さで確かめる
     */
    #[Test]
    public function 目印の下の行と説明が長すぎれば_列に入るように切り詰め_ハッシュは全文のまま(): void
    {
        $longLine = 'INSERT INTO t VALUES ('.str_repeat("'x', ", 40_000).'1);';   // 約 200 KB
        $longDescription = str_repeat('あ', 30_000);                               // 90,000 バイト
        $this->importFrom($this->tree(['db/seed.sql' => "-- KARI(Q-007): {$longDescription}\n{$longLine}\n"]));

        $kari = Kari::where('code', 'Q-007')->firstOrFail();
        $location = $kari->locations()->sole();
        $this->assertLessThanOrEqual(ImportApplier::MAX_TEXT_BYTES, strlen($location->snippet));
        $this->assertStringStartsWith('INSERT INTO t VALUES (', $location->snippet);
        $this->assertSame(hash('sha256', $longLine), $location->snippet_hash);
        foreach ([(string) $location->description, (string) $kari->description] as $description) {
            $this->assertLessThanOrEqual(ImportApplier::MAX_TEXT_BYTES, strlen($description));
            // 文字の途中で切らない
            $this->assertTrue(mb_check_encoding($description, 'UTF-8'));
            $this->assertSame(intdiv(ImportApplier::MAX_TEXT_BYTES, 3), mb_strlen($description));
        }
    }

    #[Test]
    public function 長い行の目印だけ消えても_切り詰めた行で記録する(): void
    {
        $longLine = '$x = '.str_repeat('1 + ', 30_000).'1;';
        $this->importFrom($this->tree(['a.php' => "<?php\n// KARI(Q-001): 仮\n{$longLine}\n"]));
        $second = $this->importFrom($this->tree(['a.php' => "<?php\n{$longLine}\n"]));

        $row = $second->kariLocations()->sole();
        $this->assertFalse($row->marker_present);
        $this->assertLessThanOrEqual(ImportApplier::MAX_TEXT_BYTES, strlen($row->snippet));
        $this->assertSame(hash('sha256', $longLine), $row->snippet_hash);
    }

    #[Test]
    public function パスが長すぎれば_列に入るように切り詰める(): void
    {
        $this->assertSame('app/a.php', ImportApplier::fitPath('app/a.php'));
        $long = str_repeat('ディレクトリ/', 200).'a.php';
        $this->assertSame(ImportApplier::MAX_PATH_CHARS, mb_strlen(ImportApplier::fitPath($long)));
    }

    /**
     * 15 分たって failed にされた取込みのジョブが、あとから動いたとき（#113 のレビュー B）
     */
    #[Test]
    public function 反映の前に失敗にされた取込みは_何も書かず_失敗のまま(): void
    {
        $import = Import::factory()->for($this->project)->create([
            'status' => ImportStatus::Failed,
            'error_message' => '取り込みが時間内に終わりませんでした。',
            'warnings' => null,
            'manifest_sha256' => null,
        ]);

        app(ImportApplier::class)->apply($import, base_path(self::SAMPLE.'/marked'));

        $import->refresh();
        $this->assertSame(ImportStatus::Failed, $import->status);
        $this->assertSame('取り込みが時間内に終わりませんでした。', $import->error_message);
        $this->assertNull($import->manifest_sha256);
        $this->assertSame(0, Kari::count());
        $this->assertSame(0, KariLocation::count());
    }

    #[Test]
    public function 成功した取込みは_あとから失敗にしない(): void
    {
        $import = $this->importFrom(base_path(self::SAMPLE.'/marked'));

        $this->assertFalse(RunImport::markFailed($import, '取り込みが時間内に終わりませんでした。'));

        $this->assertSame(ImportStatus::Succeeded, $import->status);
        $this->assertNull($import->error_message);
        $this->assertNotNull($import->manifest_sha256);
    }

    #[Test]
    public function 失敗した取込みは_前回として使わない(): void
    {
        $this->importFrom($this->tree(['app/a.php' => "<?php\n// KARI(Q-001): 仮\nreturn 1;\n"]));
        // 失敗した取込みに残った行（ふつうは無いが、あっても前回にしない）
        $failed = Import::factory()->for($this->project)->create(['status' => ImportStatus::Failed]);
        Kari::firstOrFail()->locations()->create([
            'import_id' => $failed->id, 'file_path' => 'app/other.php', 'line' => 2,
            'snippet' => 'return 1;', 'snippet_hash' => hash('sha256', 'return 1;'), 'marker_present' => true,
        ]);

        $third = $this->importFrom($this->tree(['app/a.php' => "<?php\nreturn 1;\n"]));

        $row = $third->kariLocations()->sole();
        $this->assertSame(['app/a.php', 2, false], [$row->file_path, $row->line, $row->marker_present]);
    }

    private function importFrom(string $root): Import
    {
        $import = Import::factory()->for($this->project)->create([
            'status' => ImportStatus::Processing,
            'warnings' => null,
            'manifest_sha256' => null,
        ]);
        app(ImportApplier::class)->apply($import, $root);

        return $import->fresh() ?? $import;
    }

    /**
     * @param  array<string, string>  $files  相対パス => 中身
     */
    private function tree(array $files): string
    {
        $dir = sys_get_temp_dir().'/import-applier-test-'.Str::random(8);
        $this->tempDirs[] = $dir;
        foreach ($files as $path => $content) {
            File::ensureDirectoryExists(dirname("{$dir}/{$path}"));
            file_put_contents("{$dir}/{$path}", $content);
        }

        return $dir;
    }
}

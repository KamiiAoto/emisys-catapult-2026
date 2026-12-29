<?php

namespace Tests\Feature;

use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Models\Import;
use App\Models\Kari;
use App\Models\Project;
use App\Models\User;
use App\Queries\KariWarnings;
use App\Services\ImportApplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * K3 #31：仮置きの警告（docs/api.md 2 章「仮置きの警告」）。
 * 記録は K2（ImportApplier）で、サンプルの版や手で作ったフォルダを取り込んで作る
 */
class KariWarningsTest extends TestCase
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

    // ---- 3 種類の警告（先行研究のリスク①③） ----

    #[Test]
    public function 目印だけ消してコードはそのままなら_marker_only_removed(): void
    {
        $this->importFrom(base_path(self::SAMPLE.'/marked'));
        $this->importFrom(base_path(self::SAMPLE.'/unmarked'));

        foreach (Kari::all() as $kari) {
            $this->assertSame(['marker_only_removed'], $this->warnings($kari->code), $kari->code);
        }
    }

    #[Test]
    public function 回答前のリファクタリングで目印ごと消えたら_marker_removed_値が離れたら_snippet_changed(): void
    {
        $this->importFrom(base_path(self::SAMPLE.'/marked'));
        $this->importFrom(base_path(self::SAMPLE.'/refactored'));

        $this->assertSame(['marker_removed'], $this->warnings('Q-001'));
        $this->assertSame(['marker_removed'], $this->warnings('Q-004'));
        $this->assertSame(['snippet_changed'], $this->warnings('Q-006'));
        // 上に見出しが入って行番号がずれただけ：警告なし
        $this->assertSame([], $this->warnings('Q-002'));
        $this->assertSame([], $this->warnings('Q-005'));
    }

    #[Test]
    public function 回答のあと目印を消してコードを直したら_marker_removed(): void
    {
        $this->importFrom(base_path(self::SAMPLE.'/marked'));
        Kari::where('code', 'Q-001')->update(['status' => KariStatus::Answered]);
        $this->importFrom(base_path(self::SAMPLE.'/fixed'));

        // 回答済みで目印が消えた：画面は「修正済みにする」を勧める（docs/api.md 2 章）
        $this->assertSame(['marker_removed'], $this->warnings('Q-001'));
    }

    #[Test]
    public function 修正済みの仮置きには_警告を付けない(): void
    {
        $this->importFrom(base_path(self::SAMPLE.'/marked'));
        Kari::where('code', 'Q-001')->update(['status' => KariStatus::Fixed]);
        $this->importFrom(base_path(self::SAMPLE.'/fixed'));

        $this->assertSame([], $this->warnings('Q-001'));
    }

    #[Test]
    public function 変わっていなければ_警告なし(): void
    {
        $this->importFrom(base_path(self::SAMPLE.'/marked'));
        $this->importFrom(base_path(self::SAMPLE.'/marked'));

        foreach (Kari::all() as $kari) {
            $this->assertSame([], $this->warnings($kari->code), $kari->code);
        }
    }

    #[Test]
    public function 初めての取込みでは_要確認のほかは付けない(): void
    {
        $this->importFrom(base_path(self::SAMPLE.'/marked'));

        $this->assertSame([], $this->warnings('Q-001'));
    }

    #[Test]
    public function 取込みがまだ無ければ_警告なし(): void
    {
        $import = Import::factory()->for($this->project)->create(['status' => ImportStatus::Failed]);
        Kari::factory()->for($this->project)->create(['code' => 'Q-001', 'first_import_id' => $import->id]);

        $this->assertSame([], $this->warnings('Q-001'));
    }

    // ---- 要確認 ----

    #[Test]
    public function 同じ番号が2か所なら_duplicate_code_だけ(): void
    {
        $this->importFrom($this->tree(['a.php' => "<?php\n// KARI(Q-001): 仮\nf();\n"]));
        // 1 か所は前と同じでも、要確認を先にする
        $this->importFrom($this->tree(['a.php' => "<?php\n// KARI(Q-001): 仮\nf();\n// KARI(Q-001): 2\ng();\n"]));

        $this->assertSame(['duplicate_code'], $this->warnings('Q-001'));
    }

    #[Test]
    public function 目印の下にコードがなければ_no_snippet(): void
    {
        $this->importFrom($this->tree(['a.php' => "<?php\n// KARI(Q-001): 仮\nf();\n"]));
        $this->importFrom($this->tree(['a.php' => "<?php\nf();\n// KARI(Q-001): 仮\n"]));

        $this->assertSame(['no_snippet'], $this->warnings('Q-001'));
    }

    #[Test]
    public function 番号が読める書式違いなら_invalid_format_番号が読めなければ付けない(): void
    {
        $this->importFrom($this->tree(['a.php' => "<?php\n// KARI(Q-001): 仮\nf();\n// KARI(Q-002): 仮\ng();\n"]));
        $this->importFrom($this->tree(['a.php' => "<?php\n// KARI(Q-001) 仮\nf();\n// KARI(Q-2): 仮\ng();\n"]));

        $this->assertSame(['invalid_format'], $this->warnings('Q-001'));
        // Q-002 は番号が読めないので、目印ごと消えたに見える（コードが残っていれば目印だけ消えた）
        $this->assertSame(['marker_only_removed'], $this->warnings('Q-002'));
    }

    #[Test]
    public function 目印が読まない種類のファイルにしか無ければ_unsupported_file(): void
    {
        $this->importFrom($this->tree(['a.js' => "// KARI(Q-001): 仮\nf();\n// KARI(Q-002): 仮\ng();\n"]));
        $this->importFrom($this->tree([
            // Q-002 は、コードだけ元の場所に残っていても「目印だけ消えた」にしない
            'a.js' => "g();\n",
            'a.html' => "<script>\n// KARI(Q-001): 仮\nf();\n// KARI(Q-002): 仮\ng();\n</script>\n",
        ]));

        $this->assertSame(['unsupported_file'], $this->warnings('Q-001'));
        $this->assertSame(['unsupported_file'], $this->warnings('Q-002'));
    }

    #[Test]
    public function 読める場所に目印があれば_読まない種類のファイルに同じ番号があっても警告しない(): void
    {
        $files = ['a.js' => "// KARI(Q-001): 仮\nf();\n", 'manual.html' => "<p>KARI(Q-001) の説明</p>\n"];
        $this->importFrom($this->tree($files));
        $this->importFrom($this->tree($files));

        $this->assertSame([], $this->warnings('Q-001'));
    }

    #[Test]
    public function 前回の場所のファイルが読めなければ_unreadable_file(): void
    {
        $this->importFrom($this->tree(['app/a.php' => "<?php\n// KARI(Q-001): 仮\nf();\n"]));
        $this->importFrom($this->tree(['app/a.php' => "<?php\n".str_repeat('/'.str_repeat('x', 99)."\n", 11000)]));

        $this->assertSame(['unreadable_file'], $this->warnings('Q-001'));
    }

    #[Test]
    public function 前回の場所のフォルダが読めなければ_その下のファイルも_unreadable_file(): void
    {
        $this->importFrom($this->tree(['app/a.php' => "<?php\n// KARI(Q-001): 仮\nf();\n"]));
        $import = $this->importFrom($this->tree(['b.php' => "<?php\n"]));
        // 読めないフォルダは「パス/」で出る（K1）。テストでは読めないフォルダを作れないので、記録を書き換える
        $import->update(['warnings' => [['type' => 'unreadable_file', 'file' => 'app/', 'line' => 0]]]);

        $this->assertSame(['unreadable_file'], $this->warnings('Q-001'));
    }

    #[Test]
    public function 目印だけ消えたか判断できなければ_removal_unclear(): void
    {
        $this->importFrom($this->tree(['a.php' => "<?php\n// KARI(Q-001): 仮\nreturn false;\n"]));
        $this->importFrom($this->tree(['a.php' => "<?php\nreturn false;\nf();\nreturn false;\n"]));

        $this->assertSame(['removal_unclear'], $this->warnings('Q-001'));
    }

    #[Test]
    public function 要確認の理由が2つ以上なら_全部付ける(): void
    {
        $this->importFrom($this->tree(['app/a.php' => "<?php\n// KARI(Q-001): 仮\nf();\n"]));
        $this->importFrom($this->tree([
            'app/a.php' => "<?php\n".str_repeat('/'.str_repeat('x', 99)."\n", 11000),
            'b.php' => "<?php\n// KARI(Q-001) 書式違い\ng();\n",
        ]));

        $this->assertSame(['invalid_format', 'unreadable_file'], $this->warnings('Q-001'));
    }

    #[Test]
    public function 要確認が消えて目印が戻れば_警告なし(): void
    {
        $this->importFrom($this->tree(['a.php' => "<?php\n// KARI(Q-001): 仮\nf();\n"]));
        $this->importFrom($this->tree(['a.php' => "<?php\n// KARI(Q-001): 仮\nf();\n// KARI(Q-001): 2\ng();\n"]));
        $this->importFrom($this->tree(['a.php' => "<?php\n// KARI(Q-001): 仮\nf();\n"]));

        // 残った 1 か所は、前回の 2 か所のうち 1 つと同じ：中身は変わっていない
        $this->assertSame([], $this->warnings('Q-001'));
    }

    #[Test]
    public function 前回2か所で今回1か所が_どちらとも違えば_snippet_changed(): void
    {
        $this->importFrom($this->tree(['a.php' => "<?php\n// KARI(Q-001): 仮\nf();\n// KARI(Q-001): 2\ng();\n"]));
        $this->importFrom($this->tree(['a.php' => "<?php\n// KARI(Q-001): 仮\nh();\n"]));

        $this->assertSame(['snippet_changed'], $this->warnings('Q-001'));
    }

    // ---- プロジェクトの warning_count ----

    #[Test]
    public function 警告のある仮置きの数を数える_修正済みは数えない(): void
    {
        $this->importFrom(base_path(self::SAMPLE.'/marked'));
        Kari::where('code', 'Q-001')->update(['status' => KariStatus::Fixed]);
        $this->importFrom(base_path(self::SAMPLE.'/refactored'));

        // Q-004（目印ごと消えた）と Q-006（中身が変わった）。Q-001 は修正済み
        $this->assertSame(2, KariWarnings::countFor($this->project->fresh() ?? $this->project));
    }

    #[Test]
    public function 一覧と詳細の_api_でも_同じ警告を返す(): void
    {
        $me = User::factory()->create();
        $this->project->members()->attach($me);
        $this->importFrom(base_path(self::SAMPLE.'/marked'));
        $this->importFrom(base_path(self::SAMPLE.'/refactored'));
        $this->actingAs($me);

        $list = $this->getJson("/api/projects/{$this->project->id}/karis?warning=1")->assertOk();
        $this->assertSame(['Q-001', 'Q-004', 'Q-006'], $list->json('data.*.code'));
        $this->assertSame([['marker_removed'], ['marker_removed'], ['snippet_changed']], $list->json('data.*.warnings'));

        $q006 = Kari::where('code', 'Q-006')->firstOrFail();
        $this->getJson("/api/karis/{$q006->id}")->assertOk()->assertJsonPath('data.warnings', ['snippet_changed']);
        $this->getJson("/api/projects/{$this->project->id}")->assertOk()->assertJsonPath('data.warning_count', 3);
        $this->getJson('/api/projects')->assertOk()->assertJsonPath('data.0.warning_count', 3);
    }

    /**
     * @return list<string>
     */
    private function warnings(string $code): array
    {
        return KariWarnings::of(Kari::where('project_id', $this->project->id)->where('code', $code)->firstOrFail());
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
        $dir = sys_get_temp_dir().'/kari-warnings-test-'.Str::random(8);
        $this->tempDirs[] = $dir;
        foreach ($files as $path => $content) {
            File::ensureDirectoryExists(dirname("{$dir}/{$path}"));
            file_put_contents("{$dir}/{$path}", $content);
        }

        return $dir;
    }
}

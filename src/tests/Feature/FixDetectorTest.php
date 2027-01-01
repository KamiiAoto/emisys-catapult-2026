<?php

namespace Tests\Feature;

use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Models\Import;
use App\Models\Kari;
use App\Models\Project;
use App\Models\User;
use App\Queries\KariWarnings;
use App\Services\FixDetector;
use App\Services\GithubRepository;
use App\Services\ImportApplier;
use App\Support\UnifiedDiff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\MakesComparePatches;
use Tests\TestCase;

/**
 * X2 #44：回答の後に、git の差分で仮置きの行が書き換えられ、目印も消えていれば「修正済み」にする（docs/db.md §4 の 9）。
 * GitHub に聞く所（FixDetector::fetch）は飛ばし、差分は 2 つのフォルダから作って ImportApplier に渡す
 */
class FixDetectorTest extends TestCase
{
    use MakesComparePatches;
    use RefreshDatabase;

    private const SAMPLE = 'samples/reservation-app';

    /** fetch()・compare() に渡す、今回のコミット */
    private const HEAD = 'ffffffffffffffffffffffffffffffffffffffff';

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
    public function 回答済みの仮置きは_直した版の取込みで_修正済みになる(): void
    {
        $base = $this->importFrom($this->sample('marked'));
        $this->answer(...$this->allCodes());

        $this->importFrom($this->sample('fixed'), [$base->id => $this->changes($this->sample('marked'), $this->sample('fixed'))]);

        foreach (Kari::orderBy('code')->get() as $kari) {
            $this->assertSame(KariStatus::Fixed, $kari->status, $kari->code);
            $last = $kari->statusHistories()->orderByDesc('id')->firstOrFail();
            $this->assertSame(
                ['answered', 'fixed', 'import', null, FixDetector::NOTE],
                [$last->from_status?->value, $last->to_status->value, $last->cause->value, $last->changed_by, $last->note],
                $kari->code,
            );
            // 修正済みには警告を付けない（K3）
            $this->assertSame([], KariWarnings::of($kari->fresh() ?? $kari));
        }
    }

    #[Test]
    public function 取込みの結果に_その回に修正済みになった仮置きの数を返す(): void
    {
        $user = User::factory()->create();
        $this->project->members()->attach($user);
        $this->actingAs($user);
        // ほかのプロジェクトで、同じ時に修正済みになった物は数えない
        $other = Kari::factory()->create(['status' => KariStatus::Answered]);

        $first = $this->importFrom($this->sample('marked'));
        $this->answer('Q-001', 'Q-002', 'Q-003');
        // 開発者が自分で「修正済み」にした物は、取込みの数に入れない
        $this->kari('Q-003')->changeStatus(KariStatus::Fixed, KariStatusCause::Manual, $user);
        $other->changeStatus(KariStatus::Fixed, KariStatusCause::Import);
        $second = $this->importFrom($this->sample('fixed'), [$first->id => $this->changes($this->sample('marked'), $this->sample('fixed'))]);
        $this->travel(1)->minutes();
        // 後で取り消しても、その回の数は変えない
        $this->kari('Q-001')->changeStatus(KariStatus::Answered, KariStatusCause::Manual, $user);
        $third = $this->importFrom($this->sample('fixed'));

        $this->getJson("/api/imports/{$second->id}")->assertOk()->assertJsonPath('data.fixed_kari_count', 2);
        $this->getJson("/api/projects/{$this->project->id}/imports")
            ->assertOk()
            ->assertJsonPath('data.*.id', [$third->id, $second->id, $first->id])
            ->assertJsonPath('data.*.fixed_kari_count', [0, 2, 0]);
    }

    #[Test]
    public function 同じ秒に重なった取込みでも_それぞれの回の修正済みの数を返す(): void
    {
        $user = User::factory()->create();
        $this->project->members()->attach($user);
        $this->actingAs($user);

        $first = $this->importFrom($this->sample('marked'));
        $this->answer('Q-001', 'Q-002', 'Q-003');
        $this->freezeSecond();
        $second = $this->importFrom($this->sample('fixed'), [$first->id => $this->changes($this->sample('marked'), $this->sample('fixed'))]);
        $third = $this->importFrom($this->sample('fixed'));
        $fourth = $this->importFrom($this->sample('fixed'));
        $this->kari('Q-004')->changeStatus(KariStatus::Fixed, KariStatusCause::Import, import: $fourth);
        $this->assertEquals($second->created_at, $fourth->updated_at);

        $this->getJson("/api/projects/{$this->project->id}/imports")
            ->assertOk()
            ->assertJsonPath('data.*.id', [$fourth->id, $third->id, $second->id, $first->id])
            ->assertJsonPath('data.*.fixed_kari_count', [1, 0, 3, 0]);
        $this->getJson("/api/imports/{$third->id}")->assertOk()->assertJsonPath('data.fixed_kari_count', 0);
    }

    #[Test]
    public function 取込みで作った時と_修正済みになった時の履歴に_その取込みを残す(): void
    {
        $first = $this->importFrom($this->sample('marked'));
        $this->answer('Q-001');
        $second = $this->importFrom($this->sample('fixed'), [$first->id => $this->changes($this->sample('marked'), $this->sample('fixed'))]);

        // 取込みで作った → 回答（取込みではないので空） → 取込みで修正済み
        $this->assertSame([$first->id, null, $second->id], $this->kari('Q-001')->statusHistories()->orderBy('id')->pluck('import_id')->all());
    }

    #[Test]
    public function 回答していない仮置きは_直した版でも_状態を変えない(): void
    {
        $base = $this->importFrom($this->sample('marked'));
        $this->answer('Q-001');
        Kari::where('code', 'Q-002')->firstOrFail()->changeStatus(KariStatus::Asked, KariStatusCause::QuestionSent);

        $this->importFrom($this->sample('fixed'), [$base->id => $this->changes($this->sample('marked'), $this->sample('fixed'))]);

        $this->assertSame(KariStatus::Fixed, $this->kari('Q-001')->status);
        $this->assertSame(KariStatus::Asked, $this->kari('Q-002')->status);
        $this->assertSame(KariStatus::Unasked, $this->kari('Q-003')->status);
        // 回答していない仮置きは、今までどおり「目印が消えた」の警告で知らせる
        $this->assertSame(['marker_removed'], KariWarnings::of($this->kari('Q-002')));
    }

    #[Test]
    public function 目印だけ消した版では_修正済みにしない(): void
    {
        $base = $this->importFrom($this->sample('marked'));
        $this->answer(...$this->allCodes());

        $this->importFrom($this->sample('unmarked'), [$base->id => $this->changes($this->sample('marked'), $this->sample('unmarked'))]);

        $this->assertSame([KariStatus::Answered], Kari::pluck('status')->unique()->values()->all());
        $this->assertSame(['marker_only_removed'], KariWarnings::of($this->kari('Q-001')));
    }

    #[Test]
    public function 目印が残っていれば_行を書き換えても_修正済みにしない(): void
    {
        $before = $this->tree(['app/a.php' => "<?php\n// KARI(Q-001): 仮\nreturn 30;\n"]);
        $after = $this->tree(['app/a.php' => "<?php\n// KARI(Q-001): 仮\nreturn 15;\n"]);
        $base = $this->importFrom($before);
        $this->answer('Q-001');

        $this->importFrom($after, [$base->id => $this->changes($before, $after)]);

        $this->assertSame(KariStatus::Answered, $this->kari('Q-001')->status);
        $this->assertSame(['snippet_changed'], KariWarnings::of($this->kari('Q-001')));
    }

    #[Test]
    public function 目印ごと読まない種類のファイルへ動かしたら_修正済みにせず_要確認にする(): void
    {
        $before = $this->tree(['public/a.js' => "// KARI(Q-001): 仮\nconst n = 30;\n", 'public/a.html' => "<p>x</p>\n"]);
        $after = $this->tree(['public/a.js' => "\n", 'public/a.html' => "<p>x</p>\n<script>\n// KARI(Q-001): 仮\nconst n = 30;\n</script>\n"]);
        $base = $this->importFrom($before);
        $this->answer('Q-001');

        $this->importFrom($after, [$base->id => $this->changes($before, $after)]);

        $this->assertSame(KariStatus::Answered, $this->kari('Q-001')->status);
        $this->assertSame(['unsupported_file'], KariWarnings::of($this->kari('Q-001')));
    }

    #[Test]
    public function 仮置きの行をほかのファイルへ動かしても_前の場所では消えたので_修正済みになる_限界(): void
    {
        // 目印を消し、仮置きの行をほかのファイルへ動かした。差分では a.php の行が消えたので、書き換えと見分けられない（docs/db.md §4 の 9）
        $before = $this->tree(['app/a.php' => "<?php\n// KARI(Q-001): 仮\nreturn 30;\n", 'app/b.php' => "<?php\n"]);
        $after = $this->tree(['app/a.php' => "<?php\n", 'app/b.php' => "<?php\nreturn 30;\n"]);
        $base = $this->importFrom($before);
        $this->answer('Q-001');

        $this->importFrom($after, [$base->id => $this->changes($before, $after)]);

        $this->assertSame(KariStatus::Fixed, $this->kari('Q-001')->status);
    }

    #[Test]
    public function 差分が分からなければ_修正済みにしない(): void
    {
        $base = $this->importFrom($this->sample('marked'));
        $this->answer('Q-001', 'Q-008');
        $changes = $this->changes($this->sample('marked'), $this->sample('fixed'));
        // GitHub が schema.sql の中身の差分を返さなかった（大きい・バイナリなど）
        $changes['database/schema.sql'] = null;

        // 基準の差分そのものが無い（GitHub に聞けなかった）
        $this->importFrom($this->sample('fixed'));
        $this->assertSame(KariStatus::Answered, $this->kari('Q-001')->status);

        $this->importFrom($this->sample('fixed'), [$base->id => $changes]);
        $this->assertSame(KariStatus::Fixed, $this->kari('Q-001')->status);
        $this->assertSame(KariStatus::Answered, $this->kari('Q-008')->status);
    }

    #[Test]
    public function 基準は_回答した時より前の_最後に成功した取込み(): void
    {
        $old = $this->importFrom($this->sample('marked'));
        $this->travel(1)->minutes();
        $base = $this->importFrom($this->sample('marked'));
        // 失敗した取込みは基準にしない
        $this->travel(1)->minutes();
        Import::factory()->for($this->project)->create(['status' => ImportStatus::Failed, 'commit_sha' => str_repeat('f', 40)]);
        $this->travel(1)->minutes();
        $this->answer('Q-001');
        $this->travel(1)->minutes();
        $diff = $this->changes($this->sample('marked'), $this->sample('fixed'));

        $this->assertSame($base->id, FixDetector::baseline($this->kari('Q-001'), $this->probe())?->id);

        // 古い取込みからの差分しか無ければ、判定しない
        $this->importFrom($this->sample('fixed'), [$old->id => $diff]);
        $this->assertSame(KariStatus::Answered, $this->kari('Q-001')->status);

        $this->travel(1)->minutes();
        $this->importFrom($this->sample('fixed'), [$base->id => $diff]);
        $this->assertSame(KariStatus::Fixed, $this->kari('Q-001')->status);
    }

    #[Test]
    public function 修正済みを取り消したら_取り消した時の取込みを基準にし_同じ差分で戻さない(): void
    {
        $base = $this->importFrom($this->sample('marked'));
        $this->travel(1)->minutes();
        $this->answer('Q-001');
        $this->travel(1)->minutes();
        $diff = $this->changes($this->sample('marked'), $this->sample('fixed'));
        $fixed = $this->importFrom($this->sample('fixed'), [$base->id => $diff]);
        $this->assertSame(KariStatus::Fixed, $this->kari('Q-001')->status);

        // 開発者が「直っていなかった」と取り消した（6-4）
        $this->travel(1)->minutes();
        $this->kari('Q-001')->changeStatus(KariStatus::Answered, KariStatusCause::Manual);
        $this->travel(1)->minutes();

        // 基準は取り消す前の最後の取込み（直した版）。そこには目印が無いので、自動では決めない
        $this->importFrom($this->sample('fixed'), [$base->id => $diff, $fixed->id => []]);
        $this->assertSame(KariStatus::Answered, $this->kari('Q-001')->status);
        $this->assertSame($fixed->id, FixDetector::baseline($this->kari('Q-001'), $this->probe())?->id);
    }

    #[Test]
    public function 目印が残っている回答済みの仮置きの基準は_github_に聞かず_上限の回数を使わない(): void
    {
        // Q-001 を最初に回答し、Q-002〜Q-004 を、それぞれ別の取込みの後に回答する（基準が 4 つ・上限は 3 回）
        $first = $this->importFrom($this->sample('marked'));
        $this->answer('Q-001');
        foreach (['Q-002', 'Q-003', 'Q-004'] as $code) {
            $this->importFrom($this->sample('marked'));
            $this->answer($code);
        }
        $this->fakeCompare();

        // 今回、目印が見つからなかったのは Q-001 だけ
        $marked = array_values(array_diff($this->allCodes(), ['Q-001']));
        $changes = app(FixDetector::class)->fetch($this->probe(), self::HEAD, $marked);

        $this->assertSame([$first->id], array_keys($changes));
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/compare/'.$first->commit_sha.'...'.self::HEAD));
    }

    #[Test]
    public function 基準のコミットが同じ取込みは_github_に1回だけ聞く(): void
    {
        // 同じコミットを取り込み直すたびに、1 つずつ回答する
        $sha = str_repeat('a', 40);
        $bases = [];
        foreach (['Q-001', 'Q-002', 'Q-003'] as $code) {
            $bases[] = $this->importFrom($this->sample('marked'), [], $sha)->id;
            $this->answer($code);
        }
        $this->fakeCompare();

        $changes = app(FixDetector::class)->fetch($this->probe(), self::HEAD);

        Http::assertSentCount(1);
        $this->assertEqualsCanonicalizing($bases, array_keys($changes));
    }

    #[Test]
    public function compare_は_名前を変えたファイルだけ前の名前で返し_コピーしたファイルは入れない(): void
    {
        $base = str_repeat('a', 40);
        Http::fake(['*' => Http::response(['status' => 'ahead', 'merge_base_commit' => ['sha' => $base], 'files' => [
            ['filename' => 'app/New.php', 'previous_filename' => 'app/Old.php', 'status' => 'renamed', 'patch' => "@@ -3 +3 @@\n-a\n+b"],
            ['filename' => 'app/Copy.php', 'previous_filename' => 'app/Source.php', 'status' => 'copied', 'patch' => "@@ -5 +5 @@\n-a\n+b"],
            ['filename' => 'app/Same.php', 'status' => 'modified', 'patch' => "@@ -7 +7 @@\n-a\n+b"],
        ]])]);

        $changes = app(GithubRepository::class)->compare('https://github.com/example/app', null, $base, self::HEAD);

        $this->assertSame(['app/Old.php' => [3], 'app/Same.php' => [7]], $changes);
    }

    #[Test]
    public function compare_は_基準のコミットが分かれ目でない_diverged_なら_分からないにする(): void
    {
        // force push の後など。GitHub は、分かれ目（merge base）からの差分を返すので、基準からの差分にならない
        $base = str_repeat('a', 40);
        Http::fake(['*' => Http::response(['status' => 'diverged', 'merge_base_commit' => ['sha' => str_repeat('b', 40)], 'files' => [
            ['filename' => 'app/Same.php', 'status' => 'modified', 'patch' => "@@ -7 +7 @@\n-a\n+b"],
        ]])]);

        $this->assertNull(app(GithubRepository::class)->compare('https://github.com/example/app', null, $base, self::HEAD));
    }

    /** compare API の偽物：聞かれた基準のコミットを分かれ目にして、ファイルの無い差分を返す */
    private function fakeCompare(): void
    {
        Http::fake(function (HttpRequest $r) {
            preg_match('~/compare/([0-9a-f]{40})\.\.\.~', $r->url(), $m);

            return Http::response(['status' => 'ahead', 'merge_base_commit' => ['sha' => $m[1] ?? ''], 'files' => []]);
        });
    }

    /**
     * @param  array<int, array<string, list<int>|null>>  $changes
     */
    private function importFrom(string $root, array $changes = [], ?string $sha = null): Import
    {
        $import = Import::factory()->for($this->project)->create([
            'status' => ImportStatus::Processing,
            'commit_sha' => $sha ?? bin2hex(random_bytes(20)),
            'warnings' => null,
            'manifest_sha256' => null,
        ]);
        app(ImportApplier::class)->apply($import, $root, $changes);

        return $import->fresh() ?? $import;
    }

    private function answer(string ...$codes): void
    {
        foreach ($codes as $code) {
            $this->kari($code)->changeStatus(KariStatus::Answered, KariStatusCause::Answered);
        }
        // 回答と次の取込みを、同じ秒にしない（基準は「回答した時より前」の取込み）
        $this->travel(1)->minutes();
    }

    /** baseline() の 2 つ目に渡す、まだ反映していない取込み（成功していないので、基準にはならない） */
    private function probe(): Import
    {
        return Import::factory()->for($this->project)->create(['status' => ImportStatus::Processing, 'commit_sha' => null]);
    }

    private function kari(string $code): Kari
    {
        return Kari::where('code', $code)->firstOrFail();
    }

    /**
     * @return list<string>
     */
    private function allCodes(): array
    {
        return Kari::orderBy('code')->pluck('code')->all();
    }

    private function sample(string $version): string
    {
        return base_path(self::SAMPLE."/{$version}");
    }

    /**
     * GithubRepository::compare() と同じ形（前の版のパス => 消された・書き換えられた行）
     *
     * @return array<string, list<int>|null>
     */
    private function changes(string $from, string $to): array
    {
        $changes = [];
        foreach ($this->compareFiles($from, $to) as $file) {
            if ($file['status'] !== 'added') {
                $changes[$file['filename']] = $file['status'] === 'removed' ? null : UnifiedDiff::changedOldLines($file['patch']);
            }
        }

        return $changes;
    }

    /**
     * @param  array<string, string>  $files  相対パス => 中身
     */
    private function tree(array $files): string
    {
        $dir = sys_get_temp_dir().'/fix-detector-test-'.Str::random(8);
        $this->tempDirs[] = $dir;
        foreach ($files as $path => $content) {
            File::ensureDirectoryExists(dirname("{$dir}/{$path}"));
            file_put_contents("{$dir}/{$path}", $content);
        }

        return $dir;
    }
}

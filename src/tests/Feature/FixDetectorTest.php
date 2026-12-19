<?php

namespace Tests\Feature;

use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Models\Import;
use App\Models\Kari;
use App\Models\Project;
use App\Queries\KariWarnings;
use App\Services\FixDetector;
use App\Services\ImportApplier;
use App\Support\UnifiedDiff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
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

    /**
     * @param  array<int, array<string, list<int>|null>>  $changes
     */
    private function importFrom(string $root, array $changes = []): Import
    {
        $import = Import::factory()->for($this->project)->create([
            'status' => ImportStatus::Processing,
            'commit_sha' => bin2hex(random_bytes(20)),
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

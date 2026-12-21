<?php

namespace Tests\Feature\Api;

use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Models\Import;
use App\Models\Kari;
use App\Models\Project;
use App\Models\User;
use App\Services\GithubRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Concerns\MakesComparePatches;
use Tests\TestCase;
use ZipArchive;

/**
 * X2 #44：取込み（5-5）のジョブが、GitHub の compare API で差分を聞き、回答済みの仮置きを「修正済み」にする。
 * GitHub の返事は Http::fake で作る（テストのキューは sync なので、5-5 を呼ぶとジョブもその場で動く）
 */
class ImportFixDetectionTest extends TestCase
{
    use MakesComparePatches;
    use RefreshDatabase;

    private const REPO = 'https://github.com/example/reservation-app';

    private const SAMPLE = 'samples/reservation-app';

    /** 版ごとのコミット（偽の GitHub が既定のブランチの最新として返す） */
    private const SHAS = [
        'marked' => '1111111111111111111111111111111111111111',
        'unmarked' => '2222222222222222222222222222222222222222',
        'fixed' => '3333333333333333333333333333333333333333',
    ];

    /** 今の既定のブランチの版 */
    private string $version = 'marked';

    /** compare API の返事を差し替える（null なら、2 つの版のフォルダから作る） */
    private mixed $compareResponse = null;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $me = User::factory()->create(['github_token' => 'gho_token']);
        $this->project = Project::factory()->create(['repository_url' => self::REPO]);
        $this->project->members()->attach($me);
        $this->actingAs($me);
        Http::fake(fn (HttpRequest $r) => $this->github($r));
    }

    #[Test]
    public function 直した版を取り込むと_github_の差分で_回答済みの仮置きが修正済みになる(): void
    {
        $this->importVersion('marked');
        $this->answer('Q-001', 'Q-005');

        $import = $this->importVersion('fixed');

        $this->assertSame(ImportStatus::Succeeded, $import->status);
        $this->assertSame(KariStatus::Fixed, $this->kari('Q-001')->status);
        $this->assertSame(KariStatus::Fixed, $this->kari('Q-005')->status);
        $this->assertSame(KariStatus::Unasked, $this->kari('Q-002')->status);
        // 取り込む人のトークンで、基準のコミット（回答の前の取込み）から今のコミットまでを 1 回だけ聞く
        // 1 回目の取込みは 3 回（リポジトリ・最新のコミット・zip）、2 回目は 3 回と差分の 1 回
        Http::assertSentCount(3 + 3 + 1);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/compare/'.self::SHAS['marked'].'...'.self::SHAS['fixed'])
            && $r->hasHeader('Authorization', 'Bearer gho_token'));
        // 画面の履歴（6-2）にも、取込みで修正済みにしたことが出る
        $this->getJson('/api/karis/'.$this->kari('Q-001')->id)
            ->assertOk()
            ->assertJsonPath('data.status', 'fixed')
            ->assertJsonPath('data.history.0.cause', 'import')
            ->assertJsonPath('data.history.0.to_status', 'fixed');
    }

    #[Test]
    public function 目印だけ消した版では_修正済みにしない(): void
    {
        $this->importVersion('marked');
        $this->answer('Q-001');

        $this->importVersion('unmarked');

        $this->assertSame(KariStatus::Answered, $this->kari('Q-001')->status);
    }

    #[Test]
    public function 回答済みの仮置きが無ければ_github_に差分を聞かない(): void
    {
        $this->importVersion('marked');
        $this->importVersion('fixed');

        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/compare/'));
    }

    #[Test]
    public function 差分を読めなくても_取込みは成功し_修正済みにしない(): void
    {
        $this->importVersion('marked');
        $this->answer('Q-001');
        $this->compareResponse = Http::response(['message' => 'Server Error'], 500);

        $import = $this->importVersion('fixed');

        $this->assertSame(ImportStatus::Succeeded, $import->status);
        $this->assertSame(KariStatus::Answered, $this->kari('Q-001')->status);
    }

    #[Test]
    public function 差分のファイルが多すぎて切り詰められているかもしれなければ_修正済みにしない(): void
    {
        $this->importVersion('marked');
        $this->answer('Q-001');
        $files = $this->compareFiles($this->sample('marked'), $this->sample('fixed'));
        while (count($files) < GithubRepository::MAX_COMPARE_FILES) {
            $files[] = ['filename' => 'pad/'.count($files).'.txt', 'status' => 'added', 'patch' => '@@ -0,0 +1 @@'."\n+x"];
        }
        $this->compareResponse = Http::response(['status' => 'ahead', 'merge_base_commit' => ['sha' => self::SHAS['marked']], 'files' => $files]);

        $this->importVersion('fixed');

        $this->assertSame(KariStatus::Answered, $this->kari('Q-001')->status);
    }

    #[Test]
    public function 基準のコミットが今の履歴に無い_diverged_なら_修正済みにしない(): void
    {
        $this->importVersion('marked');
        $this->answer('Q-001');
        // force push で履歴を書き換えた後：GitHub は、分かれ目（merge base）からの差分を返す
        $this->compareResponse = Http::response([
            'status' => 'diverged',
            'merge_base_commit' => ['sha' => str_repeat('0', 40)],
            'files' => $this->compareFiles($this->sample('marked'), $this->sample('fixed')),
        ]);

        $import = $this->importVersion('fixed');

        $this->assertSame(ImportStatus::Succeeded, $import->status);
        $this->assertSame(KariStatus::Answered, $this->kari('Q-001')->status);
    }

    private function importVersion(string $version): Import
    {
        $this->version = $version;
        $id = $this->postJson("/api/projects/{$this->project->id}/imports")->assertStatus(202)->json('data.id');
        // 次の取込みや回答と、同じ秒にしない（基準は「回答した時より前」の取込み）
        $this->travel(1)->minutes();

        return Import::findOrFail($id);
    }

    private function answer(string ...$codes): void
    {
        foreach ($codes as $code) {
            $this->kari($code)->changeStatus(KariStatus::Answered, KariStatusCause::Answered);
        }
        $this->travel(1)->minutes();
    }

    private function kari(string $code): Kari
    {
        return Kari::where('code', $code)->firstOrFail();
    }

    private function sample(string $version): string
    {
        return base_path(self::SAMPLE."/{$version}");
    }

    private function github(HttpRequest $r): mixed
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        $repo = '/repos/example/reservation-app';
        $sha = self::SHAS[$this->version];

        if (preg_match('~\A'.$repo.'/compare/([0-9a-f]{40})\.\.\.([0-9a-f]{40})\z~', $path, $m) === 1) {
            if ($this->compareResponse !== null) {
                return $this->compareResponse;
            }
            $versions = array_flip(self::SHAS);

            return Http::response([
                'status' => 'ahead',
                'merge_base_commit' => ['sha' => $m[1]],
                'files' => $this->compareFiles($this->sample($versions[$m[1]]), $this->sample($versions[$m[2]])),
            ]);
        }

        return match ($path) {
            $repo => Http::response(['default_branch' => 'main']),
            "{$repo}/commits/main" => Http::response(['sha' => $sha]),
            "{$repo}/zipball/{$sha}" => Http::response($this->zipOf($this->version), 200, ['Content-Type' => 'application/zip']),
            default => Http::response(['message' => 'Not Found'], 404),
        };
    }

    /** GitHub の zipball と同じく、一番上に「持ち主-名前-コミット」のフォルダを 1 つ置いた zip */
    private function zipOf(string $version): string
    {
        $source = $this->sample($version);
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $zip->addFile($file->getPathname(), 'example-reservation-app-1111111/'.substr($file->getPathname(), strlen($source) + 1));
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }
}

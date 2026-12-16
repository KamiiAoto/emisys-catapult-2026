<?php

namespace Tests\Unit;

use App\Exceptions\ImportFailedException;
use App\Services\GithubRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * K2 #30：GitHub の URL の読み方と、zip の展開
 */
class GithubRepositoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/github-repository-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    /**
     * @return array<string, array{string, array{0: string, 1: string}|null}>
     */
    public static function urls(): array
    {
        return [
            'ふつう' => ['https://github.com/example/app', ['example', 'app']],
            '末尾の .git と /' => ['https://github.com/example/app.git/', ['example', 'app']],
            '名前に . と _' => ['https://github.com/my-org/my_app.v2', ['my-org', 'my_app.v2']],
            'http' => ['http://github.com/example/app', null],
            'ほかのサイト' => ['https://gitlab.com/example/app', null],
            '持ち主だけ' => ['https://github.com/example', null],
            'ブランチの URL' => ['https://github.com/example/app/tree/main', null],
            '..' => ['https://github.com/example/..', null],
            '.git だけ' => ['https://github.com/example/.git', null],
            'クエリ付き' => ['https://github.com/example/app?x=1', null],
        ];
    }

    /**
     * @param  array{0: string, 1: string}|null  $expected
     */
    #[Test]
    #[DataProvider('urls')]
    public function github_のリポジトリの_url_だけを読む(string $url, ?array $expected): void
    {
        $this->assertSame($expected, GithubRepository::parse($url));
    }

    #[Test]
    public function 一番上がフォルダ1つだけなら_その中を基準にする(): void
    {
        $zip = $this->zip(['owner-app-abc/app/a.php' => '<?php', 'owner-app-abc/README.md' => '#']);

        $root = (new GithubRepository)->extract($zip, "{$this->dir}/out");

        $this->assertSame("{$this->dir}/out/owner-app-abc", $root);
        $this->assertFileExists("{$root}/app/a.php");
    }

    #[Test]
    public function 一番上にファイルもあれば_展開した場所を基準にする(): void
    {
        $zip = $this->zip(['app/a.php' => '<?php', 'README.md' => '#']);

        $this->assertSame("{$this->dir}/out", (new GithubRepository)->extract($zip, "{$this->dir}/out"));
    }

    #[Test]
    public function フォルダの外を指す名前があれば_何も展開せずに失敗する(): void
    {
        $zip = $this->zip(['top/a.php' => '<?php', 'top/../../evil.php' => '<?php']);

        try {
            (new GithubRepository)->extract($zip, "{$this->dir}/out");
            $this->fail('失敗するはず');
        } catch (ImportFailedException) {
            $this->assertFileDoesNotExist("{$this->dir}/evil.php");
            $this->assertDirectoryDoesNotExist("{$this->dir}/out");
        }
    }

    #[Test]
    public function zip_でなければ失敗する(): void
    {
        file_put_contents("{$this->dir}/broken.zip", 'not a zip');

        $this->expectException(ImportFailedException::class);
        (new GithubRepository)->extract("{$this->dir}/broken.zip", "{$this->dir}/out");
    }

    /**
     * @param  array<string, string>  $files
     */
    private function zip(array $files): string
    {
        $path = "{$this->dir}/test.zip";
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }
}

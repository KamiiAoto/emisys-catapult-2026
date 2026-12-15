<?php

namespace Tests\Unit;

use App\Support\ImportManifest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * K2 #30・G1 #29：取り込んだファイル一覧の指紋（imports.manifest_sha256）
 */
class ImportManifestTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/import-manifest-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    #[Test]
    public function パスのバイト順に_パスと中身のハッシュをつないだ物の_ハッシュ(): void
    {
        $this->put(['b/x.php' => '<?php', 'B.md' => '#', 'a.txt' => "1\r\n"]);

        // バイト順なので、大文字の B が先・a.txt が b/ より先
        $expected = hash('sha256',
            "B.md\0".hash('sha256', '#')."\n".
            "a.txt\0".hash('sha256', "1\r\n")."\n".
            "b/x.php\0".hash('sha256', '<?php')."\n");

        $this->assertSame($expected, ImportManifest::of($this->dir));
        $this->assertSame($expected, ImportManifest::of($this->dir.'/'));
    }

    #[Test]
    public function 中身は元のバイト列のまま比べる(): void
    {
        $this->put(['a.php' => "<?php\n"]);
        $lf = ImportManifest::of($this->dir);

        $this->put(['a.php' => "<?php\r\n"]);
        $this->assertNotSame($lf, ImportManifest::of($this->dir));

        $this->put(['a.php' => "\xEF\xBB\xBF<?php\n"]);
        $this->assertNotSame($lf, ImportManifest::of($this->dir));
    }

    #[Test]
    public function 読まないフォルダとシンボリックリンクは_入れない(): void
    {
        $this->put(['app/a.php' => '<?php']);
        $base = ImportManifest::of($this->dir);

        $this->put([
            'vendor/x.php' => '1',
            'app/node_modules/y.js' => '2',
            '.git/HEAD' => '3',
            'storage/logs/z.log' => '4',
        ]);
        symlink($this->dir.'/app/a.php', $this->dir.'/link.php');

        $this->assertSame($base, ImportManifest::of($this->dir));
    }

    #[Test]
    public function ファイルが増えると変わる_空のフォルダは変えない(): void
    {
        $this->put(['a.php' => '<?php']);
        $base = ImportManifest::of($this->dir);

        mkdir($this->dir.'/empty');
        $this->assertSame($base, ImportManifest::of($this->dir));

        $this->put(['empty/b.php' => '']);
        $this->assertNotSame($base, ImportManifest::of($this->dir));
    }

    /**
     * @param  array<string, string>  $files
     */
    private function put(array $files): void
    {
        foreach ($files as $path => $content) {
            $full = "{$this->dir}/{$path}";
            if (! is_dir(dirname($full))) {
                mkdir(dirname($full), 0777, true);
            }
            file_put_contents($full, $content);
        }
    }
}

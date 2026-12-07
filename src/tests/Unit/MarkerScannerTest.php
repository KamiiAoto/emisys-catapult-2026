<?php

namespace Tests\Unit;

use App\Services\MarkerScanner;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 目印の読み取り（K1）。決まりは docs/marker.md。
 * 前半は C4 のサンプル、後半は一時フォルダに作った小さなファイルで、決まりを 1 つずつ確かめる。
 */
class MarkerScannerTest extends TestCase
{
    private string $samples;

    private ?string $tmp = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->samples = dirname(__DIR__, 2).'/samples/reservation-app';
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== null) {
            $this->removeDirectory($this->tmp);
        }
        parent::tearDown();
    }

    // ---- C4 のサンプル ----

    #[Test]
    public function 目印入り版を読むと_期待する出力と一致する(): void
    {
        $expected = json_decode((string) file_get_contents("{$this->samples}/expected/marked.json"), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame($expected, (new MarkerScanner)->scan("{$this->samples}/marked"));
    }

    #[Test]
    public function 目印だけ消した版と直した版では_何も拾わない(): void
    {
        foreach (['unmarked', 'fixed'] as $version) {
            $this->assertSame(['markers' => [], 'warnings' => []], (new MarkerScanner)->scan("{$this->samples}/{$version}"), $version);
        }
    }

    #[Test]
    public function リファクタリング版では_残った8個を拾い_q006の抜粋は変わっている(): void
    {
        $result = (new MarkerScanner)->scan("{$this->samples}/refactored");
        $byCode = array_column($result['markers'], null, 'code');
        ksort($byCode);

        $this->assertSame(['Q-002', 'Q-003', 'Q-005', 'Q-006', 'Q-007', 'Q-008', 'Q-009', 'Q-010'], array_keys($byCode));
        $this->assertSame('$yenPerHour = self::YEN_PER_HOUR;', $byCode['Q-006']['snippet']);
        $this->assertSame([], $result['warnings']);
    }

    // ---- 決まりを 1 つずつ ----

    #[Test]
    public function 空行を飛ばした次の行を_前後の空白を取って抜粋にする(): void
    {
        $result = $this->scanFiles([
            'a.php' => "<?php\n    // KARI(Q-001): 説明\n\n   \n        \$x = 30;   \n",
        ]);

        $this->assertSame([[
            'code' => 'Q-001',
            'file' => 'a.php',
            'line' => 5,
            'snippet' => '$x = 30;',
            'snippet_hash' => hash('sha256', '$x = 30;'),
            'description' => '説明',
        ]], $result['markers']);
    }

    #[Test]
    public function 説明は省略できる(): void
    {
        $result = $this->scanFiles(['a.js' => "// KARI(Q-001)\nconst x = 1;\n"]);

        $this->assertSame('', $result['markers'][0]['description']);
    }

    #[Test]
    public function 言語ごとのコメント記号で拾う(): void
    {
        $result = $this->scanFiles([
            'a.php' => "# KARI(Q-001): シャープ\n\$a = 1;\n",
            'b.sql' => "-- KARI(Q-002): SQL\nphone VARCHAR(20) NULL,\n",
            'c.blade.php' => "{{-- KARI(Q-003): Blade --}}\n<p>x</p>\n",
            'd.vue' => "  // KARI(Q-004): Vue\n  const y = 2;\n",
            'e.ts' => "// KARI(Q-005): TS\nlet z = 3;\n",
        ]);

        $this->assertSame(['Q-001', 'Q-002', 'Q-003', 'Q-004', 'Q-005'], array_column($result['markers'], 'code'));
        $this->assertSame('Blade', $result['markers'][2]['description']);
        $this->assertSame([], $result['warnings']);
    }

    #[Test]
    public function 改行が_crlf_でも抜粋に改行が入らない(): void
    {
        $result = $this->scanFiles(['a.php' => "// KARI(Q-001): 説明\r\n\$x = 30;\r\n"]);

        $this->assertSame('$x = 30;', $result['markers'][0]['snippet']);
        $this->assertSame('説明', $result['markers'][0]['description']);
    }

    #[Test]
    public function 表にない拡張子と_読まないフォルダは無視する(): void
    {
        $result = $this->scanFiles([
            'memo.txt' => "// KARI(Q-001): 読まない\nx\n",
            'vendor/lib.php' => "// KARI(Q-002): 読まない\nx\n",
            'node_modules/a/b.js' => "// KARI(Q-003): 読まない\nx\n",
            'app/sub/ok.php' => "// KARI(Q-004): 読む\n\$x = 1;\n",
        ]);

        $this->assertSame(['Q-004'], array_column($result['markers'], 'code'));
        $this->assertSame('app/sub/ok.php', $result['markers'][0]['file']);
    }

    #[Test]
    public function 書式に合わない目印は_invalid_format_で警告し拾わない(): void
    {
        $result = $this->scanFiles([
            'a.php' => implode("\n", [
                '// KARI(Q-1): 数字が 3 桁でない',
                '$a = 1;',
                '$b = 2; // KARI(Q-002): コードと同じ行',
                '// kari(Q-003): 小文字',
                '',
            ]),
        ]);

        $this->assertSame([], $result['markers']);
        $this->assertSame([
            ['type' => 'invalid_format', 'file' => 'a.php', 'line' => 1],
            ['type' => 'invalid_format', 'file' => 'a.php', 'line' => 3],
        ], $result['warnings']);
    }

    #[Test]
    public function 目印のあとにコードがなければ_no_snippet_で警告し拾わない(): void
    {
        $result = $this->scanFiles(['a.php' => "\$a = 1;\n// KARI(Q-001): 最後の行\n\n"]);

        $this->assertSame([], $result['markers']);
        $this->assertSame([['type' => 'no_snippet', 'code' => 'Q-001', 'file' => 'a.php', 'line' => 2]], $result['warnings']);
    }

    #[Test]
    public function 同じ_id_が2つあれば両方拾い_2つ目を_duplicate_code_で警告する(): void
    {
        $result = $this->scanFiles([
            'a.php' => "// KARI(Q-001): 1 つ目\n\$a = 1;\n",
            'b.php' => "\n// KARI(Q-001): 2 つ目\n\$b = 2;\n",
        ]);

        $this->assertSame(['a.php', 'b.php'], array_column($result['markers'], 'file'));
        $this->assertSame([['type' => 'duplicate_code', 'code' => 'Q-001', 'file' => 'b.php', 'line' => 2]], $result['warnings']);
    }

    #[Test]
    public function フォルダがなければ例外になる(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new MarkerScanner)->scan('/no/such/folder');
    }

    // ---- 手伝い ----

    /**
     * 一時フォルダにファイルを作って読み取る
     *
     * @param  array<string, string>  $files  相対パス => 中身
     * @return array<string, mixed>
     */
    private function scanFiles(array $files): array
    {
        $this->tmp = sys_get_temp_dir().'/kari-scan-'.bin2hex(random_bytes(6));
        foreach ($files as $path => $content) {
            $full = "{$this->tmp}/{$path}";
            if (! is_dir(dirname($full))) {
                mkdir(dirname($full), 0777, true);
            }
            file_put_contents($full, $content);
        }

        return (new MarkerScanner)->scan($this->tmp);
    }

    private function removeDirectory(string $dir): void
    {
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $name) {
            $path = "{$dir}/{$name}";
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}

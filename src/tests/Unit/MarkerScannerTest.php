<?php

namespace Tests\Unit;

use App\Services\MarkerScanner;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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
    public function 足した種類のファイルでも拾い_すぐ下の1行が場所になる(): void
    {
        $slash = ['jsx', 'mjs', 'cjs', 'tsx', 'java', 'kt', 'swift', 'dart', 'go', 'rs', 'cs', 'c', 'h', 'cpp', 'scss'];
        $hash = ['py', 'rb', 'sh', 'yml', 'yaml'];
        foreach ([...array_fill_keys($slash, '//'), ...array_fill_keys($hash, '#')] as $extension => $comment) {
            $result = $this->scanFiles(["a.{$extension}" => "{$comment} KARI(Q-001): 説明\n{$comment} 補足\n\nlimit = 30\n"]);
            $this->removeDirectory((string) $this->tmp);
            $this->tmp = null;

            $this->assertSame([[
                'code' => 'Q-001',
                'file' => "a.{$extension}",
                'line' => 4,
                'snippet' => 'limit = 30',
                'snippet_hash' => hash('sha256', 'limit = 30'),
                'description' => '説明',
            ]], $result['markers'], $extension);
            $this->assertSame([], $result['warnings'], $extension);
        }
    }

    #[Test]
    public function php_でなければ_シャープと角かっこで始まる行もコメントとして飛ばす(): void
    {
        $result = $this->scanFiles(['a.py' => "# KARI(Q-001): 説明\n#[メモ] 補足\nLIMIT = 30\n"]);

        $this->assertSame('LIMIT = 30', $result['markers'][0]['snippet']);
    }

    #[Test]
    public function 表にない種類のファイルの目印は_拾わずに_unsupported_file_で警告する(): void
    {
        $result = $this->scanFiles([
            'a.css' => "body {}\n/* KARI(Q-001): 色は仮 */\np { color: red; }\n",
            'b.html' => "<!-- KARI(Q-1): 番号が読めない -->\n<p>x</p>\n",
            'c.html' => "<p>KARI(仮置き) の説明</p>\n",
            'Dockerfile' => "# KARI(Q-002): 拡張子が無い\nFROM php\n",
            'ok.php' => "// KARI(Q-003): 読む\n\$x = 1;\n",
        ]);

        $this->assertSame(['Q-003'], array_column($result['markers'], 'code'));
        $this->assertSame([
            ['type' => 'unsupported_file', 'code' => 'Q-002', 'file' => 'Dockerfile', 'line' => 1],
            ['type' => 'unsupported_file', 'code' => 'Q-001', 'file' => 'a.css', 'line' => 2],
            ['type' => 'unsupported_file', 'file' => 'b.html', 'line' => 1],
        ], $result['warnings']);
    }

    #[Test]
    public function 表にない種類のファイルの警告は_1つのファイルで同じ番号につき1回だけ(): void
    {
        $result = $this->scanFiles([
            // 目印だらけのファイル 1 つで、取込みのメモリを使い切らないように
            'a.log' => str_repeat("KARI(Q-001) KARI(Q-\n", 300)."KARI(Q-002)\n".str_repeat("KARI(Q-\n", 100),
            'b.log' => "KARI(Q-001)\n",
        ]);

        $this->assertSame([
            ['type' => 'unsupported_file', 'code' => 'Q-001', 'file' => 'a.log', 'line' => 1],
            ['type' => 'unsupported_file', 'code' => 'Q-002', 'file' => 'a.log', 'line' => 301],
            ['type' => 'unsupported_file', 'file' => 'a.log', 'line' => 302],
            ['type' => 'unsupported_file', 'code' => 'Q-001', 'file' => 'b.log', 'line' => 1],
        ], $result['warnings']);
    }

    #[Test]
    public function 表にない種類のファイルは_説明の文書や_読めない物では警告しない(): void
    {
        $result = $this->scanFiles([
            'README.md' => "// KARI(Q-001): 書き方の例\n",
            'data.json' => '{"a": "KARI(Q-002)"}',
            'big.html' => 'KARI(Q-003)'.str_repeat('x', 1024 * 1024),
            'image.png' => "\x89PNG\xFF\xFE\x00",
        ]);

        $this->assertSame(['markers' => [], 'warnings' => []], $result);
    }

    #[Test]
    public function 説明の文書と_読まないフォルダは無視する(): void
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
                '// KARI(Q-0123): 数字が 4 桁',
                '',
            ]),
            'b.vue' => "<!-- KARI(Q-004): まだ対応していない書き方 -->\n<p>x</p>\n",
        ]);

        $this->assertSame([], $result['markers']);
        $this->assertSame([
            ['type' => 'invalid_format', 'file' => 'a.php', 'line' => 1],
            ['type' => 'invalid_format', 'code' => 'Q-002', 'file' => 'a.php', 'line' => 3],
            ['type' => 'invalid_format', 'file' => 'a.php', 'line' => 4],
            ['type' => 'invalid_format', 'code' => 'Q-004', 'file' => 'b.vue', 'line' => 1],
        ], $result['warnings']);
    }

    #[Test]
    public function kari_q_を含まない行は_目印とも警告とも扱わない(): void
    {
        $result = $this->scanFiles([
            'a.php' => implode("\n", [
                '// kari(Q-001): 小文字',
                '// KARI(仮置き) の目印を読むクラス',
                "\$pattern = '/KARI\\(Q-\\d{3}\\)/';",
                '',
            ]),
        ]);

        $this->assertSame(['markers' => [], 'warnings' => []], $result);
    }

    #[Test]
    public function 目印を重ねて書くと_どれも同じコード行を指す(): void
    {
        $result = $this->scanFiles([
            'a.php' => implode("\n", [
                '<?php',
                '// KARI(Q-001): 上限の値は仮',
                '// KARI(Q-002): 単位も仮',
                '',
                'public const X = 10;',
                '',
            ]),
        ]);

        $this->assertSame(['Q-001', 'Q-002'], array_column($result['markers'], 'code'));
        $this->assertSame([5, 5], array_column($result['markers'], 'line'));
        $this->assertSame(['public const X = 10;', 'public const X = 10;'], array_column($result['markers'], 'snippet'));
        $this->assertSame([], $result['warnings']);
    }

    #[Test]
    public function 目印がたくさん続いても_すぐに読め_どれも同じコード行を指す(): void
    {
        // #77 のレビュー：前は目印ごとに次のコード行を探し直したので、8000 行で約 4 秒かかった
        $count = 8000;
        $lines = ['<?php'];
        for ($n = 0; $n < $count; $n++) {
            $lines[] = sprintf('// KARI(Q-%03d): 説明 %d', $n % 999 + 1, $n);
            if ($n % 100 === 0) {
                $lines[] = '';
                $lines[] = '// 補足のコメント';
            }
        }
        $lines[] = 'public const X = 10;';
        $lines[] = '// KARI(Q-001): 最後はコードが無い';

        $started = microtime(true);
        $result = $this->scanFiles(['a.php' => implode("\n", $lines)."\n"]);
        $elapsed = microtime(true) - $started;

        $this->assertLessThan(2.0, $elapsed, "8000 個の目印に {$elapsed} 秒かかった");
        $this->assertCount($count, $result['markers']);
        $codeLine = count($lines) - 1;
        $this->assertSame([$codeLine], array_values(array_unique(array_column($result['markers'], 'line'))));
        // 並びは目印の順のまま
        $this->assertSame(['説明 0', '説明 1', '説明 7999'], [
            $result['markers'][0]['description'], $result['markers'][1]['description'], $result['markers'][$count - 1]['description'],
        ]);
        // 同じ番号の 2 つ目以降は duplicate_code、最後の目印は no_snippet（行の順）
        $this->assertSame($count - 999, count(array_filter($result['warnings'], fn (array $w) => $w['type'] === 'duplicate_code')));
        $this->assertSame(['type' => 'no_snippet', 'code' => 'Q-001', 'file' => 'a.php', 'line' => count($lines)], end($result['warnings']));
    }

    #[Test]
    public function 間に説明のコメントがあれば_飛ばしてコード行を指す(): void
    {
        $result = $this->scanFiles([
            'a.php' => "// KARI(Q-001): 説明\n// 補足のコメント\n    # シャープの補足\n\$x = 30;\n",
            'b.sql' => "-- KARI(Q-002): SQL\n-- 補足\nphone VARCHAR(20) NULL,\n",
            'c.blade.php' => "{{-- KARI(Q-003): Blade --}}\n{{-- 補足 --}}\n<p>x</p>\n",
        ]);

        $this->assertSame([
            ['Q-001', 4, '$x = 30;'],
            ['Q-002', 3, 'phone VARCHAR(20) NULL,'],
            ['Q-003', 3, '<p>x</p>'],
        ], array_map(fn (array $m) => [$m['code'], $m['line'], $m['snippet']], $result['markers']));
    }

    #[Test]
    public function php_のアトリビュートはコメントでなくコード行として指す(): void
    {
        $result = $this->scanFiles(['a.php' => "// KARI(Q-001): 説明\n#[Deprecated]\npublic function f() {}\n"]);

        $this->assertSame('#[Deprecated]', $result['markers'][0]['snippet']);
        $this->assertSame(2, $result['markers'][0]['line']);
    }

    #[Test]
    public function 目印のあとにコードがなければ_no_snippet_で警告し拾わない(): void
    {
        $result = $this->scanFiles([
            'a.php' => "\$a = 1;\n// KARI(Q-001): 最後の行\n\n",
            'b.php' => "\$a = 1;\n// KARI(Q-002): あとはコメントだけ\n// 補足\n// KARI(Q-003): 重ねた目印\n",
        ]);

        $this->assertSame([], $result['markers']);
        $this->assertSame([
            ['type' => 'no_snippet', 'code' => 'Q-001', 'file' => 'a.php', 'line' => 2],
            ['type' => 'no_snippet', 'code' => 'Q-002', 'file' => 'b.php', 'line' => 2],
            ['type' => 'no_snippet', 'code' => 'Q-003', 'file' => 'b.php', 'line' => 4],
        ], $result['warnings']);
    }

    #[Test]
    public function utf_8_として正しくないファイルは_unreadable_file_で警告し_ほかは読み続ける(): void
    {
        $result = $this->scanFiles([
            'a.php' => "// KARI(Q-001): 読める\n\$a = 1;\n",
            'b.php' => "// KARI(Q-002): Shift_JIS \x82\xa0\n\$b = 2;\n",
        ]);

        $this->assertSame(['Q-001'], array_column($result['markers'], 'code'));
        $this->assertSame([['type' => 'unreadable_file', 'file' => 'b.php', 'line' => 0]], $result['warnings']);
    }

    #[Test]
    public function 権限がなくて読めないファイルは_unreadable_file_で警告する(): void
    {
        $this->scanFiles(['a.php' => "// KARI(Q-001): 説明\n\$a = 1;\n"]);
        chmod("{$this->tmp}/a.php", 0000);
        if (is_readable("{$this->tmp}/a.php")) {
            chmod("{$this->tmp}/a.php", 0644);
            $this->markTestSkipped('root で動かしているので、権限を外しても読めてしまう');
        }

        $result = (new MarkerScanner)->scan($this->tmp);
        chmod("{$this->tmp}/a.php", 0644);

        $this->assertSame(['markers' => [], 'warnings' => [['type' => 'unreadable_file', 'file' => 'a.php', 'line' => 0]]], $result);
    }

    #[Test]
    public function unreadable_file_もほかの警告とファイルの順に並ぶ(): void
    {
        $result = $this->scanFiles([
            'a.php' => "// KARI(Q-1)\n\$a = 1;\n",
            'b.php' => "\xff",
            'c.php' => "// KARI(Q-2)\n\$c = 1;\n",
        ]);

        $this->assertSame(
            [['invalid_format', 'a.php', 1], ['unreadable_file', 'b.php', 0], ['invalid_format', 'c.php', 1]],
            array_map(fn (array $w) => [$w['type'], $w['file'], $w['line']], $result['warnings']),
        );
    }

    #[Test]
    public function 先頭の_bom_は取ってから読む(): void
    {
        $result = $this->scanFiles(['a.php' => "\xEF\xBB\xBF// KARI(Q-001): BOM 付き\n\$a = 1;\n"]);

        $this->assertSame(['Q-001'], array_column($result['markers'], 'code'));
        $this->assertSame([], $result['warnings']);
    }

    #[Test]
    public function 全角スペースは空白として扱わず_invalid_format_にする(): void
    {
        $result = $this->scanFiles([
            'a.php' => implode("\n", [
                "//\u{3000}KARI(Q-001): コメント記号のあとが全角",
                '$a = 1;',
                "\u{3000}// KARI(Q-002): インデントが全角",
                '$b = 2;',
                "// KARI(Q-003)\u{3000}",
                '$c = 3;',
                "\t//\tKARI(Q-004) :\tタブは空白",
                '$d = 4;',
                '',
            ]),
        ]);

        $this->assertSame(['Q-004'], array_column($result['markers'], 'code'));
        $this->assertSame('タブは空白', $result['markers'][0]['description']);
        $this->assertSame([
            ['type' => 'invalid_format', 'code' => 'Q-001', 'file' => 'a.php', 'line' => 1],
            ['type' => 'invalid_format', 'code' => 'Q-002', 'file' => 'a.php', 'line' => 3],
            ['type' => 'invalid_format', 'code' => 'Q-003', 'file' => 'a.php', 'line' => 5],
        ], $result['warnings']);
    }

    #[Test]
    public function 番号は半角の_001_から_999_だけで_範囲外は_code_を付けずに_invalid_format(): void
    {
        $result = $this->scanFiles([
            'a.php' => implode("\n", [
                '// KARI(Q-001): いちばん小さい',
                '$a = 1;',
                '// KARI(Q-999): いちばん大きい',
                '$b = 2;',
                '// KARI(Q-000): 000 は使わない',
                '$c = 3;',
                '// KARI(Q-１２３): 全角の数字',
                '$d = 4;',
                '// KARI(Q-١٢٣): アラビア文字の数字',
                '$e = 5;',
                '$f = 6; // KARI(Q-000): コードの後ろでも、範囲外なら code は付けない',
                '',
            ]),
        ]);

        $this->assertSame(['Q-001', 'Q-999'], array_column($result['markers'], 'code'));
        $this->assertSame([
            ['type' => 'invalid_format', 'file' => 'a.php', 'line' => 5],
            ['type' => 'invalid_format', 'file' => 'a.php', 'line' => 7],
            ['type' => 'invalid_format', 'file' => 'a.php', 'line' => 9],
            ['type' => 'invalid_format', 'file' => 'a.php', 'line' => 11],
        ], $result['warnings']);
    }

    #[Test]
    public function 分かっている限界_複数行コメントの中の目印も拾ってしまう(): void
    {
        // docs/marker.md 7 章。/* */ を追うと、文字列の '/*'（'app/*' など）でほかの目印を見落とすので、MVP では追わない
        $result = $this->scanFiles([
            'a.php' => "<?php\n/*\n // KARI(Q-001): コメントの中\n \$x = 30;\n*/\n",
        ]);

        $this->assertSame([['Q-001', 4, '$x = 30;']], array_map(fn (array $m) => [$m['code'], $m['line'], $m['snippet']], $result['markers']));
    }

    #[Test]
    public function シンボリックリンクはファイルもフォルダもたどらない(): void
    {
        $this->scanFiles([
            'root/app/ok.php' => "// KARI(Q-001): 読む\n\$a = 1;\n",
            'outside/secret.php' => "// KARI(Q-002): フォルダの外\n\$b = 2;\n",
            'outside/dir/x.php' => "// KARI(Q-003): フォルダの外\n\$c = 3;\n",
        ]);
        symlink("{$this->tmp}/outside/secret.php", "{$this->tmp}/root/app/link.php");
        symlink("{$this->tmp}/outside/dir", "{$this->tmp}/root/linked-dir");

        $result = (new MarkerScanner)->scan("{$this->tmp}/root");

        $this->assertSame(['Q-001'], array_column($result['markers'], 'code'));
        $this->assertSame([], $result['warnings']);
    }

    #[Test]
    public function 大きすぎるファイルは読まずに_unreadable_file_にする(): void
    {
        $big = "// KARI(Q-001): 1 MB を 1 バイト超える\nconst a = 1;\n";
        $limit = "// KARI(Q-002): ちょうど 1 MB は読む\nconst b = 2;\n";
        $result = $this->scanFiles([
            'big.js' => $big.str_repeat('x', 1024 * 1024 + 1 - strlen($big)),
            'ok.js' => $limit.str_repeat('x', 1024 * 1024 - strlen($limit)),
        ]);

        $this->assertSame(['Q-002'], array_column($result['markers'], 'code'));
        $this->assertSame([['type' => 'unreadable_file', 'file' => 'big.js', 'line' => 0]], $result['warnings']);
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
    public function 開けないフォルダは止めずに_unreadable_file_にし_ほかは読み続ける(): void
    {
        $this->scanFiles([
            'a.php' => "// KARI(Q-001): 読める\n\$a = 1;\n",
            'locked/b.php' => "// KARI(Q-002): 読めないフォルダの中\n\$b = 2;\n",
        ]);
        chmod("{$this->tmp}/locked", 0000);
        if (@scandir("{$this->tmp}/locked") !== false) {
            chmod("{$this->tmp}/locked", 0755);
            $this->markTestSkipped('root で動かしているので、権限を外しても読めてしまう');
        }

        $result = (new MarkerScanner)->scan($this->tmp);
        chmod("{$this->tmp}/locked", 0755);

        $this->assertSame(['Q-001'], array_column($result['markers'], 'code'));
        // フォルダは / を付けて返す（K2 がその下の前回のファイルを読み取り不能と分かるように）
        $this->assertSame([['type' => 'unreadable_file', 'file' => 'locked/', 'line' => 0]], $result['warnings']);
    }

    #[Test]
    public function 一覧は読めても中に入れないフォルダは_黙って飛ばさず_unreadable_file_にする(): void
    {
        $this->scanFiles([
            'a.php' => "// KARI(Q-001): 読める\n\$a = 1;\n",
            'noexec/c.php' => "// KARI(Q-003): 中に入れないフォルダの中\n\$c = 3;\n",
        ]);
        chmod("{$this->tmp}/noexec", 0644);
        if (@lstat("{$this->tmp}/noexec/c.php") !== false) {
            chmod("{$this->tmp}/noexec", 0755);
            $this->markTestSkipped('root で動かしているので、権限を外しても読めてしまう');
        }

        $result = (new MarkerScanner)->scan($this->tmp);
        chmod("{$this->tmp}/noexec", 0755);

        $this->assertSame(['Q-001'], array_column($result['markers'], 'code'));
        $this->assertSame([['type' => 'unreadable_file', 'file' => 'noexec/', 'line' => 0]], $result['warnings']);
    }

    #[Test]
    public function 読み取るフォルダそのものが読めなければ例外になる(): void
    {
        $this->scanFiles(['a.php' => "\$a = 1;\n"]);
        chmod($this->tmp, 0000);
        if (@scandir($this->tmp) !== false) {
            chmod($this->tmp, 0755);
            $this->markTestSkipped('root で動かしているので、権限を外しても読めてしまう');
        }

        try {
            $this->expectException(RuntimeException::class);
            (new MarkerScanner)->scan($this->tmp);
        } finally {
            chmod($this->tmp, 0755);
        }
    }

    #[Test]
    public function blade_で同じ行に_コメントとコードが並ぶ行は_コード行として指す(): void
    {
        $result = $this->scanFiles([
            'a.blade.php' => implode("\n", [
                '{{-- KARI(Q-001): 表の中身 --}}',
                '{{-- a --}}<td>{{ $slot }}</td>{{-- b --}}',
                '<p>3 行目</p>',
                '',
            ]),
        ]);

        $this->assertSame(
            [['Q-001', 2, '{{-- a --}}<td>{{ $slot }}</td>{{-- b --}}']],
            array_map(fn (array $m) => [$m['code'], $m['line'], $m['snippet']], $result['markers']),
        );
    }

    #[Test]
    public function blade_の目印のあとにコードが続く行は_invalid_format_にする(): void
    {
        $result = $this->scanFiles([
            'a.blade.php' => "{{-- KARI(Q-001): 説明 --}}<p>{{ \$price }}</p>{{-- b --}}\n<p>x</p>\n",
        ]);

        $this->assertSame([], $result['markers']);
        $this->assertSame([['type' => 'invalid_format', 'code' => 'Q-001', 'file' => 'a.blade.php', 'line' => 1]], $result['warnings']);
    }

    #[Test]
    public function 説明に空白が長く続いても_目印として拾う(): void
    {
        $files = [];
        foreach ([140, 145, 300, 3000] as $n) {
            $files["slash-{$n}.php"] = '// KARI(Q-001): a'.str_repeat(' ', $n)."b  \r\n\$a = 1;\n";
            $files["blade-{$n}.blade.php"] = '{{-- KARI(Q-002): a'.str_repeat(' ', $n)."b --}}\n<p>x</p>\n";
            $files["nodesc-{$n}.php"] = '// KARI(Q-003)'.str_repeat(' ', $n)."\n\$c = 3;\n";
        }
        $result = $this->scanFiles($files);

        $this->assertCount(12, $result['markers']);
        foreach ($result['markers'] as $marker) {
            $this->assertMatchesRegularExpression('/^(a {140,}b)?$/', $marker['description'], $marker['file']);
        }
        // 2 つ目以降の duplicate_code だけで、invalid_format は出ない
        $this->assertSame(['duplicate_code'], array_values(array_unique(array_column($result['warnings'], 'type'))));
    }

    #[Test]
    public function 名前が_utf_8_でないファイルとフォルダは_unreadable_file_にし_ほかは読み続ける(): void
    {
        $this->scanFiles(['ok.php' => "// KARI(Q-001): 読める\n\$a = 1;\n"]);
        $badFile = "{$this->tmp}/caf\xE9.php";
        $badDir = "{$this->tmp}/d\xE9";
        if (@file_put_contents($badFile, "// KARI(Q-002)\n\$b = 2;\n") === false || ! @mkdir($badDir)) {
            $this->markTestSkipped('この OS では UTF-8 でない名前のファイルを作れない');
        }
        file_put_contents("{$badDir}/x.php", "// KARI(Q-003)\n\$c = 3;\n");
        file_put_contents("{$this->tmp}/caf\xE9.txt", 'KARI(Q-004)');

        $result = (new MarkerScanner)->scan($this->tmp);

        $this->assertSame(['Q-001'], array_column($result['markers'], 'code'));
        $this->assertSame([
            ['type' => 'unreadable_file', 'file' => mb_scrub("caf\xE9.php", 'UTF-8'), 'line' => 0],
            ['type' => 'unreadable_file', 'file' => mb_scrub("d\xE9", 'UTF-8').'/', 'line' => 0],
        ], $result['warnings']);
        // JSON にできる（できなければ JsonException）
        json_encode($result, JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function ファイル名の_バックスラッシュは区切りにしない(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Windows ではファイル名に \\ を使えない');
        }
        $result = $this->scanFiles(['a\\b.php' => "// KARI(Q-001)\n\$a = 1;\n"]);

        $this->assertSame(['a\\b.php'], array_column($result['markers'], 'file'));
        $this->assertSame([], $result['warnings']);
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
            // リンクはリンクだけ消す（たどってリンク先を消さない）
            is_dir($path) && ! is_link($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}

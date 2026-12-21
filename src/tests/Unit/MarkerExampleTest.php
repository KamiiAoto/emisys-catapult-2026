<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * docs/marker.md の「入力と期待する出力の例」（samples/reservation-app/expected/marked.json）が、
 * サンプル（marked/）とずれていないかを確かめる。
 * 読み取りプログラム（K1）のテストは、この例を正解として使う。
 */
class MarkerExampleTest extends TestCase
{
    private string $root;

    /** @var array{markers: list<array<string, mixed>>, warnings: list<array<string, mixed>>} */
    private array $expected;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = dirname(__DIR__, 2).'/samples/reservation-app';
        $this->expected = json_decode((string) file_get_contents("{$this->root}/expected/marked.json"), true, flags: JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function 例には目印が10個あり_警告はない(): void
    {
        $codes = array_column($this->expected['markers'], 'code');
        sort($codes);

        $this->assertSame(array_map(fn (int $n) => sprintf('Q-%03d', $n), range(1, 10)), $codes);
        $this->assertSame([], $this->expected['warnings']);
    }

    #[Test]
    public function 例はファイルの順_同じファイルの中は行の順に並んでいる(): void
    {
        $keys = array_map(fn (array $m) => [$m['file'], $m['line']], $this->expected['markers']);
        $sorted = $keys;
        sort($sorted);

        $this->assertSame($sorted, $keys);
    }

    #[Test]
    public function 例の行番号_抜粋_ハッシュ_説明がサンプルと合っている(): void
    {
        foreach ($this->expected['markers'] as $marker) {
            $code = $marker['code'];
            $lines = explode("\n", (string) file_get_contents("{$this->root}/marked/{$marker['file']}"));

            // line は仮置きの場所（抜粋）の行で、そこから前後の空白を取ったものが snippet
            $this->assertSame($marker['snippet'], trim($lines[$marker['line'] - 1]), $code);
            $this->assertSame(hash('sha256', $marker['snippet']), $marker['snippet_hash'], $code);

            // そのすぐ上（空行を飛ばす）に、同じ ID と説明の目印がある
            $i = $marker['line'] - 2;
            while ($i >= 0 && trim($lines[$i]) === '') {
                $i--;
            }
            $this->assertStringContainsString("KARI({$code}): {$marker['description']}", $lines[$i], $code);
        }
    }
}

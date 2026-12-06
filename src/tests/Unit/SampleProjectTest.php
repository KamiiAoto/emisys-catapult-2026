<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * サンプルの「お客様のプロジェクト」（samples/reservation-app）の版どうしが、
 * README に書いたとおりの関係になっているかを確かめる。
 */
class SampleProjectTest extends TestCase
{
    private const MARKER = '/KARI\((Q-\d{3})\)/';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = dirname(__DIR__, 2).'/samples/reservation-app';
    }

    #[Test]
    public function 目印入り版に_q001から_q010までが1つずつある(): void
    {
        $ids = [];
        foreach ($this->files('marked') as $path) {
            foreach ($this->lines('marked', $path) as $line) {
                if (preg_match(self::MARKER, $line, $m)) {
                    $ids[] = $m[1];
                }
            }
        }
        sort($ids);

        $expected = array_map(fn (int $n) => sprintf('Q-%03d', $n), range(1, 10));
        $this->assertSame($expected, $ids);
    }

    #[Test]
    public function すべての版は同じファイルでできている(): void
    {
        foreach (['unmarked', 'fixed', 'refactored'] as $version) {
            $this->assertSame($this->files('marked'), $this->files($version), $version);
        }
    }

    #[Test]
    public function リファクタリング版では_q001と_q004の目印がコードごと変わって消えている(): void
    {
        $marked = $this->markers('marked');
        $refactored = $this->markers('refactored');

        $this->assertSame(['Q-002', 'Q-003', 'Q-005', 'Q-006', 'Q-007', 'Q-008', 'Q-009', 'Q-010'], array_keys($refactored));

        // 消えた目印のすぐ下にあった行は、ファイルのどこにもそのままの形では残っていない
        // （残っていたら「目印だけ消えた」になってしまう）
        foreach (['Q-001', 'Q-004'] as $id) {
            $remaining = array_map('trim', $this->lines('refactored', $marked[$id]['path']));
            $this->assertNotContains(trim($marked[$id]['next']), $remaining, $id);
        }
    }

    #[Test]
    public function リファクタリング版で残った目印は_q006だけすぐ下の行が変わっている(): void
    {
        $marked = $this->markers('marked');

        foreach ($this->markers('refactored') as $id => $marker) {
            if ($id === 'Q-006') {
                $this->assertNotSame($marked[$id]['next'], $marker['next'], $id);
            } else {
                $this->assertSame($marked[$id]['next'], $marker['next'], $id);
            }
        }
    }

    #[Test]
    public function 目印だけ消した版は目印の行を除いて目印入り版と同じ(): void
    {
        foreach ($this->files('marked') as $path) {
            $withoutMarkers = array_values(array_filter(
                $this->lines('marked', $path),
                fn (string $line) => ! preg_match(self::MARKER, $line),
            ));

            $this->assertSame($withoutMarkers, $this->lines('unmarked', $path), $path);
        }
    }

    #[Test]
    public function 直した版には目印がなく_目印のすぐ下の行がすべて直っている(): void
    {
        foreach ($this->files('marked') as $path) {
            $fixed = $this->lines('fixed', $path);
            $this->assertSame(0, preg_match(self::MARKER, implode("\n", $fixed)), $path);

            // 目印の行を除いたあとの位置で、目印のすぐ下にあった行を比べる
            $unmarked = $this->lines('unmarked', $path);
            $index = 0;
            $belowMarker = false;
            foreach ($this->lines('marked', $path) as $line) {
                if (preg_match(self::MARKER, $line, $m)) {
                    $belowMarker = $m[1];

                    continue;
                }
                if ($belowMarker !== false) {
                    $this->assertNotSame($unmarked[$index], $fixed[$index], "{$belowMarker} が直っていない（{$path}）");
                    $belowMarker = false;
                }
                $index++;
            }
        }
    }

    /**
     * 版の中の目印を ID の順に返す。
     *
     * @return array<string, array{path: string, next: string}> ID => 目印のあるファイルと、すぐ下の行
     */
    private function markers(string $version): array
    {
        $markers = [];
        foreach ($this->files($version) as $path) {
            $lines = $this->lines($version, $path);
            foreach ($lines as $i => $line) {
                if (preg_match(self::MARKER, $line, $m)) {
                    $markers[$m[1]] = ['path' => $path, 'next' => $lines[$i + 1] ?? ''];
                }
            }
        }
        ksort($markers);

        return $markers;
    }

    /** 版のフォルダの中のファイル（版のフォルダからの相対パス、並べ替え済み） */
    private function files(string $version): array
    {
        $dir = "{$this->root}/{$version}";
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

        $files = [];
        foreach ($iterator as $file) {
            $files[] = substr($file->getPathname(), strlen($dir) + 1);
        }
        sort($files);

        return $files;
    }

    /** @return list<string> */
    private function lines(string $version, string $path): array
    {
        return explode("\n", file_get_contents("{$this->root}/{$version}/{$path}"));
    }
}

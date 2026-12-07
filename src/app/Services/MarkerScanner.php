<?php

namespace App\Services;

use FilesystemIterator;
use InvalidArgumentException;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * プロジェクトのフォルダから仮置きの目印（KARI）を読み取る（タスク K1）。
 * 書式・出力の形は docs/marker.md。AI は使わず、書式どおりのものだけを拾う。
 */
class MarkerScanner
{
    /** コメント記号ごとの、開きと閉じ（正規表現） */
    private const COMMENT_STYLES = [
        'slash' => ['open' => '\/\/', 'close' => ''],
        'hash' => ['open' => '#', 'close' => ''],
        'dash' => ['open' => '--', 'close' => ''],
        'blade' => ['open' => '\{\{--', 'close' => '--\}\}'],
    ];

    /** 拡張子ごとに使うコメント記号。表にない拡張子のファイルは読まない */
    private const STYLES_BY_EXTENSION = [
        'php' => ['slash', 'hash'],
        'js' => ['slash'],
        'ts' => ['slash'],
        'vue' => ['slash'],
        'sql' => ['dash'],
    ];

    /** .php より先に判定する */
    private const BLADE_SUFFIX = '.blade.php';

    /** 読まないフォルダ（どの深さでも） */
    private const SKIP_DIRECTORIES = ['vendor', 'node_modules', '.git', 'storage'];

    /**
     * @return array{
     *     markers: list<array{code: string, file: string, line: int, snippet: string, snippet_hash: string, description: string}>,
     *     warnings: list<array{type: string, file: string, line: int, code?: string}>
     * }
     */
    public function scan(string $root): array
    {
        if (! is_dir($root)) {
            throw new InvalidArgumentException("フォルダがありません：{$root}");
        }
        $root = rtrim($root, '/\\');

        $markers = [];
        $warnings = [];
        $seenCodes = [];
        foreach ($this->files($root) as $path) {
            $styles = $this->stylesFor($path);
            if ($styles === null) {
                continue;
            }
            $this->scanFile($path, (string) file_get_contents("{$root}/{$path}"), $styles, $markers, $warnings, $seenCodes);
        }

        usort($warnings, fn (array $a, array $b) => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);

        return ['markers' => $markers, 'warnings' => $warnings];
    }

    /**
     * 読むファイルの、フォルダからの相対パス（区切りは /、並べ替え済み）
     *
     * @return list<string>
     */
    private function files(string $root): array
    {
        $directories = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        $filtered = new RecursiveCallbackFilterIterator(
            $directories,
            fn (SplFileInfo $file) => ! ($file->isDir() && in_array($file->getFilename(), self::SKIP_DIRECTORIES, true)),
        );

        $paths = [];
        foreach (new RecursiveIteratorIterator($filtered) as $file) {
            /** @var SplFileInfo $file */
            if ($file->isFile()) {
                $paths[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
        sort($paths, SORT_STRING);

        return $paths;
    }

    /** @return list<string>|null */
    private function stylesFor(string $path): ?array
    {
        if (str_ends_with($path, self::BLADE_SUFFIX)) {
            return ['blade'];
        }

        return self::STYLES_BY_EXTENSION[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
    }

    /**
     * @param  list<string>  $styles
     * @param  list<array{code: string, file: string, line: int, snippet: string, snippet_hash: string, description: string}>  $markers
     * @param  list<array{type: string, file: string, line: int, code?: string}>  $warnings
     * @param  array<string, true>  $seenCodes  これまでに拾った ID（同じ ID の 2 つ目以降を警告するため）
     */
    private function scanFile(string $path, string $content, array $styles, array &$markers, array &$warnings, array &$seenCodes): void
    {
        $lines = explode("\n", $content);
        $count = count($lines);

        foreach ($lines as $i => $line) {
            if (! str_contains($line, 'KARI(')) {
                continue;
            }

            $marker = $this->parseMarker($line, $styles);
            if ($marker === null) {
                $warnings[] = ['type' => 'invalid_format', 'file' => $path, 'line' => $i + 1];

                continue;
            }

            // 目印の次の、空でない 1 行が仮置きの場所
            $j = $i + 1;
            while ($j < $count && trim($lines[$j]) === '') {
                $j++;
            }
            if ($j >= $count) {
                $warnings[] = ['type' => 'no_snippet', 'code' => $marker['code'], 'file' => $path, 'line' => $i + 1];

                continue;
            }

            $snippet = trim($lines[$j]);
            $markers[] = [
                'code' => $marker['code'],
                'file' => $path,
                'line' => $j + 1,
                'snippet' => $snippet,
                'snippet_hash' => hash('sha256', $snippet),
                'description' => $marker['description'],
            ];

            if (isset($seenCodes[$marker['code']])) {
                $warnings[] = ['type' => 'duplicate_code', 'code' => $marker['code'], 'file' => $path, 'line' => $i + 1];
            }
            $seenCodes[$marker['code']] = true;
        }
    }

    /**
     * 1 行が目印なら ID と説明を返す。書式に合わなければ null。
     *
     * @param  list<string>  $styles
     * @return array{code: string, description: string}|null
     */
    private function parseMarker(string $line, array $styles): ?array
    {
        foreach ($styles as $style) {
            ['open' => $open, 'close' => $close] = self::COMMENT_STYLES[$style];
            $pattern = '/^\s*'.$open.'\s*KARI\((Q-\d{3})\)(?:\s*:\s*(.*?))?\s*'.$close.'\s*$/u';

            if (preg_match($pattern, $line, $m) === 1) {
                return ['code' => $m[1], 'description' => $m[2] ?? ''];
            }
        }

        return null;
    }
}

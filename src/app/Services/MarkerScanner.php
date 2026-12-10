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
        // PHP 8 のアトリビュート（#[Test] など）はコードなので、コメントにしない
        'hash' => ['open' => '#(?!\[)', 'close' => ''],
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

    /** この文字を含む行だけを目印の候補にする（文字列・正規表現・「KARI(仮置き)」の説明で警告を出さないため） */
    private const MARKER_TRIGGER = 'KARI(Q-';

    /**
     * 目印の ID（Q-001〜Q-999）。数字は半角だけで、000 は除く。
     * /u を付けた正規表現の \d は全角やアラビア文字の数字にも当たるので使わない。
     */
    private const CODE = 'Q-(?!000)[0-9]{3}';

    private const UTF8_BOM = "\xEF\xBB\xBF";

    /**
     * 空白は半角のスペースとタブだけ（全角スペースは空白にしない。docs/marker.md 1 章）。
     * /u を付けた正規表現の \s は全角スペースにも当たるので使わない。
     */
    private const SPACE = '[ \t]';

    /** これより大きいファイルは読まずに unreadable_file にする（取込みが止まらないように） */
    private const MAX_FILE_BYTES = 1024 * 1024;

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
            $content = $this->read("{$root}/{$path}");
            if ($content === null) {
                // 黙って 0 件にしない（目印があるかどうか分からないことを K2 に伝える）
                $warnings[] = ['type' => 'unreadable_file', 'file' => $path, 'line' => 0];

                continue;
            }
            $this->scanFile($path, $content, $styles, $markers, $warnings, $seenCodes);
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
            // シンボリックリンクはたどらない（フォルダの外や、/dev/zero のような終わらないファイルを読まないため）
            fn (SplFileInfo $file) => ! $file->isLink()
                && ! ($file->isDir() && in_array($file->getFilename(), self::SKIP_DIRECTORIES, true)),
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
     * ファイルの中身（先頭の BOM は取る）。権限がない・大きすぎる・UTF-8 として正しくないときは null。
     */
    private function read(string $fullPath): ?string
    {
        $size = @filesize($fullPath);
        if ($size === false || $size > self::MAX_FILE_BYTES) {
            return null;
        }

        $content = is_readable($fullPath) ? @file_get_contents($fullPath) : false;
        if ($content === false || ! mb_check_encoding($content, 'UTF-8')) {
            return null;
        }

        return str_starts_with($content, self::UTF8_BOM) ? substr($content, strlen(self::UTF8_BOM)) : $content;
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
            if (! str_contains($line, self::MARKER_TRIGGER)) {
                continue;
            }

            $marker = $this->parseMarker($line, $styles);
            if ($marker === null) {
                // 番号が読めれば code も入れる（K2 が「消えた」でなく「要確認」にできるように）。
                // 読めるのは目印と同じ規則の番号だけ（範囲外の番号で K2 が仮置きを作らないように）
                $warning = ['type' => 'invalid_format', 'file' => $path, 'line' => $i + 1];
                if (preg_match('/KARI\(('.self::CODE.')\)/', $line, $m) === 1) {
                    $warning = ['type' => 'invalid_format', 'code' => $m[1], 'file' => $path, 'line' => $i + 1];
                }
                $warnings[] = $warning;

                continue;
            }

            // 目印の次の、最初のコード行が仮置きの場所（空行と 1 行コメントは飛ばす。別の目印も 1 行コメント）
            $j = $i + 1;
            while ($j < $count && (trim($lines[$j]) === '' || $this->isCommentLine($lines[$j], $styles))) {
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
     * そのファイルのコメント記号で始まる 1 行コメントか。Blade は同じ行で閉じているものだけ。
     *
     * @param  list<string>  $styles
     */
    private function isCommentLine(string $line, array $styles): bool
    {
        foreach ($styles as $style) {
            ['open' => $open, 'close' => $close] = self::COMMENT_STYLES[$style];
            $s = self::SPACE;
            $pattern = $close === '' ? "/^{$s}*{$open}/u" : "/^{$s}*{$open}.*{$close}{$s}*\\r?$/u";

            if (preg_match($pattern, $line) === 1) {
                return true;
            }
        }

        return false;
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
            $s = self::SPACE;
            // 行の終わりは CRLF の \r を許す
            $code = self::CODE;
            $pattern = "/^{$s}*{$open}{$s}*KARI\\(({$code})\\)(?:{$s}*:{$s}*(.*?))?{$s}*{$close}{$s}*\\r?$/u";

            if (preg_match($pattern, $line, $m) === 1) {
                return ['code' => $m[1], 'description' => $m[2] ?? ''];
            }
        }

        return null;
    }
}

<?php

namespace App\Services;

use InvalidArgumentException;
use RuntimeException;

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
        // PHP 8 のアトリビュート（#[Test] など）はコードなので、コメントにしない
        'php_hash' => ['open' => '#(?!\[)', 'close' => ''],
        'dash' => ['open' => '--', 'close' => ''],
        'blade' => ['open' => '\{\{--', 'close' => '--\}\}'],
    ];

    /** 拡張子ごとに使うコメント記号。表にない種類のファイルからは拾わず、目印があれば unsupported_file で警告する */
    private const STYLES_BY_EXTENSION = [
        'php' => ['slash', 'php_hash'],
        'js' => ['slash'],
        'jsx' => ['slash'],
        'mjs' => ['slash'],
        'cjs' => ['slash'],
        'ts' => ['slash'],
        'tsx' => ['slash'],
        'vue' => ['slash'],
        'java' => ['slash'],
        'kt' => ['slash'],
        'swift' => ['slash'],
        'dart' => ['slash'],
        'go' => ['slash'],
        'rs' => ['slash'],
        'cs' => ['slash'],
        'c' => ['slash'],
        'h' => ['slash'],
        'cpp' => ['slash'],
        'scss' => ['slash'],
        'py' => ['hash'],
        'rb' => ['hash'],
        'sh' => ['hash'],
        'yml' => ['hash'],
        'yaml' => ['hash'],
        'sql' => ['dash'],
    ];

    /** 目印の書き方を説明する文やデータが入るので、目印があっても警告しない拡張子 */
    private const IGNORED_EXTENSIONS = ['md', 'txt', 'json'];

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

    /** 読まないフォルダ（どの深さでも）。取込みの指紋（ImportManifest）も同じフォルダを入れない */
    public const SKIP_DIRECTORIES = ['vendor', 'node_modules', '.git', 'storage'];

    /** lstat() の mode のうち、種類を表すビットと、その値（フォルダ・ふつうのファイル） */
    private const TYPE_MASK = 0170000;

    private const TYPE_DIRECTORY = 0040000;

    private const TYPE_FILE = 0100000;

    /**
     * 読めないフォルダ・ファイルは止めずに unreadable_file にする（docs/marker.md 4 章）。
     * 読めないフォルダの file は、フォルダのパスに / を付けたもの（K2 がその下の前回のファイルを読み取り不能と分かるように）。
     *
     * @return array{
     *     markers: list<array{code: string, file: string, line: int, snippet: string, snippet_hash: string, description: string}>,
     *     warnings: list<array{type: string, file: string, line: int, code?: string}>
     * }
     *
     * @throws InvalidArgumentException フォルダがない
     * @throws RuntimeException 読み取るフォルダそのものが読めない
     */
    public function scan(string $root): array
    {
        if (! is_dir($root)) {
            throw new InvalidArgumentException("フォルダがありません：{$root}");
        }
        $root = rtrim($root, '/\\');

        $files = [];
        $unreadableDirectories = [];
        $this->walk($root, '', $files, $unreadableDirectories);
        sort($files, SORT_STRING);

        $markers = [];
        $warnings = [];
        foreach ($unreadableDirectories as $directory) {
            $warnings[] = ['type' => 'unreadable_file', 'file' => $directory, 'line' => 0];
        }
        $seenCodes = [];
        foreach ($files as $path) {
            $styles = $this->stylesFor($path);
            if ($styles === null) {
                $this->warnUnsupported($root, $path, $warnings);

                continue;
            }
            // 名前が UTF-8 でないと JSON に出せない。壊れた所を置き換えた名前で警告にする
            $content = mb_check_encoding($path, 'UTF-8') ? $this->read("{$root}/{$path}") : null;
            if ($content === null) {
                // 黙って 0 件にしない（目印があるかどうか分からないことを K2 に伝える）
                $warnings[] = ['type' => 'unreadable_file', 'file' => mb_scrub($path, 'UTF-8'), 'line' => 0];

                continue;
            }
            $this->scanFile($path, $content, $styles, $markers, $warnings, $seenCodes);
        }

        usort($warnings, fn (array $a, array $b) => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);

        return ['markers' => $markers, 'warnings' => $warnings];
    }

    /**
     * フォルダをたどり、ふつうのファイルの相対パス（区切りは /）を $files に足す。
     * シンボリックリンクと、ふつうのファイルでないもの（FIFO など）はたどらない。
     * 開けないフォルダ・中に入れないフォルダ・名前が UTF-8 でないフォルダは、$unreadable に「パス/」を足して飛ばす。
     *
     * @param  list<string>  $files
     * @param  list<string>  $unreadable
     */
    private function walk(string $root, string $relative, array &$files, array &$unreadable): void
    {
        $directory = $relative === '' ? $root : "{$root}/{$relative}";
        $prefix = $relative === '' ? '' : "{$relative}/";

        $entries = $this->entries($directory);
        if ($entries === null) {
            if ($relative === '') {
                throw new RuntimeException("フォルダが読めません：{$root}");
            }
            $unreadable[] = $prefix;

            return;
        }

        foreach ($entries as [$name, $type]) {
            $path = $prefix.$name;
            if ($type === self::TYPE_FILE) {
                $files[] = $path;
            } elseif ($type === self::TYPE_DIRECTORY && ! in_array($name, self::SKIP_DIRECTORIES, true)) {
                if (mb_check_encoding($name, 'UTF-8')) {
                    $this->walk($root, $path, $files, $unreadable);
                } else {
                    $unreadable[] = mb_scrub($path, 'UTF-8').'/';
                }
            }
        }
    }

    /**
     * フォルダの中身の名前と種類。開けない、または一覧は読めても中に入れない（実行権がない）ときは null。
     *
     * @return list<array{0: string, 1: int}>|null
     */
    private function entries(string $directory): ?array
    {
        $names = @scandir($directory);
        if ($names === false) {
            return null;
        }

        $entries = [];
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            // lstat はリンクをたどらない。中に入れないフォルダでは失敗する
            $stat = @lstat("{$directory}/{$name}");
            if ($stat === false) {
                return null;
            }
            $entries[] = [$name, $stat['mode'] & self::TYPE_MASK];
        }

        return $entries;
    }

    /** @return list<string>|null */
    private function stylesFor(string $path): ?array
    {
        if (str_ends_with($path, self::BLADE_SUFFIX)) {
            return ['blade'];
        }

        return self::STYLES_BY_EXTENSION[self::extension($path)] ?? null;
    }

    private static function extension(string $path): string
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    /**
     * 表にない種類のファイルに目印があれば、unsupported_file で警告する（黙って 0 件にしない。#212）。
     * 1 つのファイルで、同じ番号（番号が読めない行はまとめて）につき最初の 1 行だけ。目印だらけのログなどで、警告が増えすぎて取込みが落ちないように。
     * 画像なども通るので、読めない・大きすぎるファイルは unreadable_file にせずに飛ばす。
     *
     * @param  list<array{type: string, file: string, line: int, code?: string}>  $warnings
     */
    private function warnUnsupported(string $root, string $path, array &$warnings): void
    {
        if (in_array(self::extension($path), self::IGNORED_EXTENSIONS, true)) {
            return;
        }
        $content = $this->readBytes("{$root}/{$path}");
        if ($content === null || ! str_contains($content, self::MARKER_TRIGGER)) {
            return;
        }

        $seen = [];
        foreach (explode("\n", $content) as $i => $line) {
            if (! str_contains($line, self::MARKER_TRIGGER)) {
                continue;
            }
            $warning = $this->lineWarning('unsupported_file', mb_scrub($path, 'UTF-8'), $i + 1, $line);
            $code = $warning['code'] ?? '';
            if (! isset($seen[$code])) {
                $seen[$code] = true;
                $warnings[] = $warning;
            }
        }
    }

    /**
     * 目印の行の警告。番号が読めれば code も入れる。
     * 読めるのは目印と同じ規則の番号だけ（範囲外の番号で K2 が仮置きを作らないように）
     *
     * @return array{type: string, file: string, line: int, code?: string}
     */
    private function lineWarning(string $type, string $path, int $lineNumber, string $line): array
    {
        if (preg_match('/KARI\(('.self::CODE.')\)/', $line, $m) === 1) {
            return ['type' => $type, 'code' => $m[1], 'file' => $path, 'line' => $lineNumber];
        }

        return ['type' => $type, 'file' => $path, 'line' => $lineNumber];
    }

    /**
     * ファイルの中身（先頭の BOM は取る）。権限がない・大きすぎる・UTF-8 として正しくないときは null。
     */
    private function read(string $fullPath): ?string
    {
        $content = $this->readBytes($fullPath);
        if ($content === null || ! mb_check_encoding($content, 'UTF-8')) {
            return null;
        }

        return str_starts_with($content, self::UTF8_BOM) ? substr($content, strlen(self::UTF8_BOM)) : $content;
    }

    /** ファイルの中身をそのまま返す。権限がない・大きすぎるときは null */
    private function readBytes(string $fullPath): ?string
    {
        $size = @filesize($fullPath);
        if ($size === false || $size > self::MAX_FILE_BYTES) {
            return null;
        }
        $content = is_readable($fullPath) ? @file_get_contents($fullPath) : false;

        return $content === false ? null : $content;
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
        // 各行から見た「次のコード行」。目印のあるファイルでだけ、最初の目印のときに 1 回求める
        $nextCode = null;

        foreach ($lines as $i => $line) {
            if (! str_contains($line, self::MARKER_TRIGGER)) {
                continue;
            }

            $marker = $this->parseMarker($line, $styles);
            if ($marker === null) {
                // 番号が読めれば code も入る（K2 が「消えた」でなく「要確認」にできるように）
                $warnings[] = $this->lineWarning('invalid_format', $path, $i + 1, $line);

                continue;
            }

            // 目印の次の、最初のコード行が仮置きの場所（空行と 1 行コメントは飛ばす。別の目印も 1 行コメント）
            $nextCode ??= $this->nextCodeLines($lines, $styles);
            $j = $nextCode[$i + 1];
            if ($j === null) {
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
     * 各行について、その行から先で最初のコード行（空行でも 1 行コメントでもない行）の番号を求める。無ければ null。
     * 後ろから 1 回だけ見るので、目印が何行続いても、どの行も 1 回しか調べない（#77 のレビュー：目印ごとに
     * 前から探し直すと、目印が n 行続いたとき O(n²) になる）
     *
     * @param  list<string>  $lines
     * @param  list<string>  $styles
     * @return array<int, int|null> 0〜count($lines)。count($lines) は「最後の行の次」で、いつも null
     */
    private function nextCodeLines(array $lines, array $styles): array
    {
        $count = count($lines);
        $next = [$count => null];
        $following = null;
        for ($k = $count - 1; $k >= 0; $k--) {
            if (trim($lines[$k]) !== '' && ! $this->isCommentLine($lines[$k], $styles)) {
                $following = $k;
            }
            $next[$k] = $following;
        }

        return $next;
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
            // Blade は、開いてから最初の --}} で閉じ、そのあとに何もない行だけ（{{-- a --}}<td>…{{-- b --}} はコード行）
            $pattern = $close === ''
                ? "/^{$s}*+{$open}/u"
                : "/^{$s}*+{$open}(?:(?!{$close}).)*+{$close}{$s}*+\\r?$/u";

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
            $code = self::CODE;
            // 説明は、閉じ記号があればその手前まで（Blade で --}} のあとにコードが続く行を目印にしない）
            $text = $close === '' ? '.' : "(?:(?!{$close}).)";
            $end = $close === '' ? '' : "{$s}*+{$close}";
            // 繰り返しは後戻りしない形（*+）にする。後戻りすると、空白が長く続く行で preg_match が
            // 上限（Backtrack limit）に当たって false を返し、正しい目印を見落とすため。
            // 説明の後ろの空白と、行の終わりの CRLF の \r は、あとで rtrim で取る
            $pattern = "/^{$s}*+{$open}{$s}*+KARI\\(({$code})\\)(?:{$s}*+:{$s}*+({$text}*+))?{$end}{$s}*+\\r?$/u";

            if (preg_match($pattern, $line, $m) === 1) {
                return ['code' => $m[1], 'description' => rtrim($m[2] ?? '', " \t\r")];
            }
        }

        return null;
    }
}

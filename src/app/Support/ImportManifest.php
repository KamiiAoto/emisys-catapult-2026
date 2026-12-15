<?php

namespace App\Support;

use App\Services\MarkerScanner;

/**
 * 取り込んだファイル一覧の指紋（imports.manifest_sha256）。K2（取込み）と G1（コード構造グラフ）が同じものを使い、
 * G1 は渡されたフォルダから計算し直して、取込みと同じ中身かを確かめる（Issue #29 の 12/12 の案・5 節）。
 *
 * - 対象：フォルダの下の全ファイル（PHP 以外も入れる）。読まないフォルダとシンボリックリンクは K1（MarkerScanner）と同じく入れない
 * - 並び：相対パス（区切りは /）のバイト順
 * - 1 ファイルごとに「パス + "\0" + 中身の SHA-256（16 進小文字） + "\n"」をつなぎ、全体の SHA-256 を取る。
 *   中身は元のバイト列のまま（BOM・改行を直さない）
 * - 読めないファイルは、パスは入れ、中身のハッシュの代わりに空文字にする（「無い」と「読めない」を分ける）。
 *   開けないフォルダは「パス/」を同じく空文字で入れる（K1 の unreadable_file と同じ書き方）
 */
final class ImportManifest
{
    /** lstat() の mode のうち、種類を表すビットと、その値（フォルダ・ふつうのファイル） */
    private const TYPE_MASK = 0170000;

    private const TYPE_DIRECTORY = 0040000;

    private const TYPE_FILE = 0100000;

    public static function of(string $root): string
    {
        $entries = [];
        self::walk(rtrim($root, '/'), '', $entries);
        ksort($entries, SORT_STRING);

        $data = '';
        foreach ($entries as $path => $hash) {
            $data .= $path."\0".$hash."\n";
        }

        return hash('sha256', $data);
    }

    /**
     * @param  array<string, string>  $entries  相対パス => 中身の SHA-256（読めなければ空文字）
     */
    private static function walk(string $root, string $relative, array &$entries): void
    {
        $names = @scandir($relative === '' ? $root : "{$root}/{$relative}");
        if ($names === false) {
            if ($relative !== '') {
                $entries["{$relative}/"] = '';
            }

            return;
        }

        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $relative === '' ? $name : "{$relative}/{$name}";
            $stat = @lstat("{$root}/{$path}");
            if ($stat === false) {
                $entries[$path] = '';

                continue;
            }

            $type = $stat['mode'] & self::TYPE_MASK;
            if ($type === self::TYPE_DIRECTORY) {
                if (! in_array($name, MarkerScanner::SKIP_DIRECTORIES, true)) {
                    self::walk($root, $path, $entries);
                }
            } elseif ($type === self::TYPE_FILE) {
                $hash = @hash_file('sha256', "{$root}/{$path}");
                $entries[$path] = $hash === false ? '' : $hash;
            }
            // シンボリックリンク・FIFO など、ふつうのファイルでない物は入れない（K1 と同じ）
        }
    }
}

<?php

namespace Tests\Concerns;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * 2 つのフォルダから、GitHub の compare API の files と同じ形の差分を作る（X2 #44 のテスト用）。
 * patch は git diff -U0 と同じ形（前後の行を付けない）。サンプルのファイルは小さいので、行ごとの LCS で作る
 */
trait MakesComparePatches
{
    /**
     * @return list<array{filename: string, status: string, patch: string}>
     */
    private function compareFiles(string $fromDir, string $toDir): array
    {
        $from = $this->filesIn($fromDir);
        $to = $this->filesIn($toDir);
        $paths = array_unique([...array_keys($from), ...array_keys($to)]);
        sort($paths);

        $files = [];
        foreach ($paths as $path) {
            $old = $from[$path] ?? null;
            $new = $to[$path] ?? null;
            if ($old === $new) {
                continue;
            }
            $files[] = [
                'filename' => $path,
                'status' => $old === null ? 'added' : ($new === null ? 'removed' : 'modified'),
                'patch' => $this->unifiedPatch($old ?? [], $new ?? []),
            ];
        }

        return $files;
    }

    /**
     * @return array<string, list<string>> 相対パス => 行
     */
    private function filesIn(string $dir): array
    {
        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $content = (string) file_get_contents($file->getPathname());
            $files[substr($file->getPathname(), strlen($dir) + 1)] = explode("\n", rtrim($content, "\n"));
        }

        return $files;
    }

    /**
     * @param  list<string>  $old
     * @param  list<string>  $new
     */
    private function unifiedPatch(array $old, array $new): string
    {
        $n = count($old);
        $m = count($new);
        // lcs[i][j]：old[i..] と new[j..] の共通部分の長さ
        $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $old[$i] === $new[$j] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }

        $hunks = [];
        $i = $j = 0;
        while ($i < $n || $j < $m) {
            if ($i < $n && $j < $m && $old[$i] === $new[$j]) {
                $i++;
                $j++;

                continue;
            }
            // 違う所のかたまりを 1 つの hunk にする
            [$oldStart, $newStart, $lines] = [$i, $j, []];
            while (($i < $n || $j < $m) && ! ($i < $n && $j < $m && $old[$i] === $new[$j])) {
                if ($j >= $m || ($i < $n && $lcs[$i + 1][$j] >= $lcs[$i][$j + 1])) {
                    $lines[] = '-'.$old[$i++];
                } else {
                    $lines[] = '+'.$new[$j++];
                }
            }
            $oldCount = $i - $oldStart;
            $newCount = $j - $newStart;
            // -U0 の決まり：数が 0 のときは、その前の行の番号を書く
            $hunks[] = sprintf('@@ -%d,%d +%d,%d @@', $oldCount === 0 ? $oldStart : $oldStart + 1, $oldCount, $newCount === 0 ? $newStart : $newStart + 1, $newCount);
            array_push($hunks, ...$lines);
        }

        return implode("\n", $hunks);
    }
}

<?php

namespace App\Support;

/**
 * git の差分（unified diff。GitHub の compare API の files[].patch）を読む（X2 #44）
 */
final class UnifiedDiff
{
    /**
     * 前の版で、消された・書き換えられた行の番号（1 始まり・小さい順）。
     * 足しただけの行（+）は、前の版の行を変えていないので入れない
     *
     * @return list<int>
     */
    public static function changedOldLines(string $patch): array
    {
        $changed = [];
        $old = null;
        foreach (preg_split('/\r?\n/', $patch) ?: [] as $line) {
            if (preg_match('/\A@@ -(\d+)(?:,\d+)? \+\d+(?:,\d+)? @@/', $line, $m) === 1) {
                $old = (int) $m[1];

                continue;
            }
            if ($old === null || $line === '') {
                continue;
            }
            // + は新しい版だけの行。\ は「最後に改行が無い」の印。どちらも前の版の行を進めない
            if ($line[0] === '-') {
                $changed[] = $old;
                $old++;
            } elseif ($line[0] === ' ') {
                $old++;
            }
        }

        return array_values(array_unique($changed));
    }
}

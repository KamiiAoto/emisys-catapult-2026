<?php

namespace Tests\Unit;

use App\Support\UnifiedDiff;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * X2 #44：git の差分（GitHub の compare の patch）から、前の版で消された・書き換えられた行を読む
 */
class UnifiedDiffTest extends TestCase
{
    #[Test]
    public function github_の形の差分で_前後の行は数えず_消した行だけを返す(): void
    {
        // GitHub は前後 3 行を付けて返す（marked → fixed の ReservationRules.php の頭の所）
        $patch = implode("\n", [
            '@@ -9,16 +9,12 @@',
            ' class ReservationRules',
            ' {',
            '     // 予約できる時間の単位（分）',
            '-    // KARI(Q-001): 予約できる時間の単位が分からないので、ひとまず 30 分刻みにしている',
            '-    public const SLOT_MINUTES = 30;',
            '+    public const SLOT_MINUTES = 15;',
            ' ',
            '-    // KARI(Q-002): 営業時間を聞いていないので、ひとまず 9 時〜18 時にしている',
            '-    public const OPEN_HOUR = 9;',
            '+    public const OPEN_HOUR = 10;',
        ]);

        $this->assertSame([12, 13, 15, 16], UnifiedDiff::changedOldLines($patch));
    }

    #[Test]
    public function 足しただけの行と_最後に改行が無い印は_前の版の行を変えない(): void
    {
        $patch = implode("\n", [
            '@@ -3,2 +3,3 @@',
            ' a',
            '+inserted',
            ' b',
            '\ No newline at end of file',
            '@@ -20,0 +22,1 @@',
            '+tail',
        ]);

        $this->assertSame([], UnifiedDiff::changedOldLines($patch));
    }

    #[Test]
    public function hunk_がいくつあっても_それぞれの始まりから数える(): void
    {
        $patch = implode("\n", [
            '@@ -2 +2 @@',
            '-x',
            '+y',
            '@@ -40,2 +40,0 @@',
            '-p',
            '-q',
        ]);

        $this->assertSame([2, 40, 41], UnifiedDiff::changedOldLines($patch));
    }

    #[Test]
    public function hunk_の前の行と空の差分は_何も返さない(): void
    {
        $this->assertSame([], UnifiedDiff::changedOldLines(''));
        $this->assertSame([], UnifiedDiff::changedOldLines("-not in a hunk\n+still not"));
    }
}

<?php

namespace Tests\Feature\Database;

use App\Models\Answer;
use App\Models\Kari;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * P1 #41：デモで何度でも同じ状態から始められるか（make demo = migrate:fresh --seed）。
 */
class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    private const FIXED_RULES = 'samples/reservation-app/fixed/app/ReservationRules.php';

    /**
     * デモで「回答 → 直す」を見せるとき、画面のお客様の回答と、サンプルの fixed/ で直した値が食い違わないこと。
     * 回答済みの仮置き（Q-002・Q-003）について、選んだ選択肢の値が fixed/ の定数になっているかを見る。
     */
    #[Test]
    public function お客様の回答がサンプルのfixedで直した値と合っている(): void
    {
        $this->seed(DatabaseSeeder::class);
        $fixed = (string) file_get_contents(base_path(self::FIXED_RULES));

        // 仮置きの番号 => [選んだ選択肢に入っているべき文字, fixed/ にあるべき行]
        $expected = [
            'Q-002' => ['10 時〜20 時', ['OPEN_HOUR = 10;', 'CLOSE_HOUR = 20;']],
            'Q-003' => ['60 日先まで', ['MAX_DAYS_AHEAD = 60;']],
        ];

        foreach ($expected as $code => [$option, $lines]) {
            $question = Kari::where('code', $code)->firstOrFail()->questions()->firstOrFail();
            $answer = Answer::where('question_id', $question->id)->firstOrFail();
            $this->assertSame($option, $answer->option?->body, "{$code} の選んだ選択肢");

            foreach ($lines as $line) {
                $this->assertStringContainsString($line, $fixed, "{$code} の fixed/ の値");
            }
        }
    }

    #[Test]
    public function demo_github_idsの人はダミーのプロジェクトのメンバーになる(): void
    {
        config(['demo.member_github_ids' => [424242]]);

        $this->seed(DatabaseSeeder::class);

        $user = User::where('github_id', 424242)->firstOrFail();
        $this->assertEqualsCanonicalizing(
            ['会議室の予約アプリ', '備品の貸し出し管理'],
            $user->projects()->pluck('name')->all(),
        );
    }

    #[Test]
    public function demo_github_idsが空ならダミーの2人だけ(): void
    {
        config(['demo.member_github_ids' => []]);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(2, User::count());
        $this->assertSame(2, Project::where('name', '会議室の予約アプリ')->firstOrFail()->members()->count());
    }
}

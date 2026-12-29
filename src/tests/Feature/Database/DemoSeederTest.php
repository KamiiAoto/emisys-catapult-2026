<?php

namespace Tests\Feature\Database;

use App\Enums\KariStatus;
use App\Models\Answer;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariStatusHistory;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use App\Support\AnswerLink;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesAnswerLink;
use Tests\TestCase;

/**
 * P1 #41：デモで何度でも同じ状態から始められるか（make demo = migrate:fresh --seed）。
 */
class DemoSeederTest extends TestCase
{
    use RefreshDatabase;
    use UsesAnswerLink;

    /** created_at・updated_at を持つ、シーダーが入れる表 */
    private const TIMESTAMPED_TABLES = ['users', 'projects', 'imports', 'karis', 'kari_locations', 'kari_status_histories', 'questions', 'question_options', 'answers', 'ai_requests'];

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

    /**
     * 発表の日など、シーダーを書いた日から 14 日（回答リンクの期限）より後に make demo しても、
     * 回答フォームで Q-001 の質問に答えられること。基準の日付を決め打ちにすると、期限切れになっていた。
     */
    #[Test]
    public function いつシードしてもq001の回答リンクを開ける(): void
    {
        $this->travelTo('2027-01-15 09:00:00');

        $this->seed(DatabaseSeeder::class);

        // 期限は、本物の 7-4 と同じく、送った時からちょうど 14 日（下の「12 日後」だけでは、短くなっても気づけない）
        foreach (Question::whereNotNull('sent_at')->get() as $question) {
            $this->assertEquals(
                $question->sent_at?->copy()->addDays(AnswerLink::EXPIRES_IN_DAYS),
                $question->answer_token_expires_at,
                "質問 {$question->id} の回答リンクの期限",
            );
        }

        $this->getAnswerForm('demo-token')->assertOk()->assertJsonCount(1, 'data.questions');

        // シードしてから 12 日たっても、まだ開ける（期限は、シードした前日に送った時から 14 日）
        $this->travel(AnswerLink::EXPIRES_IN_DAYS - 2)->days();
        $this->getAnswerForm('demo-token')->assertOk()->assertJsonCount(1, 'data.questions');
    }

    #[Test]
    public function 送信と回答と修正の時刻はシードした時より前(): void
    {
        $this->travelTo('2027-01-15 00:30:00');

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, Question::where('sent_at', '>', now())->count());
        foreach (self::TIMESTAMPED_TABLES as $table) {
            $this->assertSame(0, DB::table($table)->where('created_at', '>', now())->count(), "{$table}.created_at");
            $this->assertSame(0, DB::table($table)->where('updated_at', '>', now())->count(), "{$table}.updated_at");
        }

        // シードした後は、時刻を止めたままにしない（テストで動かした時刻に戻る）
        $this->assertEquals(Carbon::parse('2027-01-15 00:30:00'), now());
    }

    /**
     * 画面に出る「作った日」「送った日」「回答した日」の前後が、デモの流れと合っていること（P1 #140）。
     * 前は created_at にシードした時刻がそのまま入り、作った日が送った日より後に見えていた。
     */
    #[Test]
    public function 画面に出る時刻の前後がデモの流れと合っている(): void
    {
        $this->travelTo('2027-01-15 09:00:00');

        $this->seed(DatabaseSeeder::class);

        $import = Import::firstOrFail();
        $this->assertTrue($import->created_at?->lt(now()->startOfDay()), '取込みはシードした前日');

        foreach (Question::all() as $question) {
            $this->assertTrue($question->created_at?->gte($import->created_at), "質問 {$question->id} は取込みの後に作った");
            if ($question->sent_at !== null) {
                $this->assertTrue($question->created_at->lte($question->sent_at), "質問 {$question->id} は作ってから送った");
            }
        }

        foreach (Answer::all() as $answer) {
            $question = $answer->question;
            $answeredAt = KariStatusHistory::where('kari_id', $question->kari_id)
                ->where('to_status', KariStatus::Answered)->value('created_at');
            $this->assertTrue($answer->created_at?->gt($question->sent_at), '回答は送った後');
            $this->assertEquals(Carbon::parse($answeredAt), $answer->created_at, '回答の時刻は、履歴の「回答済み」と同じ');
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

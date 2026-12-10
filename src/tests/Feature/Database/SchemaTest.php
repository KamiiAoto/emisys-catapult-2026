<?php

namespace Tests\Feature\Database;

use App\Enums\KariStatus;
use App\Enums\QuestionStatus;
use App\Models\Answer;
use App\Models\GraphEdge;
use App\Models\GraphNode;
use App\Models\GraphRun;
use App\Models\Kari;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * D1 #12：docs/db.md の表と制約が、マイグレーションとダミーデータで守られているか。
 */
class SchemaTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function ダミーデータで仮置きの状態がひととおりそろう(): void
    {
        $this->seed(DatabaseSeeder::class);

        $project = Project::where('name', '会議室の予約アプリ')->firstOrFail();
        $this->assertSame(10, $project->karis()->count());
        $this->assertSame(2, $project->members()->count());
        $this->assertSame(10, $project->imports()->firstOrFail()->kariLocations()->count());

        $status = $project->karis()->pluck('status', 'code');
        $this->assertSame(KariStatus::Asked, $status['Q-001']);
        $this->assertSame(KariStatus::Answered, $status['Q-002']);
        $this->assertSame(KariStatus::Fixed, $status['Q-003']);
        $this->assertSame(KariStatus::Unasked, $status['Q-004']);

        // 状態を変えるたびに履歴が 1 行ある（import → question_sent → answered → manual）
        $fixed = Kari::where('code', 'Q-003')->firstOrFail();
        $this->assertSame(4, $fixed->statusHistories()->count());

        // Q-004 は AI の案の下書き。今の下書きに使っている AI 案をたどれる
        $draft = Kari::where('code', 'Q-004')->firstOrFail()->questions()->firstOrFail();
        $this->assertSame(QuestionStatus::Draft, $draft->status);
        $this->assertNotNull($draft->aiRequest?->input_hash);

        // まだ取り込んでいないプロジェクトもある
        $this->assertSame(0, Project::where('name', '備品の貸し出し管理')->firstOrFail()->imports()->count());
    }

    #[Test]
    public function githubのトークンは暗号化して保存し_配列にしても出ない(): void
    {
        $user = User::factory()->create(['github_token' => 'gho_secret']);

        $this->assertNotSame('gho_secret', DB::table('users')->where('id', $user->id)->value('github_token'));
        $this->assertSame('gho_secret', $user->fresh()?->github_token);
        $this->assertArrayNotHasKey('github_token', $user->toArray());
    }

    #[Test]
    public function メールのない開発者が何人いてもよい(): void
    {
        User::factory()->withoutEmail()->count(2)->create();

        $this->assertSame(2, User::whereNull('email')->count());
    }

    #[Test]
    public function 同じプロジェクトに同じ番号の仮置きは作れない(): void
    {
        $kari = Kari::factory()->create(['code' => 'Q-001']);

        $this->expectException(QueryException::class);
        Kari::factory()->create([
            'project_id' => $kari->project_id,
            'code' => 'Q-001',
            'first_import_id' => $kari->first_import_id,
        ]);
    }

    #[Test]
    public function 一つの質問に回答は一つまで(): void
    {
        $question = Question::factory()->create(['status' => QuestionStatus::Sent]);
        Answer::factory()->create(['question_id' => $question->id]);

        $this->expectException(QueryException::class);
        Answer::factory()->create(['question_id' => $question->id]);
    }

    #[Test]
    public function プロジェクトは消せない(): void
    {
        $kari = Kari::factory()->create();

        $this->expectException(QueryException::class);
        $kari->project()->firstOrFail()->delete();
    }

    #[Test]
    public function グラフの辺は別の地図の点と結べない(): void
    {
        $run = GraphRun::factory()->create();
        $other = GraphRun::factory()->create();
        $a = GraphNode::factory()->create(['graph_run_id' => $run->id]);
        $b = GraphNode::factory()->create(['graph_run_id' => $other->id]);

        $this->expectException(QueryException::class);
        GraphEdge::factory()->create([
            'graph_run_id' => $run->id,
            'source_node_id' => $a->id,
            'target_node_id' => $b->id,
        ]);
    }
}

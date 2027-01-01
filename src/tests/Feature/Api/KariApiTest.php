<?php

namespace Tests\Feature\Api;

use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Enums\QuestionStatus;
use App\Models\Answer;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsApiExample;
use Tests\TestCase;

/**
 * B3 #22：仮置きの一覧と詳細（docs/api.md 6-1・6-2）
 */
class KariApiTest extends TestCase
{
    use AssertsApiExample;
    use RefreshDatabase;

    // ---- 6-1 一覧 ----

    #[Test]
    public function ログインしていなければ_401(): void
    {
        $project = Project::factory()->create();

        $this->getJson("/api/projects/{$project->id}/karis")->assertUnauthorized();
        $this->getJson('/api/karis/1')->assertUnauthorized();
    }

    #[Test]
    public function ダミーデータの一覧は番号の順で_例と同じ形(): void
    {
        $this->seed();
        $taro = User::where('github_login', 'taro-dev')->firstOrFail();
        $project = Project::where('name', '会議室の予約アプリ')->firstOrFail();

        $response = $this->actingAs($taro)->getJson("/api/projects/{$project->id}/karis");

        $response->assertOk();
        $this->assertMatchesApiExample('karis/index', $response);
        $this->assertSame(
            ['Q-001', 'Q-002', 'Q-003', 'Q-004', 'Q-005', 'Q-006', 'Q-007', 'Q-008', 'Q-009', 'Q-010'],
            $response->json('data.*.code'),
        );
        $this->assertSame(['asked', 'answered', 'fixed', 'unasked'], array_slice($response->json('data.*.status'), 0, 4));
        $this->assertSame('Q-011', $response->json('meta.next_code'));
        // いちばん新しい質問（Q-004 は AI の案の下書き、Q-005 は質問なし）
        $this->assertSame('draft', $response->json('data.3.latest_question.status'));
        $this->assertNull($response->json('data.4.latest_question'));
        // 抜粋のハッシュは返さない
        $this->assertArrayNotHasKey('snippet_hash', $response->json('data.0.locations.0'));
    }

    #[Test]
    public function メンバーでなければ_403_無いプロジェクトは_404(): void
    {
        $project = Project::factory()->create();

        $this->actingAs(User::factory()->create())
            ->getJson("/api/projects/{$project->id}/karis")
            ->assertForbidden();
        $this->actingAs($this->memberOf($project))
            ->getJson('/api/projects/9999/karis')
            ->assertNotFound();
    }

    #[Test]
    public function 状態で絞り込める_カンマで複数(): void
    {
        [$me, $project] = $this->projectWithKaris([
            'Q-001' => KariStatus::Unasked,
            'Q-002' => KariStatus::Asked,
            'Q-003' => KariStatus::Answered,
            'Q-004' => KariStatus::Fixed,
        ]);

        $response = $this->actingAs($me)->getJson("/api/projects/{$project->id}/karis?status=asked,answered");

        $response->assertOk();
        $this->assertSame(['Q-002', 'Q-003'], $response->json('data.*.code'));
        // 次の番号は、絞り込みに関係なくプロジェクト全体から出す
        $this->assertSame('Q-005', $response->json('meta.next_code'));
    }

    #[Test]
    public function 番号か説明に含まれる文字で探せる_パーセントは文字として探す(): void
    {
        [$me, $project] = $this->projectWithKaris([
            'Q-001' => ['description' => '予約の単位は 30 分'],
            'Q-002' => ['description' => '料金の 50% にしている'],
            'Q-010' => ['description' => '問い合わせ先'],
        ]);
        $url = "/api/projects/{$project->id}/karis";

        $this->assertSame(['Q-010'], $this->actingAs($me)->getJson("{$url}?q=Q-010")->json('data.*.code'));
        $this->assertSame(['Q-001'], $this->actingAs($me)->getJson("{$url}?q=".urlencode('30 分'))->json('data.*.code'));
        $this->assertSame(['Q-002'], $this->actingAs($me)->getJson("{$url}?q=".urlencode('50%'))->json('data.*.code'));
        // _ や % を「何でも」の意味にしない（そうなると全部に当たる）
        $this->assertSame(['Q-002'], $this->actingAs($me)->getJson("{$url}?q=".urlencode('%'))->json('data.*.code'));
        $this->assertSame([], $this->actingAs($me)->getJson("{$url}?q=_")->json('data.*.code'));
    }

    #[Test]
    public function 警告ありで絞ると_警告の無い仮置きは出ない(): void
    {
        // 警告の付け方は K3（KariWarningsTest）。ここでは、警告の無い仮置きが絞り込みで消えることだけを見る
        [$me, $project] = $this->projectWithKaris(['Q-001' => KariStatus::Unasked]);

        $response = $this->actingAs($me)->getJson("/api/projects/{$project->id}/karis?warning=1");

        $response->assertOk();
        $this->assertSame([], $response->json('data'));
    }

    #[Test]
    public function 知らない状態や_warning_の形が違えば_422(): void
    {
        [$me, $project] = $this->projectWithKaris(['Q-001' => KariStatus::Unasked]);
        $url = "/api/projects/{$project->id}/karis";

        $this->actingAs($me)->getJson("{$url}?status=asked,closed")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
        $this->actingAs($me)->getJson("{$url}?warning=yes")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['warning']);
    }

    #[Test]
    public function 場所は_最後に見つかった成功した取込みの記録だけを返す(): void
    {
        $me = User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($me);
        $first = $this->import($project, ImportStatus::Succeeded);
        $second = $this->import($project, ImportStatus::Succeeded);
        $failed = $this->import($project, ImportStatus::Failed);

        // Q-001：2 回とも見つかった → 2 回目の記録だけ
        $kept = $this->kari($project, 'Q-001', $first);
        $this->location($kept, $first, 'app/A.php', 10);
        $this->location($kept, $second, 'app/A.php', 12);
        $this->location($kept, $failed, 'app/A.php', 99); // 失敗した取込みの記録は使わない
        // Q-002：1 回目にだけ見つかった（2 回目で消えた）→ 1 回目の記録（import_id が古い）
        $removed = $this->kari($project, 'Q-002', $first);
        $this->location($removed, $first, 'app/B.php', 5);
        // Q-003：2 回目で 2 か所（duplicate_code）→ どちらも、ファイルの順
        $duplicated = $this->kari($project, 'Q-003', $first);
        $this->location($duplicated, $second, 'public/z.js', 4);
        $this->location($duplicated, $second, 'app/C.php', 21);
        // Q-004：目印だけ消えた記録
        $markerOnly = $this->kari($project, 'Q-004', $second);
        $this->location($markerOnly, $second, 'app/D.php', 7, markerPresent: false);

        $data = $this->actingAs($me)->getJson("/api/projects/{$project->id}/karis")->assertOk()->json('data');

        $this->assertSame([[$second->id, 'app/A.php', 12]], $this->places($data[0]));
        $this->assertSame([[$first->id, 'app/B.php', 5]], $this->places($data[1]));
        $this->assertSame([[$second->id, 'app/C.php', 21], [$second->id, 'public/z.js', 4]], $this->places($data[2]));
        $this->assertFalse($data[3]['locations'][0]['marker_present']);
    }

    #[Test]
    public function 場所の記録が無い仮置きは_locations_が空(): void
    {
        // 警告にしか出てこない番号（docs/db.md §4 の 3）
        [$me, $project] = $this->projectWithKaris(['Q-001' => KariStatus::Unasked]);

        $response = $this->actingAs($me)->getJson("/api/projects/{$project->id}/karis");

        $this->assertSame([], $response->json('data.0.locations'));
    }

    #[Test]
    public function 次の番号は_無ければ_q001_使い切っていれば空(): void
    {
        $me = User::factory()->create();
        $empty = Project::factory()->create();
        $empty->members()->attach($me);
        [, $full] = $this->projectWithKaris(['Q-998' => KariStatus::Unasked, 'Q-999' => KariStatus::Unasked], $me);

        $this->assertSame('Q-001', $this->actingAs($me)->getJson("/api/projects/{$empty->id}/karis")->json('meta.next_code'));
        $this->assertSame('', $this->actingAs($me)->getJson("/api/projects/{$full->id}/karis")->json('meta.next_code'));
    }

    // ---- 6-2 詳細 ----

    #[Test]
    public function ダミーデータの詳細は例と同じ形(): void
    {
        $this->seed();
        $taro = User::where('github_login', 'taro-dev')->firstOrFail();

        foreach (['Q-001', 'Q-002', 'Q-003', 'Q-004', 'Q-005'] as $code) {
            $kari = Kari::where('code', $code)->firstOrFail();
            $response = $this->actingAs($taro)->getJson("/api/karis/{$kari->id}");

            $response->assertOk();
            $this->assertMatchesApiExample(['karis/show', 'karis/show-unanswered'], $response);
        }
    }

    #[Test]
    public function 詳細は質問と履歴を新しい順で返す(): void
    {
        $this->seed();
        $taro = User::where('github_login', 'taro-dev')->firstOrFail();
        // Q-003：送った → 回答が来た → 修正済みにした
        $kari = Kari::where('code', 'Q-003')->firstOrFail();

        $data = $this->actingAs($taro)->getJson("/api/karis/{$kari->id}")->assertOk()->json('data');

        $this->assertSame('fixed', $data['status']);
        $this->assertSame([
            ['answered', 'fixed', 'manual'],
            ['asked', 'answered', 'answered'],
            ['unasked', 'asked', 'question_sent'],
            [null, 'unasked', 'import'],
        ], array_map(fn (array $h) => [$h['from_status'], $h['to_status'], $h['cause']], $data['history']));
        // 自動で変わったとき（import・answered）は、変えた人が null。メモが無ければ ""
        $this->assertNull($data['history'][1]['changed_by']);
        $this->assertSame('開発 花子', $data['history'][0]['changed_by']['name']);
        $this->assertSame('回答どおりに直した', $data['history'][0]['note']);
        $this->assertSame('', $data['history'][3]['note']);
        $this->assertTrue($data['questions'][0]['answered']);
        $this->assertNotSame('', $data['reason']);
    }

    #[Test]
    public function 回答の無い質問は_answered_が_false_理由が未入力なら空文字(): void
    {
        [$me, $project] = $this->projectWithKaris(['Q-001' => KariStatus::Unasked]);
        $kari = $project->karis()->firstOrFail();
        $older = Question::factory()->create(['kari_id' => $kari->id, 'status' => QuestionStatus::Closed, 'created_at' => now()->subDay()]);
        Answer::factory()->create(['question_id' => $older->id]);
        $newer = Question::factory()->create(['kari_id' => $kari->id, 'status' => QuestionStatus::Draft]);

        $data = $this->actingAs($me)->getJson("/api/karis/{$kari->id}")->assertOk()->json('data');

        $this->assertSame([[$newer->id, false], [$older->id, true]], array_map(fn (array $q) => [$q['id'], $q['answered']], $data['questions']));
        $this->assertSame('', $data['reason']);
        $this->assertSame('', $data['alternatives']);
    }

    #[Test]
    public function 詳細はメンバーでなければ_403_無い仮置きは_404(): void
    {
        [$me, $project] = $this->projectWithKaris(['Q-001' => KariStatus::Unasked]);
        $kari = $project->karis()->firstOrFail();

        $this->actingAs(User::factory()->create())->getJson("/api/karis/{$kari->id}")->assertForbidden();
        $this->actingAs($me)->getJson('/api/karis/9999')->assertNotFound();
    }

    // ---- 手伝い ----

    private function memberOf(Project $project): User
    {
        $user = User::factory()->create();
        $project->members()->attach($user);

        return $user;
    }

    /**
     * 自分がメンバーのプロジェクトに、番号 => 状態（か属性）の仮置きを作る
     *
     * @param  array<string, KariStatus|array<string, mixed>>  $karis
     * @return array{0: User, 1: Project}
     */
    private function projectWithKaris(array $karis, ?User $me = null): array
    {
        $me ??= User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($me);
        $import = $this->import($project, ImportStatus::Succeeded);
        foreach ($karis as $code => $attributes) {
            $attributes = $attributes instanceof KariStatus ? ['status' => $attributes] : $attributes;
            $kari = $this->kari($project, $code, $import, $attributes);
            $kari->statusHistories()->create(['to_status' => $kari->status, 'cause' => KariStatusCause::Import]);
        }

        return [$me, $project];
    }

    private function import(Project $project, ImportStatus $status): Import
    {
        return Import::factory()->create(['project_id' => $project->id, 'status' => $status]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function kari(Project $project, string $code, Import $import, array $attributes = []): Kari
    {
        return Kari::factory()->create([
            'project_id' => $project->id,
            'code' => $code,
            'first_import_id' => $import->id,
            ...$attributes,
        ]);
    }

    private function location(Kari $kari, Import $import, string $file, int $line, bool $markerPresent = true): KariLocation
    {
        return KariLocation::factory()->create([
            'kari_id' => $kari->id,
            'import_id' => $import->id,
            'file_path' => $file,
            'line' => $line,
            'marker_present' => $markerPresent,
        ]);
    }

    /**
     * @param  array<string, mixed>  $kari
     * @return list<array{0: int, 1: string, 2: int}>
     */
    private function places(array $kari): array
    {
        return array_map(fn (array $l) => [$l['import_id'], $l['file_path'], $l['line']], $kari['locations']);
    }
}

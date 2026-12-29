<?php

namespace Tests\Feature\Api;

use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Models\Import;
use App\Models\Kari;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsApiExample;
use Tests\Concerns\UsesAnswerLink;
use Tests\TestCase;

/**
 * B2 #21：プロジェクトの一覧・作成・詳細（docs/api.md 5-1〜5-3）
 */
class ProjectApiTest extends TestCase
{
    use AssertsApiExample;
    use RefreshDatabase;
    use UsesAnswerLink;

    #[Test]
    public function ログインしていなければ_401(): void
    {
        $this->getJson('/api/projects')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    #[Test]
    public function 一覧は自分がメンバーのプロジェクトだけを新しい順で返す(): void
    {
        $me = User::factory()->create();
        $older = $this->projectOf($me, ['created_at' => now()->subDays(2)]);
        $newer = $this->projectOf($me, ['created_at' => now()->subDay()]);
        $this->projectOf(User::factory()->create()); // ほかの人だけのプロジェクト

        $response = $this->actingAs($me)->getJson('/api/projects');

        $response->assertOk();
        $this->assertSame([$newer->id, $older->id], $response->json('data.*.id'));
        $this->assertMatchesApiExample('projects/index', $response);
    }

    #[Test]
    public function 一覧のカードの数を返す(): void
    {
        $me = User::factory()->create();
        $project = $this->projectOf($me);
        $project->members()->attach(User::factory()->create());

        $failed = Import::factory()->create([
            'project_id' => $project->id,
            'status' => ImportStatus::Failed,
            'created_at' => now()->subHour(),
        ]);
        $succeeded = Import::factory()->create([
            'project_id' => $project->id,
            'status' => ImportStatus::Succeeded,
            'created_at' => now()->subDays(3),
        ]);
        Kari::factory()->count(2)->create(['project_id' => $project->id, 'first_import_id' => $succeeded->id]);
        Kari::factory()->create([
            'project_id' => $project->id,
            'first_import_id' => $succeeded->id,
            'status' => KariStatus::Answered,
        ]);

        $card = $this->actingAs($me)->getJson('/api/projects')->assertOk()->json('data.0');

        $this->assertSame(2, $card['member_count']);
        $this->assertSame(['unasked' => 2, 'asked' => 0, 'answered' => 1, 'fixed' => 0], $card['kari_counts']);
        // 失敗した取込み（$failed）のほうが新しいが、最後に「成功した」取込みの日時を返す
        $this->assertSame($succeeded->created_at->toIso8601String(), $card['last_imported_at']);
        $this->assertNotSame($failed->created_at->toIso8601String(), $card['last_imported_at']);
    }

    #[Test]
    public function まだ取り込んでいなければ_last_imported_at_は_null(): void
    {
        $me = User::factory()->create();
        $this->projectOf($me, ['description' => null, 'repository_url' => null]);

        $card = $this->actingAs($me)->getJson('/api/projects')->assertOk()->json('data.0');

        $this->assertNull($card['last_imported_at']);
        $this->assertSame('', $card['description']);
        $this->assertSame('', $card['repository_url']);
    }

    #[Test]
    public function 作ると_201_で作った人だけがメンバーに入る(): void
    {
        $me = User::factory()->create();

        $response = $this->actingAs($me)->postJson('/api/projects', [
            'name' => '会議室の予約アプリ',
            'description' => '社内の会議室を、空いている時間から予約するアプリ',
            'repository_url' => 'https://github.com/example/reservation-app',
        ]);

        $response->assertCreated();
        $this->assertMatchesApiExample('projects/show-not-imported', $response);
        $this->assertSame([$me->id], $response->json('data.members.*.id'));
        $this->assertSame($me->id, $response->json('data.created_by.id'));
        // お客様用の回答リンクは、作ったときにできている
        $this->getAnswerForm(self::answerTokenIn($response->json('data.answer_url')))
            ->assertOk()->assertJsonPath('data.project_name', '会議室の予約アプリ');
        $this->assertDatabaseHas('project_user', ['project_id' => $response->json('data.id'), 'user_id' => $me->id]);
    }

    #[Test]
    public function url_は_https_から始まり空白の無い物だけを受け付ける(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (['https://github.com/acme/reservation app', 'http://github.com/acme/app', 'ftp://example.com/app', 'github.com/acme/app'] as $url) {
            $this->postJson('/api/projects', ['name' => '会議室の予約アプリ', 'repository_url' => $url])
                ->assertUnprocessable()
                ->assertJsonPath('errors.repository_url', ['https:// から始まる URL を、空白を入れずに入力してください。']);
        }

        $this->assertDatabaseCount('projects', 0);
    }

    #[Test]
    public function 説明と_url_は省くと空文字で返る(): void
    {
        $me = User::factory()->create();

        $response = $this->actingAs($me)->postJson('/api/projects', ['name' => 'サンプル在庫管理']);

        $response->assertCreated();
        $this->assertSame('', $response->json('data.description'));
        $this->assertSame('', $response->json('data.repository_url'));
    }

    #[Test]
    public function 名前が無ければ_422(): void
    {
        $me = User::factory()->create();

        $this->actingAs($me)->postJson('/api/projects', ['name' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        $this->assertDatabaseCount('projects', 0);
    }

    #[Test]
    public function 詳細はメンバーなら_members_付きで返す(): void
    {
        $me = User::factory()->create();
        $project = $this->projectOf($me);
        $hanako = User::factory()->create();
        $project->members()->attach($hanako);
        Import::factory()->create(['project_id' => $project->id]);

        $response = $this->actingAs($me)->getJson("/api/projects/{$project->id}");

        $response->assertOk();
        $this->assertMatchesApiExample('projects/show', $response);
        $this->assertSame([$me->id, $hanako->id], $response->json('data.members.*.id'));
    }

    #[Test]
    public function 詳細はメンバーでなければ_403(): void
    {
        $project = $this->projectOf(User::factory()->create());

        $this->actingAs(User::factory()->create())
            ->getJson("/api/projects/{$project->id}")
            ->assertForbidden()
            ->assertJsonPath('message', 'This action is unauthorized.');
    }

    #[Test]
    public function 無いプロジェクトは_404(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson('/api/projects/999')
            ->assertNotFound();
    }

    /**
     * $user が作り、$user だけがメンバーのプロジェクト
     *
     * @param  array<string, mixed>  $attributes
     */
    private function projectOf(User $user, array $attributes = []): Project
    {
        $project = Project::factory()->create(['created_by' => $user->id] + $attributes);
        $project->members()->attach($user);

        return $project;
    }
}

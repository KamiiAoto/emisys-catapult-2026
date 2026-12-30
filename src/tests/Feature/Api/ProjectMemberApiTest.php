<?php

namespace Tests\Feature\Api;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsApiExample;
use Tests\TestCase;

/**
 * B2 #21：メンバーを足す（docs/api.md 5-4）
 * GitHub のユーザー名で足すときは、GitHub にその名前の今の持ち主の id を聞き、その id で探す（Issue #90）。
 * GitHub には実際には問い合わせない（Http::fake）
 */
class ProjectMemberApiTest extends TestCase
{
    use AssertsApiExample;
    use RefreshDatabase;

    private const URL = 'https://api.github.com/users/';

    private User $me;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        $this->me = User::factory()->create(['github_login' => 'me-dev']);
        $this->project = Project::factory()->create(['created_by' => $this->me->id]);
        $this->project->members()->attach($this->me);
    }

    /**
     * GitHub の今の持ち主を決める（名前 => id。null ならその名前の人はいない＝404）
     *
     * @param  array<string, int|null>  $owners
     */
    private function githubOwners(array $owners): void
    {
        Http::fake(function (Request $request) use ($owners) {
            $login = mb_strtolower(substr($request->url(), strlen(self::URL)));
            foreach ($owners as $name => $id) {
                if (mb_strtolower($name) === $login) {
                    return $id === null
                        ? Http::response(['message' => 'Not Found'], 404)
                        : Http::response(['id' => $id, 'login' => $name, 'type' => 'User']);
                }
            }

            return Http::response(['message' => 'Not Found'], 404);
        });
    }

    private function addByLogin(string $login): TestResponse
    {
        return $this->actingAs($this->me)
            ->postJson("/api/projects/{$this->project->id}/members", ['github_login' => $login]);
    }

    #[Test]
    public function github_のユーザー名で足すと_201_で足した人を返す(): void
    {
        $hanako = User::factory()->create(['github_login' => 'hanako-dev']);
        $this->githubOwners(['hanako-dev' => $hanako->github_id]);

        $response = $this->addByLogin('hanako-dev');

        $response->assertCreated();
        $this->assertMatchesApiExample('members/store', $response);
        $this->assertSame($hanako->id, $response->json('data.id'));
        $this->assertTrue($this->project->members()->whereKey($hanako->id)->exists());
    }

    #[Test]
    public function github_のユーザー名は大文字と小文字を区別しない(): void
    {
        // GitHub は大文字と小文字を区別せずに答える。DB は id で探すので、DB の名前の書き方にもよらない
        $hanako = User::factory()->create(['github_login' => 'Hanako-Dev']);
        $this->githubOwners(['Hanako-Dev' => $hanako->github_id]);

        $this->addByLogin('hanako-dev')
            ->assertCreated()
            ->assertJsonPath('data.id', $hanako->id);
    }

    #[Test]
    public function 足す人の_github_のトークンで問い合わせる(): void
    {
        $this->me->forceFill(['github_token' => 'gho_me'])->save();
        $hanako = User::factory()->create(['github_login' => 'hanako-dev']);
        $this->githubOwners(['hanako-dev' => $hanako->github_id]);

        $this->addByLogin('hanako-dev')->assertCreated();

        Http::assertSent(fn (Request $r) => $r->url() === self::URL.'hanako-dev'
            && $r->hasHeader('Authorization', 'Bearer gho_me'));
    }

    #[Test]
    public function 名前を変えた人は_db_の名前が古くても今の名前で足せる(): void
    {
        // A さんは taro から taro-new に名前を変えたが、まだ karitore にログインし直していない（DB は taro のまま）
        $taro = User::factory()->create(['github_login' => 'taro']);
        $this->githubOwners(['taro-new' => $taro->github_id, 'taro' => null]);

        $this->addByLogin('taro-new')
            ->assertCreated()
            ->assertJsonPath('data.id', $taro->id);
    }

    #[Test]
    public function 古い名前を別の人が取っていてまだログインしていなければ_422_でだれも足さない(): void
    {
        // A さんは taro から名前を変えた（DB は taro のまま）。taro は、karitore にいない C さん（id 777）が取った
        User::factory()->create(['github_login' => 'taro', 'github_id' => 111]);
        $this->githubOwners(['taro' => 777]);

        $this->addByLogin('taro')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['github_login' => 'まだこのアプリにログインしていません']);

        $this->assertSame(1, $this->project->members()->count());
    }

    #[Test]
    public function 古い名前で足すと名前を変えた人ではなく今の持ち主が足される(): void
    {
        // A さんは taro から名前を変えた（DB は taro のまま）。taro を取った B さんは、もうログインした（DB も taro）
        $oldTaro = User::factory()->create(['github_login' => 'taro', 'github_id' => 111]);
        $newTaro = User::factory()->create(['github_login' => 'Taro', 'github_id' => 222]);
        $this->githubOwners(['taro' => 222]);

        $this->addByLogin('taro')
            ->assertCreated()
            ->assertJsonPath('data.id', $newTaro->id);

        // DB に同じ名前の行が 2 つあっても、足されるのは今の持ち主の 1 人だけ
        $this->assertSame(2, $this->project->members()->count());
        $this->assertFalse($this->project->members()->whereKey($oldTaro->id)->exists());
    }

    #[Test]
    public function github_にその名前の人がいなければ_422(): void
    {
        $this->githubOwners([]);

        $this->addByLogin('nobody-here')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['github_login' => 'その名前の GitHub ユーザーは見つかりませんでした']);

        $this->assertSame(1, $this->project->members()->count());
    }

    #[Test]
    public function github_のユーザー名の形でなければ_github_に聞かずに_422(): void
    {
        foreach (['../repos/octocat/Hello-World', 'a.b', str_repeat('a', 40)] as $login) {
            $this->addByLogin($login)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['github_login' => '英数字とハイフン']);
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function github_に問い合わせられなければ_503_でだれも足さない(): void
    {
        $hanako = User::factory()->create(['github_login' => 'hanako-dev']);
        Http::fake([self::URL.'*' => Http::response(['message' => 'Server Error'], 500)]);

        $this->addByLogin('hanako-dev')
            ->assertStatus(503)
            ->assertExactJson(['message' => 'GitHub と通信できませんでした。少し待ってから、もう一度追加してください。']);

        $this->assertFalse($this->project->members()->whereKey($hanako->id)->exists());
    }

    #[Test]
    public function メールアドレスでも足せる(): void
    {
        $hanako = User::factory()->create(['email' => 'hanako@example.com']);

        $this->actingAs($this->me)
            ->postJson("/api/projects/{$this->project->id}/members", ['email' => 'hanako@example.com'])
            ->assertCreated()
            ->assertJsonPath('data.id', $hanako->id);

        Http::assertNothingSent();
    }

    #[Test]
    public function 両方送ったら_422(): void
    {
        User::factory()->create(['github_login' => 'hanako-dev', 'email' => 'hanako@example.com']);

        $this->actingAs($this->me)
            ->postJson("/api/projects/{$this->project->id}/members", [
                'github_login' => 'hanako-dev',
                'email' => 'hanako@example.com',
            ])
            ->assertUnprocessable();

        $this->assertSame(1, $this->project->members()->count());
        Http::assertNothingSent();
    }

    #[Test]
    public function どちらも無ければ_422(): void
    {
        $this->actingAs($this->me)
            ->postJson("/api/projects/{$this->project->id}/members", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['github_login', 'email']);
    }

    #[Test]
    public function まだログインしたことがない人は送った方の項目名で_422(): void
    {
        $this->githubOwners(['nobody' => 123456]);

        $this->addByLogin('nobody')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['github_login']);

        $this->actingAs($this->me)
            ->postJson("/api/projects/{$this->project->id}/members", ['email' => 'nobody@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    #[Test]
    public function もうメンバーの人は_422(): void
    {
        $this->githubOwners(['me-dev' => $this->me->github_id]);

        $this->addByLogin('me-dev')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['github_login' => 'もうメンバーです']);
    }

    #[Test]
    public function メンバーでない人は中身が正しくなくても_403(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson("/api/projects/{$this->project->id}/members", [])
            ->assertForbidden()
            ->assertJsonPath('message', 'This action is unauthorized.');
    }

    #[Test]
    public function メンバーでない人には_github_に問い合わせない(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson("/api/projects/{$this->project->id}/members", ['github_login' => 'hanako-dev'])
            ->assertForbidden();

        Http::assertNothingSent();
    }
}

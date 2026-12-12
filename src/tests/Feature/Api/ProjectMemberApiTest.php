<?php

namespace Tests\Feature\Api;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsApiExample;
use Tests\TestCase;

/**
 * B2 #21：メンバーを足す（docs/api.md 5-4）
 */
class ProjectMemberApiTest extends TestCase
{
    use AssertsApiExample;
    use RefreshDatabase;

    private User $me;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->me = User::factory()->create();
        $this->project = Project::factory()->create(['created_by' => $this->me->id]);
        $this->project->members()->attach($this->me);
    }

    #[Test]
    public function github_のユーザー名で足すと_201_で足した人を返す(): void
    {
        $hanako = User::factory()->create(['github_login' => 'hanako-dev']);

        $response = $this->actingAs($this->me)
            ->postJson("/api/projects/{$this->project->id}/members", ['github_login' => 'hanako-dev']);

        $response->assertCreated();
        $this->assertMatchesApiExample('members/store', $response);
        $this->assertSame($hanako->id, $response->json('data.id'));
        $this->assertTrue($this->project->members()->whereKey($hanako->id)->exists());
    }

    #[Test]
    public function github_のユーザー名は大文字と小文字を区別しない(): void
    {
        $hanako = User::factory()->create(['github_login' => 'Hanako-Dev']);

        $this->actingAs($this->me)
            ->postJson("/api/projects/{$this->project->id}/members", ['github_login' => 'hanako-dev'])
            ->assertCreated()
            ->assertJsonPath('data.id', $hanako->id);
    }

    #[Test]
    public function 同じユーザー名の人が_2_人以上いたら足さずに_422(): void
    {
        // A さんが taro から名前を変え、B さんが Taro を取った。A さんが次にログインするまでは、2 行とも taro のまま
        $oldTaro = User::factory()->create(['github_login' => 'taro', 'email' => 'old-taro@example.com']);
        User::factory()->create(['github_login' => 'Taro']);

        $this->actingAs($this->me)
            ->postJson("/api/projects/{$this->project->id}/members", ['github_login' => 'taro'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['github_login' => 'メールアドレスで足してください']);

        $this->assertSame(1, $this->project->members()->count());

        // メールアドレスなら 1 人に決まるので、足せる
        $this->actingAs($this->me)
            ->postJson("/api/projects/{$this->project->id}/members", ['email' => 'old-taro@example.com'])
            ->assertCreated()
            ->assertJsonPath('data.id', $oldTaro->id);
    }

    #[Test]
    public function メールアドレスでも足せる(): void
    {
        $hanako = User::factory()->create(['email' => 'hanako@example.com']);

        $this->actingAs($this->me)
            ->postJson("/api/projects/{$this->project->id}/members", ['email' => 'hanako@example.com'])
            ->assertCreated()
            ->assertJsonPath('data.id', $hanako->id);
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
        $this->actingAs($this->me)
            ->postJson("/api/projects/{$this->project->id}/members", ['github_login' => 'nobody'])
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
        $this->actingAs($this->me)
            ->postJson("/api/projects/{$this->project->id}/members", ['github_login' => $this->me->github_login])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['github_login']);
    }

    #[Test]
    public function メンバーでない人は中身が正しくなくても_403(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson("/api/projects/{$this->project->id}/members", [])
            ->assertForbidden()
            ->assertJsonPath('message', 'This action is unauthorized.');
    }
}

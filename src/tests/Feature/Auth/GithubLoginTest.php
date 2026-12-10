<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Auth\GithubLoginController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as GithubUser;
use Mockery;
use Tests\TestCase;

// GitHub でログインする（docs/api.md 4-1・4-2）。GitHub の返事はテストの中で偽物にする。
class GithubLoginTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function fakeGithubUser(array $attributes = []): void
    {
        $github = (new GithubUser)->map(array_merge([
            'id' => 1234,
            'nickname' => 'taro-dev',
            'name' => '開発 太郎',
            'email' => 'taro@example.com',
        ], $attributes))->setToken('gho_secret_token');

        Socialite::shouldReceive('driver->user')->andReturn($github);
    }

    public function test_redirect_asks_github_for_repo_and_email_scopes(): void
    {
        config(['services.github.client_id' => 'test-client']);

        $response = $this->get('/auth/github');

        $response->assertRedirect();
        $url = $response->headers->get('Location');
        $this->assertStringStartsWith('https://github.com/login/oauth/authorize', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        // GitHub の scope はカンマ区切り
        $this->assertEqualsCanonicalizing(GithubLoginController::SCOPES, explode(',', $query['scope']));
    }

    public function test_first_login_creates_user_and_logs_in(): void
    {
        $this->fakeGithubUser();

        $this->get('/auth/github/callback')->assertRedirect('/projects');

        $user = User::sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame(1234, $user->github_id);
        $this->assertSame('開発 太郎', $user->name);
        $this->assertSame('taro@example.com', $user->email);
        $this->assertSame('taro-dev', $user->github_login);
        $this->assertSame('gho_secret_token', $user->github_token);
        // DB には暗号化して保存する
        $this->assertDatabaseMissing('users', ['github_token' => 'gho_secret_token']);
    }

    public function test_next_login_finds_same_user_and_overwrites_github_values(): void
    {
        $user = User::factory()->create(['github_id' => 1234, 'name' => '古い名前', 'github_login' => 'old-login']);
        $this->fakeGithubUser(['nickname' => 'new-login', 'name' => '新しい名前']);

        $this->get('/auth/github/callback')->assertRedirect('/projects');

        $this->assertSame(1, User::count());
        $user->refresh();
        $this->assertSame('新しい名前', $user->name);
        $this->assertSame('new-login', $user->github_login);
        $this->assertAuthenticatedAs($user);
    }

    public function test_empty_display_name_uses_login_and_missing_email_is_null(): void
    {
        $this->fakeGithubUser(['name' => null, 'email' => null]);

        $this->get('/auth/github/callback')->assertRedirect('/projects');

        $user = User::sole();
        $this->assertSame('taro-dev', $user->name);
        $this->assertNull($user->email);
    }

    public function test_email_left_on_another_users_row_is_cleared_and_login_succeeds(): void
    {
        // A さんが GitHub でメールを手放し、B さんがそのメールで初めてログインする。
        // GitHub の確かめ済みのメールは 1 つのアカウントにしか付かないので、A さんの行に残るメールは古い。
        $old = User::factory()->create(['github_id' => 1, 'email' => 'taro@example.com']);
        $this->fakeGithubUser(['id' => 2]);

        $this->get('/auth/github/callback')->assertRedirect('/projects');

        $new = User::where('github_id', 2)->sole();
        $this->assertAuthenticatedAs($new);
        $this->assertSame('taro@example.com', $new->email);
        $this->assertNull($old->fresh()?->email);
    }

    public function test_existing_user_can_take_over_email_left_on_another_users_row(): void
    {
        $me = User::factory()->create(['github_id' => 1234, 'email' => 'me-old@example.com']);
        $other = User::factory()->create(['github_id' => 1, 'email' => 'taro@example.com']);
        $this->fakeGithubUser();

        $this->get('/auth/github/callback')->assertRedirect('/projects');

        $this->assertSame('taro@example.com', $me->fresh()?->email);
        $this->assertNull($other->fresh()?->email);
    }

    public function test_failed_or_denied_login_goes_back_to_login_page(): void
    {
        Socialite::shouldReceive('driver->user')->andThrow(new InvalidStateException);

        $this->get('/auth/github/callback?error=access_denied')->assertRedirect('/login?error=github');

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}

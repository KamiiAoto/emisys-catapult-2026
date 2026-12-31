<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\AssertsApiExample;
use Tests\TestCase;

// ログイン中の人・ログアウト（docs/api.md 4-3・4-4）
class SessionTest extends TestCase
{
    use AssertsApiExample, RefreshDatabase;

    public function test_me_returns_logged_in_user_without_token(): void
    {
        $user = User::factory()->create(['github_token' => 'gho_secret_token']);

        $response = $this->actingAs($user)->getJson('/api/me');

        $response->assertOk()->assertJsonPath('data.id', $user->id);
        $this->assertMatchesApiExample('auth/me', $response);
        $this->assertStringNotContainsString('gho_secret_token', $response->getContent());
    }

    public function test_me_returns_empty_string_when_email_is_missing(): void
    {
        $user = User::factory()->create(['email' => null]);

        $this->actingAs($user)->getJson('/api/me')->assertOk()->assertJsonPath('data.email', '');
    }

    public function test_api_returns_401_when_not_logged_in(): void
    {
        $this->getJson('/api/me')->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
        $this->postJson('/api/logout')->assertUnauthorized();
        // Accept: application/json を付けずに開いても（ブラウザで直接開くなど）、移さずに 401 の JSON
        $this->get('/api/me')->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_bearer_header_without_login_returns_401_not_500(): void
    {
        // トークンは発行しないので、Authorization: Bearer を付けられても 401 にする（壊し役のレビューで 500 だった）
        foreach (['abc', '1|abc'] as $token) {
            $this->withToken($token)->getJson('/api/me')
                ->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
            $this->withToken($token)->get('/api/me')->assertUnauthorized();
            $this->withToken($token)->postJson('/api/logout')->assertUnauthorized();
        }
    }

    public function test_logout_ends_session(): void
    {
        $user = User::factory()->create();

        // 画面（SANCTUM_STATEFUL_DOMAINS）から呼んだときだけセッションが付く
        $this->actingAs($user)
            ->withHeader('Referer', 'http://localhost:8080/projects')
            ->postJson('/api/logout')
            ->assertNoContent();

        $this->assertGuest('web');
    }

    public function test_期限の切れたセッションが残っていても_頼みの中では片付けない(): void
    {
        // 片付けると、同じ時に来た別の頼みとぶつかって、まれに 500 になる（#250。config/session.php の lottery）。
        // lottery は [当たりの数, 何回のうち]。「何回のうち」を 1 にして、当たりがあれば必ず片付ける形で試す（たまたま通るのを防ぐ）
        config(['session.driver' => 'database', 'session.lottery.1' => 1]);
        DB::table('sessions')->insert(['id' => 'expired', 'payload' => '', 'last_activity' => 0]);

        $this->get('/sanctum/csrf-cookie')->assertNoContent();

        // 期限の切れた行と、今の頼みが足した行。片付けていれば 1 行になる
        $this->assertDatabaseCount('sessions', 2);
    }
}

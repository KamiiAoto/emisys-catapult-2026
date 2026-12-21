<?php

namespace Tests\Feature\Services;

use App\Exceptions\GithubUnavailableException;
use App\Models\User;
use App\Services\GithubUserLookup;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// GitHub のユーザー名から今の持ち主の id を調べる部品（Issue #90）。GitHub には実際には問い合わせない
class GithubUserLookupTest extends TestCase
{
    private const URL = 'https://api.github.com/users/';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function lookup(string $login, ?string $token = 'actor-token'): ?int
    {
        // DB に保存しなくてよいので make で作る（トークンは暗号化の cast を通る）
        $actor = User::factory()->make(['github_token' => $token]);

        return app(GithubUserLookup::class)->currentId($login, $actor);
    }

    public function test_returns_current_owner_id_using_actors_token(): void
    {
        Http::fake([self::URL.'octocat' => Http::response(['id' => 583231, 'login' => 'octocat', 'type' => 'User'])]);

        $this->assertSame(583231, $this->lookup('octocat'));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === self::URL.'octocat'
            && $r->hasHeader('Authorization', 'Bearer actor-token')
            && $r->hasHeader('X-GitHub-Api-Version', '2022-11-28'));
    }

    public function test_returns_null_when_no_github_user_has_the_name(): void
    {
        Http::fake([self::URL.'*' => Http::response(['message' => 'Not Found'], 404)]);

        $this->assertNull($this->lookup('nobody-here'));
    }

    public function test_asks_without_token_when_actor_has_none(): void
    {
        Http::fake([self::URL.'*' => Http::response(['id' => 1, 'type' => 'User'])]);

        $this->assertSame(1, $this->lookup('octocat', null));
        $this->assertSame(1, $this->lookup('octocat', ''));

        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $r) => $r->hasHeader('Authorization'));
    }

    public function test_retries_without_token_when_token_is_rejected(): void
    {
        // 期限切れ・取り消し済みのトークンは 401。トークンなしで聞き直す
        Http::fake(fn (Request $r) => $r->hasHeader('Authorization')
            ? Http::response(['message' => 'Bad credentials'], 401)
            : Http::response(['id' => 42, 'type' => 'User']));

        $this->assertSame(42, $this->lookup('octocat'));

        Http::assertSentCount(2);
    }

    public function test_throws_when_still_unauthorized_after_retry(): void
    {
        Http::fake([self::URL.'*' => Http::response(['message' => 'Bad credentials'], 401)]);

        $this->expectException(GithubUnavailableException::class);
        try {
            $this->lookup('octocat');
        } finally {
            Http::assertSentCount(2);
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public static function failingStatuses(): array
    {
        return [
            '回数の上限（403）' => [403],
            '回数の上限（429）' => [429],
            'GitHub の障害（500）' => [500],
            'GitHub の障害（503）' => [503],
        ];
    }

    #[DataProvider('failingStatuses')]
    public function test_throws_when_github_fails(int $status): void
    {
        Http::fake([self::URL.'*' => Http::response(['message' => 'error'], $status)]);

        $this->expectException(GithubUnavailableException::class);
        $this->lookup('octocat');
    }

    public function test_throws_when_github_is_unreachable(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $this->expectException(GithubUnavailableException::class);
        $this->lookup('octocat');
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function malformedBodies(): array
    {
        return [
            'id が文字列' => [['id' => '583231', 'type' => 'User']],
            'id が 0' => [['id' => 0, 'type' => 'User']],
            'id が負' => [['id' => -1, 'type' => 'User']],
            'id が小数' => [['id' => 1.5, 'type' => 'User']],
            'id が無い' => [['type' => 'User']],
            'type が無い' => [['id' => 583231]],
            'type が null' => [['id' => 583231, 'type' => null]],
            'type が知らない値' => [['id' => 583231, 'type' => 'Robot']],
            'type が小文字' => [['id' => 583231, 'type' => 'user']],
            '組織でも id が 0' => [['id' => 0, 'type' => 'Organization']],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('malformedBodies')]
    public function test_throws_when_response_is_malformed(array $body): void
    {
        // 「いない」（null → 422）と分け、GitHub の返事を読めなかった（503）として扱う
        Http::fake([self::URL.'*' => Http::response($body)]);

        $this->expectException(GithubUnavailableException::class);
        $this->lookup('octocat');
    }

    public function test_accepts_id_of_one(): void
    {
        Http::fake([self::URL.'*' => Http::response(['id' => 1, 'type' => 'User'])]);

        $this->assertSame(1, $this->lookup('octocat'));
    }

    public function test_throws_when_response_is_cut_off_after_error_status(): void
    {
        // 503 などの返事が本文の途中で切れた・止まったとき、Laravel は RequestException を投げる
        Http::fake(fn () => throw new RequestException(new Response(new Psr7Response(503))));

        $this->expectException(GithubUnavailableException::class);
        $this->lookup('octocat');
    }

    public function test_returns_null_for_organization(): void
    {
        // /users/{名前} は組織にも答える。組織はメンバーにできる人ではない
        Http::fake([self::URL.'github' => Http::response(['id' => 9919, 'login' => 'github', 'type' => 'Organization'])]);

        $this->assertNull($this->lookup('github'));
    }

    public function test_returns_null_for_bot(): void
    {
        // Bot も人ではないので、組織と同じく「いない」
        Http::fake([self::URL.'some-bot' => Http::response(['id' => 41898282, 'type' => 'Bot'])]);

        $this->assertNull($this->lookup('some-bot'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function namesGithubCannotHave(): array
    {
        return [
            // `..` は通信の途中で https://api.github.com/ に読み替えられる（本物の GitHub で 200 が返る）
            '..' => ['..'],
            '.' => ['.'],
            '空' => [''],
            'スラッシュ' => ['a/../../repos/x'],
            '?' => ['a?b=1'],
            '下線' => ['a_b'],
            '全角' => ['ａｂｃ'],
            '40 字' => [str_repeat('a', 40)],
        ];
    }

    #[DataProvider('namesGithubCannotHave')]
    public function test_returns_null_without_asking_for_names_github_cannot_have(string $login): void
    {
        Http::fake();

        $this->assertNull($this->lookup($login));

        Http::assertNothingSent();
    }

    public function test_asks_for_39_character_name_with_hyphens(): void
    {
        $login = 'a-'.str_repeat('b', 36).'-';
        Http::fake([self::URL.$login => Http::response(['id' => 7, 'type' => 'User'])]);

        $this->assertSame(39, strlen($login));
        $this->assertSame(7, $this->lookup($login));
    }
}

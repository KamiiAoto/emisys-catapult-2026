<?php

namespace App\Services;

use App\Exceptions\GithubUnavailableException;
use App\Models\User;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * GitHub のユーザー名から、その名前の今の持ち主の id を調べる（Issue #90）。
 * GitHub ではユーザー名を変えられ、空いた古い名前を別の人が取れる。DB の github_login は
 * 次のログインまで古いままなので、名前で人を決めるときは、ここで今の持ち主の id を聞く。
 */
class GithubUserLookup
{
    /**
     * GitHub のユーザー名の形（英数字とハイフン、39 字まで）。
     * これに合わない名前の人は GitHub にいない。`..` などを URL に入れると、
     * 通信の途中で別の URL（https://api.github.com/ など）に読み替えられるので、聞く前に止める。
     */
    private const LOGIN_PATTERN = '/\A[A-Za-z0-9-]{1,39}\z/';

    /**
     * /users/{名前} が答える、人でないアカウントの type。メンバーにできないので「いない」（null）と同じに扱う
     */
    private const NOT_A_PERSON = ['Organization', 'Bot'];

    /**
     * @param  User  $actor  問い合わせる人（メンバーを足す人）。その人のトークンで聞く
     * @return int|null 今の持ち主の id。GitHub にその名前の人（組織ではなく個人）がいなければ null
     *
     * @throws GithubUnavailableException GitHub に問い合わせられなかったとき
     */
    public function currentId(string $login, User $actor): ?int
    {
        if (preg_match(self::LOGIN_PATTERN, $login) !== 1) {
            return null;
        }

        $token = $actor->github_token;
        $response = $this->request($login, filled($token) ? $token : null);

        // トークンが期限切れ・取り消し済み（401）のときは、トークンなしで聞き直す
        // （2026-12-11 の決定。トークンなしは IP ごとに 1 時間 60 回まで）
        if ($response->status() === 401 && filled($token)) {
            $response = $this->request($login, null);
        }

        if ($response->status() === 404) {
            return null;
        }

        $id = $response->successful() ? $response->json('id') : null;
        $type = $response->json('type');
        if (! is_int($id) || $id < 1 || ! in_array($type, ['User', ...self::NOT_A_PERSON], true)) {
            // 403・429（回数の上限）・5xx、または 200 でも id が正の整数でない・type が無いか知らない値。
            // 知らない type を「いない」とすると、GitHub の返事が変わったときに、いる人を 422 で断ってしまう
            throw new GithubUnavailableException("GitHub のユーザーを調べられませんでした（HTTP {$response->status()}）");
        }

        return $type === 'User' ? $id : null;
    }

    private function request(string $login, ?string $token): Response
    {
        $http = Http::acceptJson()
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
            ->timeout(5);
        if ($token !== null) {
            $http = $http->withToken($token);
        }

        try {
            return $http->get('https://api.github.com/users/'.$login);
        } catch (HttpClientException $e) {
            // つながらない（ConnectionException）だけでなく、返事の途中で切れた・止まったとき
            // （RequestException。503・404・401 の本文が届き切らなかった）も、問い合わせられなかったと扱う
            throw new GithubUnavailableException('GitHub に問い合わせられませんでした', previous: $e);
        }
    }
}

<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GithubProvider;
use Laravel\Socialite\Two\User as GithubUser;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;
use Throwable;

/**
 * GitHub でログインする（docs/api.md 4-1・4-2、docs/db.md §7）。
 * ブラウザが GitHub へ移って戻ってくる流れなので、JSON は返さず画面の URL へ移す。
 */
class GithubLoginController extends Controller
{
    /**
     * GitHub に求める権限。repo は非公開のリポジトリを読むため（取込み K2 が使う）、
     * user:email は確かめ済みのメールを読むため（2026-12-09 の決定）。
     * repo は書き込みもできる権限だが、このトークンで GitHub に書き込む処理は作らない。
     */
    public const SCOPES = ['repo', 'user:email'];

    public function redirect(): SymfonyRedirectResponse
    {
        /** @var GithubProvider $github */
        $github = Socialite::driver('github');

        return $github->scopes(self::SCOPES)->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        try {
            /** @var GithubUser $github */
            $github = Socialite::driver('github')->user();
        } catch (Throwable $e) {
            // 許可しなかった（?error=access_denied）・state が合わない・GitHub に届かない、など
            report($e);

            return redirect('/login?error=github');
        }

        $login = (string) $github->getNickname();
        $email = $github->getEmail();

        // 初めての人が同時にログインすると、MySQL ではデッドロック（メールを空にする所のギャップロック）や、
        // 同じ github_id の行を同時に作る重複が起きる。どちらもやり直せば通るので、3 回まで試す
        // （デッドロックは DB::transaction が自分でやり直す。重複は外の retry で、新しく読み直してやり直す）
        $user = retry(3, fn () => DB::transaction(function () use ($github, $login, $email) {
            // GitHub の確かめ済みのメールは 1 つのアカウントにしか付かない。ほかの人の行に同じメールが
            // 残っていたら、その人が GitHub で手放した古いメールなので空にする（users.email は一意。
            // その人は次のログインで今のメールに上書きされる）
            if ($email !== null) {
                User::where('email', $email)->where('github_id', '!=', $github->getId())->update(['email' => null]);
            }

            $user = User::firstOrNew(['github_id' => $github->getId()]);
            $user->fill([
                // GitHub の表示名は空のことがあるので、そのときはユーザー名にする（name は空にできない）
                'name' => filled($github->getName()) ? $github->getName() : $login,
                // 確かめ済みの主なメール（Socialite が user:email の権限で探す）。null のときは、
                // メールが無い人か、GitHub の /user/emails が失敗した（Socialite は失敗を null にする）かを
                // 見分けられないので、前に保存したメールを残す。初めての人は null のまま
                'email' => $email ?? $user->email,
                'github_login' => $login,
                'github_token' => $github->token,
            ])->save();

            return $user;
        }, 3), 0, fn (Throwable $e) => $e instanceof UniqueConstraintViolationException);

        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/projects');
    }
}

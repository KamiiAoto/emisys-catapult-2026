<?php

use App\Http\Controllers\Auth\GithubLoginController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::view('/', 'app');

// GitHub でログインする（docs/api.md 4-1・4-2）。ブラウザがページごと移るので /api ではない。
Route::get('/auth/github', [GithubLoginController::class, 'redirect']);
Route::get('/auth/github/callback', [GithubLoginController::class, 'callback']);

// どのルートにも当たらなかった URL（/projects・/karis/1 など、画面の URL）には、Vue を読み込むページを返す。
// どの画面を出すかは Vue の側（resources/js/router.js）で決める。
// fallback はほかのルートを全部見た後に使われるので、ほかのルートはこれより下に書いてもよい。
// /api・/auth・/sanctum の下は画面ではないので、見つからない（404）のままにする。
Route::fallback(function (Request $request) {
    abort_if($request->is('api', 'api/*', 'auth', 'auth/*', 'sanctum', 'sanctum/*'), 404);

    return view('app');
});

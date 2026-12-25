<?php

use App\Http\Controllers\Auth\GithubLoginController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::view('/', 'app');

// GitHub でログインする（docs/api.md 4-1・4-2）。ブラウザがページごと移るので /api ではない。
Route::get('/auth/github', [GithubLoginController::class, 'redirect']);
Route::get('/auth/github/callback', [GithubLoginController::class, 'callback']);

// お客様の回答ページ（/answer#文字）。セッションは、回答を送る前に /sanctum/csrf-cookie で始まる
Route::view('/answer', 'app')->withoutMiddleware('web');
// 前の形の URL（/answer/文字。#244 でやめた）と、途中のアプリが「#」を %23 に変えた URL。使えないが、文字は今も生きているので、
// セッションを使わない：使うと、開いた URL が sessions の表に平文で残る（下の fallback はセッションを使う）
Route::view('/answer{old}', 'app', status: 404)->where('old', '[/#].*')->withoutMiddleware('web');
// 前の形の API。切り替えの前から開いていた画面は、404 なら「このリンクは使用できなくなりました」と出す。今の 8-2 は api.php が先に受ける
Route::any('/api/answer/{old}', fn () => abort(404))->where('old', '.*')->withoutMiddleware('web');

// どのルートにも当たらなかった URL（/projects・/karis/1 など、画面の URL）には、Vue を読み込むページを返す。
// どの画面を出すかは Vue の側（resources/js/router.js）で決める。
// fallback はほかのルートを全部見た後に使われるので、ほかのルートはこれより下に書いてもよい。
// /api・/auth・/sanctum の下は画面ではないので、見つからない（404）のままにする。
Route::fallback(function (Request $request) {
    abort_if($request->is('api', 'api/*', 'auth', 'auth/*', 'sanctum', 'sanctum/*'), 404);

    return view('app');
});

<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // 画面（localhost:8080 など SANCTUM_STATEFUL_DOMAINS のアドレス）からの API は、セッションのクッキーでログインを見る
        $middleware->statefulApi();
        // ログインしていないとき、API は移さずに 401 の JSON を返す（docs/api.md 1章）。
        // 画面の URL は Vue の側（router.js）がログイン画面へ戻すので、サーバに名前付きの login ルートは無い。
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api', 'api/*') ? null : '/login');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

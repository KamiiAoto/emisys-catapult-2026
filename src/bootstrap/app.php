<?php

use App\Support\AnswerLink;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

$app = Application::configure(basePath: dirname(__DIR__))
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

// Laravel Cloud の例外報告は、リクエストのヘッダーも送る。お客様の回答リンクの文字が残らないように、伏せるヘッダーに足す（#36）。
// 報告の準備は HandleExceptions の直後に済むので、その前に入れる。指定すると既定の一覧は使われないため、既定の 5 つも並べる
$app->beforeBootstrapping(HandleExceptions::class, function (Application $app): void {
    $config = $app['config']->get('_cloud.exceptions');
    if (is_array($config)) {
        $headers = $config['redact_headers'] ?? ['Authorization', 'Cookie', 'Proxy-Authorization', 'X-CSRF-TOKEN', 'X-XSRF-TOKEN'];
        $app['config']->set('_cloud.exceptions.redact_headers', [...$headers, AnswerLink::HEADER]);
    }
});

return $app;

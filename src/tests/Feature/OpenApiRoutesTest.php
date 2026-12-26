<?php

namespace Tests\Feature;

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route as Routes;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ログインなしで呼べる API が、気づかないうちに増えないようにする（O3 #36）。
 * わざと増やすときは、下の一覧と docs/deploy.md の「安全対策の確認」を直す
 */
class OpenApiRoutesTest extends TestCase
{
    #[Test]
    public function ログインなしで呼べる_api_は_お客様の回答だけ(): void
    {
        $open = collect(Routes::getRoutes()->getRoutes())
            ->filter(fn (Route $route) => $route->uri() === 'api' || str_starts_with($route->uri(), 'api/'))
            // withoutMiddleware で外した物も見つけるために、実際に動くミドルウェアの一覧で見る
            ->reject(fn (Route $route) => in_array(Authenticate::class.':sanctum', Routes::gatherRouteMiddleware($route), true))
            // 今ある URL にメソッドだけを足した物も見つけるために、メソッドは全部並べる
            ->map(fn (Route $route) => implode('|', $route->methods()).' '.$route->uri())
            ->sort()->values()->all();

        $this->assertSame([
            'GET|HEAD api/answer',
            // 前の形の URL。どのメソッドでも、いつも 404（routes/web.php の Route::any）
            implode('|', Router::$verbs).' api/answer/{old}',
            'POST api/answer/questions/{question}',
        ], $open);
    }
}

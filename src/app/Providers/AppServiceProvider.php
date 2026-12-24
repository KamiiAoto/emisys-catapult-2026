<?php

namespace App\Providers;

use App\Ai\QuestionGenerator;
use App\Ai\QuestionGeneratorFactory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // 質問案の AI。設定がそろっていなければ外へ送らない実装になる（config/ai.php）
        $this->app->bind(QuestionGenerator::class, fn () => QuestionGeneratorFactory::make((array) config('ai'), (int) Auth::id()));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // ログインはセッションのクッキーだけで、API トークンは発行しない（docs/api.md 4章）。
        // Authorization: Bearer を付けられても、無いトークンの表を探しに行かず 401 にする。
        Sanctum::getAccessTokenFromRequestUsing(fn () => null);
    }
}

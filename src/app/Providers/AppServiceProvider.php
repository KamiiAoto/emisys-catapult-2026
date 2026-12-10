<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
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

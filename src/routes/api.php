<?php

use App\Http\Controllers\Auth\SessionController;
use Illuminate\Support\Facades\Route;

// URL の頭に /api が付く（bootstrap/app.php）。API の約束は docs/api.md。
// ログインした後は Sanctum の SPA 認証（セッションのクッキー）。ログインしていなければ 401。
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [SessionController::class, 'me']);
    Route::post('/logout', [SessionController::class, 'logout']);
});

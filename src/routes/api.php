<?php

use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ProjectMemberController;
use Illuminate\Support\Facades\Route;

// docs/api.md 5 章（B2 #21）。URL の頭の /api は bootstrap/app.php で付く。
// ログインの確かめ方は、B1（#20）で Sanctum が入ったら auth:sanctum に替える。
Route::middleware('auth')->group(function () {
    Route::get('/projects', [ProjectController::class, 'index']);
    Route::post('/projects', [ProjectController::class, 'store']);
    Route::get('/projects/{project}', [ProjectController::class, 'show']);
    Route::post('/projects/{project}/members', [ProjectMemberController::class, 'store']);
});

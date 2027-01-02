<?php

use App\Http\Controllers\Api\AnswerController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\KariController;
use App\Http\Controllers\Api\KariGraphController;
use App\Http\Controllers\Api\ProjectAnswerLinkController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ProjectMemberController;
use App\Http\Controllers\Api\ProjectStructureMapController;
use App\Http\Controllers\Api\QuestionController;
use App\Http\Controllers\Api\ReviewPrecedentController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Middleware\ValidateCandidateRouteId;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

// URL の頭に /api が付く（bootstrap/app.php）。API の約束は docs/api.md。
// ログインした後は Sanctum の SPA 認証（セッションのクッキー）。ログインしていなければ 401。
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [SessionController::class, 'me']);
    Route::post('/logout', [SessionController::class, 'logout']);

    // docs/api.md 5 章（B2 #21）
    Route::get('/projects', [ProjectController::class, 'index']);
    Route::post('/projects', [ProjectController::class, 'store']);
    Route::get('/projects/{project}', [ProjectController::class, 'show']);
    Route::post('/projects/{project}/members', [ProjectMemberController::class, 'store']);

    // docs/api.md 5-8（#231）
    Route::post('/projects/{project}/answer-link', [ProjectAnswerLinkController::class, 'store']);

    // docs/api.md 5-5〜5-7（K2 #30）
    Route::post('/projects/{project}/imports', [ImportController::class, 'store']);
    Route::get('/projects/{project}/imports', [ImportController::class, 'index']);
    Route::get('/imports/{import}', [ImportController::class, 'show']);

    // プロジェクト全体のコード構造マップ（読取り専用。既存 /karis/{kari}/graph は維持）
    Route::get('/projects/{project}/structure-map', [ProjectStructureMapController::class, 'show']);
    Route::get('/projects/{project}/structure-map/candidates/{candidate}/a1-input', [ProjectStructureMapController::class, 'a1Input'])->whereNumber('candidate')->middleware(ValidateCandidateRouteId::class);
    Route::post('/projects/{project}/structure-map/candidates/{candidate}/adopt', [ProjectStructureMapController::class, 'adoptCandidate'])->whereNumber('candidate')->middleware(ValidateCandidateRouteId::class);
    Route::get('/projects/{project}/structure-map/candidates/{candidate}/precedents', [ReviewPrecedentController::class, 'matchForCandidate'])->whereNumber('candidate')->middleware(ValidateCandidateRouteId::class);
    Route::post('/projects/{project}/structure-map/candidates/{candidate}/precedents', [ReviewPrecedentController::class, 'storeFromCandidate'])->whereNumber('candidate')->middleware(ValidateCandidateRouteId::class);
    Route::get('/projects/{project}/precedents', [ReviewPrecedentController::class, 'index']);
    Route::patch('/projects/{project}/precedents/{precedent}', [ReviewPrecedentController::class, 'update'])->whereNumber('precedent');

    // docs/api.md 6 章（B3 #22・G5 #39）
    Route::get('/projects/{project}/karis', [KariController::class, 'index']);
    Route::get('/karis/{kari}', [KariController::class, 'show']);
    Route::get('/karis/{kari}/graph', [KariGraphController::class, 'show']);
    Route::patch('/karis/{kari}', [KariController::class, 'update']);
    Route::patch('/karis/{kari}/status', [KariController::class, 'updateStatus']);

    // docs/api.md 7 章（B4 #23）
    Route::post('/karis/{kari}/questions/generate', [QuestionController::class, 'generate']);
    Route::post('/karis/{kari}/questions', [QuestionController::class, 'store']);
    Route::get('/questions/{question}', [QuestionController::class, 'show']);
    Route::patch('/questions/{question}', [QuestionController::class, 'update']);
    Route::post('/questions/{question}/send', [QuestionController::class, 'send']);
    Route::post('/questions/{question}/close', [QuestionController::class, 'close']);
});

// docs/api.md 8 章（B6 #25・B5 #24）。お客様はログインしないので、auth の外に置く
// リンクの文字は、アクセスログに残らないように、URL でなく X-Answer-Token ヘッダーで受け取る（#244）
// throttle:answer：同じ IP からの回数の上限（AppServiceProvider）。ここにルートを足すときは OpenApiRoutesTest も直す
Route::get('/answer', [AnswerController::class, 'show'])->middleware('throttle:answer')->withoutMiddleware(EnsureFrontendRequestsAreStateful::class);
Route::post('/answer/questions/{question}', [AnswerController::class, 'store'])->whereNumber('question')->middleware('throttle:answer');

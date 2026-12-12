<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\GithubUnavailableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProjectMemberRequest;
use App\Http\Resources\MemberResource;
use App\Models\Project;
use App\Models\User;
use App\Services\GithubUserLookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * メンバーを足す（docs/api.md 5-4）
 */
class ProjectMemberController extends Controller
{
    /**
     * 一度 GitHub でログインしたことがある開発者を、GitHub のユーザー名かメールアドレスで足す
     */
    public function store(StoreProjectMemberRequest $request, Project $project, GithubUserLookup $lookup): JsonResponse
    {
        $field = $request->filled('github_login') ? 'github_login' : 'email';
        $value = (string) $request->validated($field);

        if ($field === 'github_login') {
            // GitHub ではユーザー名を変えられ、空いた古い名前を別の人が取れる。users.github_login は
            // 次にログインするまで古い名前のままなので、名前では探さない。GitHub にその名前の今の持ち主の id を聞き、
            // その id で users.github_id を探す（Issue #90。名前を変えた人も、今の名前で足せる）
            /** @var User $actor */
            $actor = $request->user();
            try {
                $githubId = $lookup->currentId($value, $actor);
            } catch (GithubUnavailableException) {
                // 何も変えずに返す。少し待てば足せるので、入力の誤り（422）とは分ける
                return response()->json([
                    'message' => 'GitHub に問い合わせられませんでした。少し待ってから、もう一度足してください。',
                ], 503);
            }

            if ($githubId === null) {
                throw ValidationException::withMessages([
                    'github_login' => 'その名前の GitHub ユーザーは見つかりませんでした。ユーザー名を確かめてください。',
                ]);
            }

            $member = User::query()->where('github_id', $githubId)->first();
            $notFound = 'この人は、まだ一度もエミシスにログインしていません。一度ログインしてもらってください。';
        } else {
            $member = User::query()->where('email', $value)->first();
            $notFound = 'この人は見つかりませんでした。まだ一度も GitHub でログインしていない人は、足せません。';
        }

        if ($member === null) {
            throw ValidationException::withMessages([
                $field => $notFound,
            ]);
        }

        if ($project->members()->whereKey($member->getKey())->exists()) {
            throw ValidationException::withMessages([
                $field => 'この人は、もうメンバーです。',
            ]);
        }

        $project->members()->attach($member->getKey());

        return (new MemberResource($member))->response()->setStatusCode(201);
    }
}

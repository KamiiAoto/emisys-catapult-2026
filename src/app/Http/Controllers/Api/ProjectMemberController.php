<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProjectMemberRequest;
use App\Http\Resources\MemberResource;
use App\Models\Project;
use App\Models\User;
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
    public function store(StoreProjectMemberRequest $request, Project $project): JsonResponse
    {
        $field = $request->filled('github_login') ? 'github_login' : 'email';
        $value = (string) $request->validated($field);

        if ($field === 'github_login') {
            // GitHub のユーザー名は大文字と小文字を区別しない。
            // users.github_login は一意ではない（名前を変えた人の行には、次にログインするまで古い名前が残る）ので、
            // 2 人以上見つかったら、別の人を足さないように止める（#78 のレビュー）
            $found = User::query()->whereRaw('LOWER(github_login) = ?', [mb_strtolower($value)])->limit(2)->get();
            if ($found->count() > 1) {
                throw ValidationException::withMessages([
                    'github_login' => 'このユーザー名の人が 2 人以上見つかりました。メールアドレスで足してください。',
                ]);
            }
            $member = $found->first();
        } else {
            $member = User::query()->where('email', $value)->first();
        }

        if ($member === null) {
            throw ValidationException::withMessages([
                $field => 'この人は見つかりませんでした。まだ一度も GitHub でログインしていない人は、足せません。',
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

<?php

namespace App\Http\Requests;

use App\Models\Project;
use Illuminate\Foundation\Http\FormRequest;

/**
 * メンバーを足す（docs/api.md 5-4）。github_login か email のどちらか1つを送る
 */
class StoreProjectMemberRequest extends FormRequest
{
    /**
     * そのプロジェクトのメンバーなら誰でも足せる（2026-12-08 の決定）。メンバーでなければ 403。
     * 中身を確かめる前に見るので、メンバーでない人には 422 でなく 403 が返る（ProjectPolicy::update）。
     */
    public function authorize(): bool
    {
        $project = $this->route('project');

        return $project instanceof Project && $this->user()?->can('update', $project) === true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            // GitHub のユーザー名の形（英数字とハイフン、39 字まで）。GithubUserLookup も同じ形で止めるが、
            // ここで確かめると、入力の誤りを 422 の文で返せる（Issue #90）
            'github_login' => ['required_without:email', 'prohibits:email', 'string', 'regex:/\A[A-Za-z0-9-]{1,39}\z/'],
            'email' => ['required_without:github_login', 'string', 'email', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'github_login.required_without' => 'GitHub のユーザー名か、メールアドレスのどちらかを入力してください。',
            'email.required_without' => 'GitHub のユーザー名か、メールアドレスのどちらかを入力してください。',
            'github_login.prohibits' => 'GitHub のユーザー名と、メールアドレスのどちらか1つだけを入力してください。',
            'github_login.regex' => 'GitHub のユーザー名は、英数字とハイフンで 39 字までです。',
            'email.email' => 'メールアドレスを正しく入力してください。',
        ];
    }
}

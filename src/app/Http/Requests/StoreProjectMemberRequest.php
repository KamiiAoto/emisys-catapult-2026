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
     * 中身を確かめる前に見るので、メンバーでない人には 422 でなく 403 が返る。
     * B1（#20）でメンバーか確かめる Policy ができたら、それを使う形に替える。
     */
    public function authorize(): bool
    {
        $project = $this->route('project');
        $user = $this->user();

        return $project instanceof Project
            && $user !== null
            && $project->members()->whereKey($user->getKey())->exists();
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'github_login' => ['required_without:email', 'prohibits:email', 'string', 'max:255'],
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
            'email.email' => 'メールアドレスの形で入力してください。',
        ];
    }
}

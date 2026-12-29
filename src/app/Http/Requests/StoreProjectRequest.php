<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * プロジェクトを作る（docs/api.md 5-2）
 */
class StoreProjectRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'repository_url' => ['nullable', 'string', 'max:1024', 'url:https'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => '名前は必ず入力してください。',
            'name.max' => '名前は 255 文字までにしてください。',
            'repository_url.max' => 'URL は 1024 文字までにしてください。',
            'repository_url.url' => 'https:// から始まる URL を、空白を入れずに入力してください。',
        ];
    }
}

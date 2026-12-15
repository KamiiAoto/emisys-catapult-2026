<?php

namespace App\Http\Requests;

use App\Models\Question;

/**
 * 下書きを直す（docs/api.md 7-3）。送った項目だけ変える。options を送ると選択肢は丸ごと入れ替わる
 */
class UpdateQuestionRequest extends StoreQuestionRequest
{
    /**
     * 質問のプロジェクトのメンバーでなければ 403（中身を確かめる前に見る。ProjectPolicy の update）
     */
    public function authorize(): bool
    {
        $question = $this->route('question');

        return $question instanceof Question && $this->user()?->can('update', $question->kari->project) === true;
    }

    /**
     * 下書きの間は body を空にしてもよい（送るとき 7-4 で空なら 422）
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'body' => ['sometimes', 'nullable', 'string', 'max:10000'],
            ...self::otherRules(),
            // 画面が見ていた下書きの値（7-5）。省くと確かめずに直す。送るときは空でない文字（docs/api.md 7-3）
            'draft_version' => ['sometimes', 'required', 'string'],
        ];
    }
}

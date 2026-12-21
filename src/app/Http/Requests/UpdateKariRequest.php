<?php

namespace App\Http\Requests;

use App\Models\Kari;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 理由とほかの候補を直す（docs/api.md 6-3）。直したい項目だけ送る。空にしたいときは "" を送る
 */
class UpdateKariRequest extends FormRequest
{
    /**
     * 仮置きのプロジェクトのメンバーでなければ 403（中身を確かめる前に見る。ProjectPolicy の update）
     */
    public function authorize(): bool
    {
        $kari = $this->route('kari');

        return $kari instanceof Kari && $this->user()?->can('update', $kari->project) === true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'alternatives' => ['sometimes', 'nullable', 'string', 'max:10000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.string' => '理由は文字で入力してください。',
            'reason.max' => '理由は 10000 文字までにしてください。',
            'alternatives.string' => 'ほかの候補は文字で入力してください。',
            'alternatives.max' => 'ほかの候補は 10000 文字までにしてください。',
        ];
    }
}

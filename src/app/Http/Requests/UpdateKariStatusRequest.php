<?php

namespace App\Http\Requests;

use App\Enums\KariStatus;
use App\Models\Kari;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * 修正済みにする・取り消す（docs/api.md 6-4）。送れるのは fixed と answered だけ（unasked・asked は 422）
 */
class UpdateKariStatusRequest extends FormRequest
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
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in([KariStatus::Fixed->value, KariStatus::Answered->value])],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.required' => '状態を選んでください。',
            'status.in' => '変えられるのは「修正済み」（fixed）と「回答済み・未修正」（answered）だけです。',
            'note.string' => 'メモは文字で入力してください。',
            'note.max' => 'メモは 1000 文字までにしてください。',
        ];
    }
}

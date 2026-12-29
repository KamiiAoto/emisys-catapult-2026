<?php

namespace App\Http\Requests;

use App\Enums\KariStatus;
use App\Models\Project;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 仮置きの一覧の絞り込み（docs/api.md 6-1）。どれも省いてよい
 */
class IndexKariRequest extends FormRequest
{
    /**
     * メンバーでなければ 403（絞り込みを確かめる前に見る。ProjectPolicy の view）
     */
    public function authorize(): bool
    {
        $project = $this->route('project');

        return $project instanceof Project && $this->user()?->can('view', $project) === true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            // カンマでつないだ状態（?status=asked,answered）
            'status' => ['nullable', 'string', function (string $attribute, string $value, Closure $fail) {
                $unknown = array_diff($this->statuses(), array_column(KariStatus::cases(), 'value'));
                if ($unknown !== []) {
                    $fail('状態は unasked・asked・answered・fixed から選んでください。');
                }
            }],
            'warning' => ['nullable', 'in:0,1'],
            'q' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'warning.in' => 'warning は 0 か 1 にしてください。',
            'q.max' => '検索する言葉は 255 文字までにしてください。',
        ];
    }

    /**
     * 絞り込む状態（空なら絞り込まない）
     *
     * @return list<string>
     */
    public function statuses(): array
    {
        $value = $this->query('status');

        return is_string($value)
            ? array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $s) => $s !== ''))
            : [];
    }
}

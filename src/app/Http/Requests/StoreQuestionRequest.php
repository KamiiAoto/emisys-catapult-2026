<?php

namespace App\Http\Requests;

use App\Models\Kari;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 質問を手で書く（下書き。docs/api.md 7-2）
 */
class StoreQuestionRequest extends FormRequest
{
    /** 選択肢の数の上限。label を A〜Z の 1 文字で振るため（#73 のレビューで決めた） */
    public const MAX_OPTIONS = 26;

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
            'body' => ['required', 'string', 'max:10000'],
            ...self::otherRules(),
        ];
    }

    /**
     * 7-2 と 7-3 で同じ決まり（body 以外）
     *
     * @return array<string, list<string>>
     */
    public static function otherRules(): array
    {
        return [
            'dev_note' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'options' => ['sometimes', 'nullable', 'array', 'list', 'max:'.self::MAX_OPTIONS],
            'options.*' => ['array'],
            'options.*.body' => ['required', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return self::sharedMessages();
    }

    /**
     * @return array<string, string>
     */
    public static function sharedMessages(): array
    {
        return [
            'body.required' => '質問の文を入力してください。',
            'body.string' => '質問の文は文字で入力してください。',
            'body.max' => '質問は 10000 文字までにしてください。',
            'dev_note.string' => 'メモは文字で入力してください。',
            'dev_note.max' => 'メモは 10000 文字までにしてください。',
            'options.array' => '選択肢の形が違います。',
            'options.list' => '選択肢の形が違います。',
            'options.max' => '選択肢は '.self::MAX_OPTIONS.' 個までにしてください。',
            'options.*.array' => '選択肢の形が違います。',
            'options.*.body.required' => '選択肢の文を入力してください。',
            'options.*.body.string' => '選択肢の文は文字で入力してください。',
            'options.*.body.max' => '選択肢は、1 つにつき 1000 文字までにしてください。',
        ];
    }

    /**
     * 選択肢の文だけを、並べた順に取り出す
     *
     * @return list<string>|null 送られなかったときは null
     */
    public function optionBodies(): ?array
    {
        if (! $this->has('options')) {
            return null;
        }

        /** @var list<array{body: string}> $options */
        $options = $this->validated('options') ?? [];

        return array_map(fn (array $o) => $o['body'], $options);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Enums\QuestionStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AnswerFormResource;
use App\Http\Resources\AnswerResource;
use App\Models\Answer;
use App\Models\Kari;
use App\Models\Project;
use App\Models\Question;
use App\Support\AnswerLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * お客様の回答（docs/api.md 8 章）。ログインしないで使うので、見せてよいかはリンクの文字だけで決まる
 */
class AnswerController extends Controller
{
    /**
     * 8-1 答えられる質問を全部見る。無いリンクは 404。質問が 1 つも無くても 200（空の一覧）
     */
    public function show(Request $request): AnswerFormResource
    {
        return new AnswerFormResource(AnswerLink::fromRequest($request)->load('openQuestions.options', 'sentQuestions.answer'));
    }

    /**
     * 8-2 回答する。質問を closed、仮置きを asked → answered にして、履歴（cause = answered）を足す。
     *
     * - リンクと質問を先に確かめ（404・410）、そのあとで中身を確かめる（422）。答えられない質問に 422 を返さないため
     * - ほかのプロジェクトの質問と、まだ送っていない下書きは 404（あることも知らせない）
     * - 仮置き → 質問の順にロックし、読み直した質問をもう一度 ensureUsable() に渡す。
     *   同時に 2 回送られても、2 回目は 410（answered）になる（B6 #95 の約束）
     */
    public function store(Request $request, string $question): JsonResponse
    {
        // int で受けると、桁の大きすぎる番号が 500 になる。(int) なら上限の値になり、見つからない（404）
        $question = $this->sentQuestion(AnswerLink::fromRequest($request), (int) $question);
        AnswerLink::ensureUsable($question);

        $input = $this->validated($request, $question);

        $answer = DB::transaction(function () use ($question, $input) {
            $kari = Kari::query()->lockForUpdate()->findOrFail($question->kari_id);
            $current = Question::query()->lockForUpdate()->findOrFail($question->getKey());
            AnswerLink::ensureUsable($current);

            $answer = Answer::create([
                'question_id' => $current->id,
                ...$input,
            ]);
            $current->update(['status' => QuestionStatus::Closed]);
            // 回答はお客様の操作なので、変えた人は空（docs/db.md §6）
            if ($kari->status === KariStatus::Asked) {
                $kari->changeStatus(KariStatus::Answered, KariStatusCause::Answered);
            }

            return $answer;
        });

        return (new AnswerResource($answer->load('option')))->response()->setStatusCode(201);
    }

    private function sentQuestion(Project $project, int $id): Question
    {
        return Question::query()
            ->whereKey($id)
            ->whereRelation('kari', 'project_id', $project->getKey())
            ->where('status', '!=', QuestionStatus::Draft->value)
            ->first() ?? abort(404, 'この質問は見つかりません。');
    }

    /**
     * 選んだ選択肢（その質問のものだけ）と自由記述の、どちらか 1 つは必須。名前は省いてよい
     *
     * @return array{question_option_id: int|null, body: string|null, respondent_name: string|null}
     */
    private function validated(Request $request, Question $question): array
    {
        // 画面の欄の名前に合わせる（選択肢が無い質問では、欄は「ご回答」の 1 つだけ）
        $required = $question->options()->exists()
            ? '選択肢を選ぶか、「その他・補足」に入力してください。'
            : '「ご回答」に入力してください。';
        $data = $request->validate([
            'question_option_id' => ['nullable', 'integer', 'required_without:body'],
            'body' => ['nullable', 'string', 'max:10000', 'required_without:question_option_id'],
            'respondent_name' => ['nullable', 'string', 'max:255'],
        ], [
            'question_option_id.integer' => '選択肢の形が違います。',
            'question_option_id.required_without' => $required,
            'body.required_without' => $required,
            'body.string' => '自由記述は文字で入力してください。',
            'body.max' => '自由記述は 10000 文字までにしてください。',
            'respondent_name.string' => 'お名前は文字で入力してください。',
            'respondent_name.max' => 'お名前は 255 文字までにしてください。',
        ]);

        $optionId = isset($data['question_option_id']) ? (int) $data['question_option_id'] : null;
        if ($optionId !== null && ! $question->options()->whereKey($optionId)->exists()) {
            throw ValidationException::withMessages([
                'question_option_id' => 'この質問の選択肢から選んでください。',
            ]);
        }

        return [
            'question_option_id' => $optionId,
            'body' => $data['body'] ?? null,
            'respondent_name' => $data['respondent_name'] ?? null,
        ];
    }
}

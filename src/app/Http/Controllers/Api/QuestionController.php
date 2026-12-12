<?php

namespace App\Http\Controllers\Api;

use App\Ai\GeneratedQuestion;
use App\Ai\QuestionGenerator;
use App\Enums\AiRequestStatus;
use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Enums\QuestionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreQuestionRequest;
use App\Http\Requests\UpdateQuestionRequest;
use App\Http\Resources\QuestionResource;
use App\Models\AiRequest;
use App\Models\Kari;
use App\Models\Question;
use App\Models\User;
use App\Queries\KariInputHash;
use App\Support\AnswerLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * 質問を作る・直す・送る・見る・取り下げる（docs/api.md 7-1〜7-6）。
 *
 * - 終わっていない質問（draft・sent）は仮置き 1 つにつき 1 つまで。DB では書けないので、
 *   仮置きの行をロックしてから確かめる（docs/db.md §5）。ロックはいつも「仮置き → 質問」の順に取る
 * - 仮置きの状態を変えるときは Kari::changeStatus() を通す（履歴が必ず 1 行残る）
 */
class QuestionController extends Controller
{
    /**
     * 7-1 AI で質問を作る・作り直す。下書きが無ければ作り（201）、あれば ai_body・body・選択肢を置き換える（200。dev_note は残す）。
     * AI で作れなかったら 503 と ai_status。下書きは作らない・変えない
     */
    public function generate(Request $request, Kari $kari, QuestionGenerator $generator): JsonResponse
    {
        $this->authorizeMember($kari, 'update');
        /** @var User $user */
        $user = $request->user();

        // AI を呼ぶ前に確かめる（呼んでも使えないときに、呼ばないように）
        $this->ensureCanDraft($kari);
        $draft = $this->openQuestion($kari);

        $hash = KariInputHash::of($kari);
        $result = $generator->generate($kari);
        $aiRequest = $this->record($kari, $user, $draft, $hash, $result);

        if ($aiRequest->status !== AiRequestStatus::Candidate) {
            return response()->json([
                'message' => 'AI で質問を作れませんでした。手で書いてください。',
                'ai_status' => $aiRequest->status->value,
            ], 503);
        }

        // AI の返事を待つ間に、ほかの人が送った・作ったかもしれないので、ロックしてから確かめ直す。
        // 生成中に下書きが手で直された場合に上書きしない条件は、A1・A2 で決める（docs/api.md 9 章）。今は置き換える
        [$question, $created] = DB::transaction(function () use ($kari, $user, $result, $aiRequest) {
            $current = $this->lockKari($kari);
            $this->ensureCanDraft($current);
            $draft = $this->openQuestion($current, lock: true);

            $question = $draft ?? new Question([
                'kari_id' => $current->id,
                'status' => QuestionStatus::Draft,
                'created_by' => $user->id,
            ]);
            $question->fill([
                'ai_request_id' => $aiRequest->id,
                'ai_body' => $result->body,
                'body' => $result->body,
            ])->save();
            $this->replaceOptions($question, $result->options);
            $aiRequest->update(['question_id' => $question->id]);

            return [$question, $draft === null];
        });

        return $this->respond($question, $created ? 201 : 200);
    }

    /**
     * 7-2 質問を手で書く（下書き）。同じ仮置きに終わっていない質問があれば 409
     */
    public function store(StoreQuestionRequest $request, Kari $kari): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $question = DB::transaction(function () use ($request, $kari, $user) {
            $current = $this->lockKari($kari);
            $this->ensureCanDraft($current);
            if ($this->openQuestion($current, lock: true) !== null) {
                abort(409, 'この仮置きには、もう下書きか回答待ちの質問があります。下書きを直すときは、その質問を開いてください。');
            }

            $question = Question::create([
                'kari_id' => $current->id,
                'body' => $request->validated('body'),
                'dev_note' => $request->validated('dev_note'),
                'status' => QuestionStatus::Draft,
                'created_by' => $user->id,
            ]);
            $this->replaceOptions($question, $request->optionBodies() ?? []);

            return $question;
        });

        return $this->respond($question, 201);
    }

    /**
     * 7-3 下書きを直す。送った項目だけ変える。下書きでなければ 409
     */
    public function update(UpdateQuestionRequest $request, Question $question): JsonResponse
    {
        DB::transaction(function () use ($request, $question) {
            $this->lockKari($question->kari);
            $current = $this->lockQuestion($question);
            if ($current->status !== QuestionStatus::Draft) {
                abort(409, '送った後の質問は直せません。');
            }

            $current->fill($request->safe()->only(['body', 'dev_note']))->save();
            $options = $request->optionBodies();
            if ($options !== null) {
                $this->replaceOptions($current, $options);
            }
        });

        return $this->respond($question, 200);
    }

    /**
     * 7-4 送る。送った人と日時を記録し、質問を sent・仮置きを asked にして、回答用のリンクを返す。
     * リンクが見られるのはこの返事の中だけ（DB にはハッシュだけ）。body が空なら 422、下書きでなければ 409
     */
    public function send(Request $request, Question $question): JsonResponse
    {
        $this->authorizeMember($question->kari, 'update');
        /** @var User $user */
        $user = $request->user();

        $link = DB::transaction(function () use ($question, $user) {
            $kari = $this->lockKari($question->kari);
            $current = $this->lockQuestion($question);
            if ($current->status !== QuestionStatus::Draft) {
                abort(409, 'この質問は、もう送ってあります。');
            }
            if (trim((string) $current->body) === '') {
                throw ValidationException::withMessages(['body' => '質問の文を入力してから送ってください。']);
            }
            // 下書きがある間、仮置きは unasked のまま（7-1・7-2 で確かめている）。念のため確かめる
            if ($kari->status !== KariStatus::Unasked) {
                abort(409, '「未質問」の仮置きの質問だけ送れます。');
            }

            $link = AnswerLink::issue();
            $current->fill([
                'status' => QuestionStatus::Sent,
                'sent_by' => $user->id,
                'sent_at' => now(),
                'answer_token_hash' => $link->hash,
                'answer_token_expires_at' => $link->expiresAt,
            ])->save();
            $kari->changeStatus(KariStatus::Asked, KariStatusCause::QuestionSent, $user);

            return $link;
        });

        return response()->json(['data' => [
            'answer_url' => $link->url(),
            'answer_url_expires_at' => $link->expiresAt->toIso8601String(),
        ]]);
    }

    /**
     * 7-5 質問の詳細
     */
    public function show(Question $question): JsonResponse
    {
        $this->authorizeMember($question->kari, 'view');

        return $this->respond($question, 200);
    }

    /**
     * 7-6 取り下げる。送った質問（sent）だけ。質問を closed、仮置きを asked → unasked に戻す。
     * 回答用のリンクは、B5 が sent の質問だけ受け付けることで使えなくなる。sent 以外は 409
     */
    public function close(Request $request, Question $question): JsonResponse
    {
        $this->authorizeMember($question->kari, 'update');
        /** @var User $user */
        $user = $request->user();

        DB::transaction(function () use ($question, $user) {
            $kari = $this->lockKari($question->kari);
            $current = $this->lockQuestion($question);
            if ($current->status !== QuestionStatus::Sent) {
                abort(409, '回答を待っている質問だけ、取り下げられます。');
            }

            $current->update(['status' => QuestionStatus::Closed]);
            if ($kari->status === KariStatus::Asked) {
                $kari->changeStatus(KariStatus::Unasked, KariStatusCause::QuestionWithdrawn, $user);
            }
        });

        return $this->respond($question, 200);
    }

    /**
     * メンバーでなければ 403（ProjectPolicy。見るのは view、作る・直す・送る・取り下げるのは update）
     */
    private function authorizeMember(Kari $kari, string $ability): void
    {
        Gate::authorize($ability, $kari->project);
    }

    /**
     * 質問を作れるのは「未質問」の仮置きだけ（回答の後に聞き直す流れは無い。docs/api.md 2 章）
     */
    private function ensureCanDraft(Kari $kari): void
    {
        if ($kari->status !== KariStatus::Unasked) {
            abort(409, '「未質問」の仮置きだけ、質問を作れます。');
        }
    }

    /**
     * その仮置きの、終わっていない質問（draft・sent）
     */
    private function openQuestion(Kari $kari, bool $lock = false): ?Question
    {
        $query = $kari->questions()->whereIn('status', [QuestionStatus::Draft->value, QuestionStatus::Sent->value]);
        $question = ($lock ? $query->lockForUpdate() : $query)->first();

        if ($question !== null && $question->status === QuestionStatus::Sent) {
            abort(409, 'この仮置きには、回答を待っている質問があります。');
        }

        return $question;
    }

    private function lockKari(Kari $kari): Kari
    {
        return Kari::query()->lockForUpdate()->findOrFail($kari->getKey());
    }

    private function lockQuestion(Question $question): Question
    {
        return Question::query()->lockForUpdate()->findOrFail($question->getKey());
    }

    /**
     * 選択肢を丸ごと入れ替える。並べた順に A・B・C… を振る
     *
     * @param  list<string>  $bodies
     */
    private function replaceOptions(Question $question, array $bodies): void
    {
        $question->options()->delete();
        foreach ($bodies as $i => $body) {
            $question->options()->create([
                'label' => chr(ord('A') + $i),
                'body' => $body,
                'sort_order' => $i,
            ]);
        }
    }

    /**
     * AI を呼んだ記録を残す（docs/ai.md 4.4）。入力が不正で作れなかったときは、指紋を空にする（docs/db.md）
     */
    private function record(Kari $kari, User $user, ?Question $draft, string $hash, GeneratedQuestion $result): AiRequest
    {
        $status = $result->status;
        // 選択肢が多すぎる案は使えない（label が A〜Z までなので）
        if ($result->succeeded() && count($result->options) > StoreQuestionRequest::MAX_OPTIONS) {
            $status = AiRequestStatus::InvalidOutput;
        }

        // 注意（7-5 の ai_warnings）は、AI の返事と一緒に response の warnings に入れておく
        $response = $result->response;
        if ($status === AiRequestStatus::Candidate) {
            $response = [...($response ?? []), 'warnings' => $result->warnings];
        }

        return $kari->aiRequests()->create([
            'question_id' => $draft?->id,
            'requested_by' => $user->id,
            'status' => $status,
            'provider' => $result->provider,
            'model' => $result->model,
            'prompt_version' => $result->promptVersion,
            'input_hash' => $status === AiRequestStatus::InvalidInput ? null : $hash,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'response' => $response,
        ]);
    }

    private function respond(Question $question, int $status): JsonResponse
    {
        $question = $question->fresh(QuestionResource::RELATIONS) ?? $question;

        return (new QuestionResource($question))->response()->setStatusCode($status);
    }
}

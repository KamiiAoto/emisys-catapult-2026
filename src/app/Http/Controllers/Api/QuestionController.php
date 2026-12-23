<?php

namespace App\Http\Controllers\Api;

use App\Ai\GeneratedQuestion;
use App\Ai\QuestionGenerationInput;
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
use App\Models\QuestionOption;
use App\Models\User;
use App\Queries\DraftState;
use App\Queries\KariInput;
use App\Queries\KariInputHash;
use App\Queries\KariStructuredInputResolver;
use App\Support\AnswerLink;
use Illuminate\Http\Exceptions\HttpResponseException;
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
 * - ロックは行の ID でかける。kari_id・question_id の条件でロックして読む・消す SQL が 1 行も当たらないと、行と行の間が
 *   ロックされ（ギャップロック）、違う仮置き・違う下書きの頼みどうしが INSERT で相手を待ってデッドロックになる（MySQL。PR #115 のコメント）。
 *   条件で探すときはロックせずに読む。それでも見落とさないのは、質問を変える頼み（7-1〜7-4・7-6・回答）はどれも先に仮置きの行を
 *   ロックして順番になり、ロックを取った後の読み取りには、前の頼みの書き込みが見えるから。
 *   消すときは主キー 1 つずつにする（id in (…) でまとめて消すと、MySQL は表の行が少ないときに表を頭から全部読み、ほかの質問の
 *   選択肢の行までロックする。replaceOptions() の説明）
 * - トランザクションの中では、仮置きの行をロックする前に何も読まない（MySQL の REPEATABLE READ では、最初にロックせずに読んだ
 *   時点の中身が見え続け、ロックを待つ間に前の頼みが入れた質問・選択肢を見落とす）。$question->kari は、トランザクションの前に
 *   読んである（7-3 は UpdateQuestionRequest::authorize、7-4・7-6 は authorizeMember）。QuestionLockTest で最初の SQL を確かめる
 * - 仮置きの状態を変えるときは Kari::changeStatus() を通す（履歴が必ず 1 行残る）
 */
class QuestionController extends Controller
{
    /**
     * 7-1 AI で質問を作る・作り直す。下書きが無ければ作り（201）、あれば ai_body・body・選択肢を置き換える（200。dev_note は残す）。
     * AI で作れなかったら 503 と ai_status。下書きは作らない・変えない。
     * 確かめる順は docs/api.md 7-1 の 1〜7（AI の返事を待つ間に変わったら、案を入れずに 409）
     */
    public function generate(Request $request, Kari $kari, QuestionGenerator $generator): JsonResponse
    {
        $this->authorizeMember($kari, 'update');
        // 1. 画面が見ていた下書きの draft_version と、開発者が編集した決定事項（任意）
        $validatedReq = $request->validate([
            'draft_version' => ['sometimes', 'required', 'string'],
            'decision_overrides' => ['sometimes', 'array'],
            'decision_overrides.subject' => ['sometimes', 'nullable', 'string', 'max:200'],
            'decision_overrides.decision_item' => ['sometimes', 'nullable', 'string', 'max:200'],
            'decision_overrides.unit' => ['sometimes', 'nullable', 'string', 'max:50'],
            'decision_overrides.scope' => ['sometimes', 'array', 'max:10'],
            'decision_overrides.scope.*' => ['string', 'max:100'],
        ]);
        $seen = $validatedReq['draft_version'] ?? null;
        $decisionOverrides = [];
        if (isset($validatedReq['decision_overrides']) && is_array($validatedReq['decision_overrides'])) {
            foreach (['subject', 'decision_item', 'unit'] as $field) {
                if (array_key_exists($field, $validatedReq['decision_overrides']) && is_string($validatedReq['decision_overrides'][$field])) {
                    $decisionOverrides[$field] = $validatedReq['decision_overrides'][$field];
                }
            }
            if (isset($validatedReq['decision_overrides']['scope']) && is_array($validatedReq['decision_overrides']['scope'])) {
                $decisionOverrides['scope'] = array_values($validatedReq['decision_overrides']['scope']);
            }
        }
        /** @var User $user */
        $user = $request->user();

        // 2・3. AI を呼ぶ前に確かめる（呼んでも使えないときに、呼ばないように）
        $this->ensureCanDraft($kari);
        $draft = $this->openQuestion($kari);
        // AI に渡す物と指紋は、同じ 1 回の読み取りから作る（docs/ai.md 4.4）
        $input = KariInput::read($kari);
        $before = $this->generationSnapshot($kari, $draft, $input->hash);
        if ($seen !== $before['draft_version']) {
            $this->conflict('ほかの人が下書きを作ったか直したので、AI では作りませんでした。今の下書きを確かめてください。', 'draft_changed');
        }

        // 4. AI を呼ぶ（通信している間は、ロックを持たない）。送る 1 行を 1 つに選べないときは呼ばない
        if ($input->toAi === null) {
            $result = new GeneratedQuestion(AiRequestStatus::InvalidInput);
        } else {
            $aiInput = $input->toAi;
            if (config('ai.prompt_mode', 'v1') === 'structured') {
                $aiInput = new QuestionGenerationInput(
                    $input->toAi->description,
                    $input->toAi->snippet,
                    KariStructuredInputResolver::resolve($kari, $input->toAi),
                    $decisionOverrides,
                );
            }
            $result = $generator->generate($aiInput, $kari->project_id);
        }
        $aiRequest = $this->record($kari, $user, $draft, $before['kari_hash'], $result);

        if ($aiRequest->status === AiRequestStatus::NoQuestion) {
            return response()->json([
                'message' => '確認すべき未決事項が確認できないため、顧客への質問は生成しませんでした。',
                'ai_status' => AiRequestStatus::NoQuestion->value,
                'purpose' => $result->response['purpose'] ?? null,
                'no_question_reason' => $result->noQuestionReason,
                'warnings' => $result->warnings,
                'decision_spec' => $result->response['decision_spec'] ?? null,
                'generation_source' => $result->response['generation_source'] ?? 'suppressed',
                'external_ai_called' => (bool) ($result->response['external_ai_called'] ?? false),
                'requires_human_confirmation' => true,
            ], 200);
        }

        if ($aiRequest->status !== AiRequestStatus::Candidate) {
            return response()->json([
                'message' => 'AI で質問を作れませんでした。手で書いてください。',
                'ai_status' => $aiRequest->status->value,
            ], 503);
        }

        // 5〜7. ロックしてから確かめ直す。409 でも ai_requests の行は残す（AI は呼んだので上限に数える）
        return DB::transaction(function () use ($kari, $user, $result, $aiRequest, $before) {
            $current = $this->lockKari($kari);
            $this->ensureCanDraft($current);
            $draft = $this->openQuestion($current, lock: true);
            if ($this->generationSnapshot($current, $draft, KariInputHash::of($current)) !== $before) {
                $this->conflict('作っている間に、下書きか仮置きの情報が変わったので、AI の案は使いませんでした。', 'changed_during_generation');
            }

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

            return $this->respond($question, $draft === null ? 201 : 200);
        });
    }

    /**
     * 7-2 質問を手で書く（下書き）。同じ仮置きに終わっていない質問があれば 409
     */
    public function store(StoreQuestionRequest $request, Kari $kari): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return DB::transaction(function () use ($request, $kari, $user) {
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

            return $this->respond($question, 201);
        });
    }

    /**
     * 7-3 下書きを直す。送った項目だけ変える。下書きでなければ 409。
     * draft_version を送ったときは、今の値と違えば直さずに 409（reason が draft_changed）
     */
    public function update(UpdateQuestionRequest $request, Question $question): JsonResponse
    {
        return DB::transaction(function () use ($request, $question) {
            $kari = $this->lockKari($question->kari);
            $current = $this->lockQuestion($question);
            if ($current->status !== QuestionStatus::Draft) {
                abort(409, '送った後の質問は直せません。');
            }
            $seen = $request->validated('draft_version');
            if ($seen !== null && DraftState::of($current->setRelation('kari', $kari))->version !== $seen) {
                $this->conflict('ほかの人が下書きを直しました。', 'draft_changed');
            }

            $current->fill($request->safe()->only(['body', 'dev_note']))->save();
            $options = $request->optionBodies();
            if ($options !== null) {
                $this->replaceOptions($current, $options);
            }

            return $this->respond($current, 200);
        });
    }

    /**
     * 7-4 送る。送った人と日時を記録し、質問を sent・仮置きを asked にして、回答用のリンクを返す。
     * リンクが見られるのはこの返事の中だけ（DB にはハッシュだけ）。確かめる順は docs/api.md 7-4 の 1〜6
     */
    public function send(Request $request, Question $question): JsonResponse
    {
        $this->authorizeMember($question->kari, 'update');
        // 1. 開発者が画面で見て送ると決めた下書きの値と、古い案のまま送るか
        $input = $request->validate([
            'draft_version' => ['required', 'string'],
            'accept_stale' => ['sometimes', 'boolean:strict'],
        ]);
        /** @var User $user */
        $user = $request->user();

        // 2〜6 は、仮置き→質問の順にロックした後で確かめる（確かめてから送るまでの間に、ほかの人が変えられないように）
        $link = DB::transaction(function () use ($question, $user, $input) {
            $kari = $this->lockKari($question->kari);
            $current = $this->lockQuestion($question);
            if ($current->status !== QuestionStatus::Draft) {
                abort(409, 'この質問は、もう送ってあります。');
            }
            // 下書きがある間、仮置きは unasked のまま（7-1・7-2 で確かめている）。念のため確かめる
            if ($kari->status !== KariStatus::Unasked) {
                abort(409, '「未質問」の仮置きの質問だけ送れます。');
            }
            $state = DraftState::of($current->setRelation('kari', $kari));
            if ($state->version !== $input['draft_version']) {
                $this->conflict('送る前に、下書きか仮置きの情報が変わりました。今の中身を確かめてから、もう一度送ってください。', 'draft_changed');
            }
            if (trim((string) $current->body) === '') {
                throw ValidationException::withMessages(['body' => '質問の文を入力してから送ってください。']);
            }
            if ($state->aiStale && ($input['accept_stale'] ?? false) !== true) {
                $this->conflict('仮置きの情報が変わったので、AI の案が古くなっています。古い案のまま送るか、作り直してください。', 'ai_stale');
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
     * 7-1 で AI を呼ぶ前に覚えておき、返事の後にロックしてから作り直して比べる 3 つ（docs/api.md 7-1）。
     * 比べるのは中身なので、途中で変わっても同じ中身に戻っていれば同じになる
     *
     * @return array{draft_id: int|null, draft_version: string|null, kari_hash: string}
     */
    private function generationSnapshot(Kari $kari, ?Question $draft, string $kariHash): array
    {
        return [
            'draft_id' => $draft?->id,
            'draft_version' => $draft === null ? null : DraftState::of($draft->setRelation('kari', $kari))->version,
            'kari_hash' => $kariHash,
        ];
    }

    /**
     * 409 を reason つきで返す（画面は message でなく reason で場合を分ける。docs/api.md 1 章）
     */
    private function conflict(string $message, string $reason): never
    {
        throw new HttpResponseException(response()->json(['message' => $message, 'reason' => $reason], 409));
    }

    /**
     * その仮置きの、終わっていない質問（draft・sent）。lock のときは、見つかった質問の行だけを ID でロックする
     * （kari_id の条件ではロックして読まない。クラスの説明の「ロックは行の ID でかける」）
     */
    private function openQuestion(Kari $kari, bool $lock = false): ?Question
    {
        $question = $kari->questions()->whereIn('status', [QuestionStatus::Draft->value, QuestionStatus::Sent->value])->first();
        if ($question !== null && $lock) {
            $question = $this->lockQuestion($question);
        }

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
     * 選択肢を丸ごと入れ替える。並べた順に A・B・C… を振る。
     * 今ある選択肢を、主キーで 1 行ずつ消す。まだ無いときは消す SQL を出さない（クラスの説明の「ロックは行の ID でかける」）。
     * - question_id の条件で消すと、1 行も当たらないときに、行と行の間がロックされる（PR #115 のコメント）
     * - id in (…) でまとめて消すと、消す ID が多く表の行が少ないときに、MySQL が表を頭から全部読み（EXPLAIN の type=ALL）、
     *   ほかの質問の選択肢の行までロックする。送った質問への回答（8-2）と、選択肢の行・回答の表のロックを互いに待って、
     *   デッドロックになった（PR #138 のレビュー）。主キー 1 つの条件なら、MySQL はその 1 行だけを読む
     * 選択肢は多くても 26 個（StoreQuestionRequest::MAX_OPTIONS）なので、1 行ずつ消しても SQL の数は増えすぎない
     *
     * @param  list<string>  $bodies
     */
    private function replaceOptions(Question $question, array $bodies): void
    {
        foreach ($question->options()->pluck('id') as $id) {
            QuestionOption::query()->whereKey($id)->delete();
        }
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
        } elseif ($status === AiRequestStatus::NoQuestion) {
            $response = [
                ...($response ?? []),
                'outcome' => AiRequestStatus::NoQuestion->value,
                'no_question_reason' => $result->noQuestionReason,
                'warnings' => $result->warnings,
            ];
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

    /**
     * 7-5 の形で返す。7-1〜7-3 は、保存したのと同じトランザクションの中（ロックを持ったまま）で呼ぶ。
     * 保存の後にほかの人が直した中身と draft_version を返すと、画面が見ていない中身の値で 7-4 を送れてしまうため（docs/api.md 7-5）
     */
    private function respond(Question $question, int $status): JsonResponse
    {
        $question = $question->fresh(QuestionResource::RELATIONS) ?? $question;

        return (new QuestionResource($question))->response()->setStatusCode($status);
    }
}

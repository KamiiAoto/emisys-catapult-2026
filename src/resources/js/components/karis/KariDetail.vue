<script setup>
// 仮置き詳細と質問作成（F4 #17・API 仕様 6-2〜6-4・7-1〜7-4）。困りごと③「直す場所」と、必須条件1「理由」の画面。
// - 場所（ファイル・行・抜粋）と目印の説明。警告は、言葉のバッジと「何をすればよいか」の一言（utils/kariAdvice.js）で出す
// - 理由とほかの候補は、コードのコメントには書かず、この画面で入れる（PR #54）。お客様には見せず、AI にも送らない
//   （AI に送るのは、仮置きの説明と目印のすぐ下のコードの 1 行だけ＝docs/ai.md 2.3・PR #56）
// - 質問：AI で作る（7-1）か、手で書く（7-2）→ 下書きを直す（7-3）→ 送る（7-4）。AI で作れなかったときは、手で書く欄を開く
//   1つの仮置きに、終わっていない質問（下書き・回答待ち）は1つまで。送った後の中身は質問詳細（F5）で見る。
//   お客様の回答は、この画面にも出す（「修正済みにする」を押す画面で、直す中身を読めるように＝#196）
// - 「修正済みにする」と、その取消し（6-4）。状態の履歴（いつ・誰が・何から何へ）
// - コード構造グラフ（G5 #39・6-5）。取って描くのは KariGraphPanel.vue（描く部品は担当D の components/graph/KariGraph.vue）
import { computed, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import { useApiGet } from '../../composables/useApiGet';
import { KARI_PENDING_KINDS, useKariPending, withKariPending } from '../../composables/useKariPending';
import { KARI_HISTORY_CAUSE } from '../../constants/status';
import { formatDateTime } from '../../utils/datetime';
import { kariAdvice } from '../../utils/kariAdvice';
import { serverTrim } from '../../utils/serverTrim';
import BackLink from '../ui/BackLink.vue';
import BaseButton from '../ui/BaseButton.vue';
import DataTable from '../ui/DataTable.vue';
import StatusBadge from '../ui/StatusBadge.vue';
import KariGraphPanel from './KariGraphPanel.vue';
import QuestionAnswer from './QuestionAnswer.vue';
import QuestionDraftEditor from './QuestionDraftEditor.vue';

const props = defineProps({
    // 開く仮置きの ID（URL の /karis/{kari}）。画面（pages/KariPage.vue）は、ID が変わるとこの部品ごと作り直すので、
    // 1つの部品が出す仮置きは変わらない。別の仮置きへ移った後に届いた返事は、前の部品に入るだけで、今の画面には出ない。
    // A → B → A と戻っても、戻った A は新しい部品になる（入力・エラーは持ち越さない＝PR #73 のレビュー A・B）
    kariId: { type: String, required: true },
});

// 保存（6-3・6-4）の返事を待つ間に始まった読み直しの返事が後から届いたときは、仮置きの updated_at で新しさを比べる。
// 今の値より前なら、サーバが保存の前に処理した読み直しなので使わない（#173。理由・ほかの候補の欄が保存の前の値に戻らないように）。
// updated_at は秒までなので、同じ秒に処理された物は見分けられず、今までどおり使う
const { data, error, loading, reload, startPut } = useApiGet(() => `/api/karis/${props.kariId}`, {
    isOlder: (res, now) => !!now && res.data.id === now.data.id && Date.parse(res.data.updated_at) < Date.parse(now.data.updated_at),
});
const kari = computed(() => data.value?.data ?? null);

// 処理中の印は、部品の外に仮置きごとに持つ（composables/useKariPending.js）。A → B → A と戻ったとき、
// 前の画面で出した頼みが終わるまでは、戻った画面でも同じ頼みを押せない（PR #73 のレビュー 1）
const pending = useKariPending(props.kariId);
// この部品（と中の下書きの欄）が出した頼みの印
const owner = Symbol('kari-detail');
const generating = computed(() => !!pending.generating);
const reasonSaving = computed(() => !!pending.reasonSaving);
const statusSaving = computed(() => !!pending.statusSaving);

// 前の画面（もう消えた部品）が出した頼みが終わったら、読み直して、その結果（AI の案・保存した理由・変えた状態・送った質問）を出す
KARI_PENDING_KINDS.forEach((kind) => {
    watch(() => pending[kind], (now, before) => {
        if (before && !now && before !== owner) {
            refreshAfterOther();
        }
    });
});

// A → B → A と戻った画面は、前の画面の頼みが終わって読み直すまで、ボタンと入力欄をすべて止める（PR #73 のレビュー）。
// 印が外れてから読み直しが画面に入るまでの間に、古い下書きのまま送る・AI の案で手書きを置き換える・書いた物が読み直しで消える、を防ぐ。
// 読み直しに失敗したときも、前に読んだ内容のまま止めておき、「読み直す」で読めたら外す。ふだんの1画面の操作では止まらない
const othersPending = computed(() => KARI_PENDING_KINDS.some((kind) => pending[kind] && pending[kind] !== owner));
const refreshing = ref(0);
const refreshFailed = ref(false);
const waitingOther = computed(() => othersPending.value || refreshing.value > 0 || refreshFailed.value);
// 読み直しが重なったとき（前の画面の頼みが 2 つ続けて終わったときなど）は、いちばん新しい読み直しだけが、
// 止めたままにするか外すかを決める。古い読み直しの結果は、画面にも止める印にも入れない
// （新しい読み直しが失敗した後に届いた、古い読み直しの成功で、止めるのをやめない＝PR #73 のレビュー）
let refreshRound = 0;

async function refreshAfterOther() {
    const mine = ++refreshRound;
    refreshing.value++;
    try {
        await reload();
        if (mine !== refreshRound) {
            return;
        }
        if (error.value) {
            refreshFailed.value = true;
            return;
        }
        // 戻った画面は、開いた時から読み直すまで理由の欄を触れないので、書きかけは無い。どの頼みの後でも、読み直した値にする
        // （「読み直す」で読み直したとき・2 つの頼みの読み直しが追い越したときも、古い値のまま開かない）
        fillReasonForm();
        const loaded = await loadDraft();
        if (mine !== refreshRound) {
            return;
        }
        // 下書きを読めたときだけ外す。この読み込みの返事を、後から始まった読み込みが捨てたとき（null）も、止めたままにする
        refreshFailed.value = loaded !== true;
    } finally {
        refreshing.value--;
    }
}

// 読み直しに失敗したときの「読み直す」。読めたら止めるのをやめる
function retryRefresh() {
    refreshFailed.value = false;
    refreshAfterOther();
}

const advice = computed(() => (kari.value ? kariAdvice(kari.value) : null));

const errorText = computed(() => {
    if (!error.value) {
        return '';
    }
    if (error.value.status === 404) {
        return 'この仮置きは見つかりません。';
    }
    if (error.value.status === 403) {
        return 'この仮置きは見られません（このプロジェクトのメンバーではありません）。';
    }
    return `読み込めませんでした：${error.value.message}`;
});

const ADVICE_BOX = {
    red: 'bg-red-50 text-red-900 ring-red-300',
    amber: 'bg-amber-50 text-amber-900 ring-amber-300',
    blue: 'bg-blue-50 text-blue-900 ring-blue-300',
};

// ---- 理由とほかの候補（6-3） ----
const REASON_FIELDS = ['reason', 'alternatives'];
const reasonForm = reactive({ reason: '', alternatives: '' });
// 欄ごとに、どのサーバの値から書き始めたか（欄に入れた、その時のサーバの値）。欄の値とこの値の前後の空白を除くと同じなら、
// この画面では「触れていない」とみなす。ほかのタブ（ほかの人）がサーバの値を直した後に、書きかけの欄を元の文に戻したときも、
// 触れていない欄になる（今のサーバの値と比べると「直した」に見え、元の文を送って、ほかのタブの直しを戻してしまう＝#170）
const reasonBase = reactive({ reason: '', alternatives: '' });
// 日本語入力で変換している欄。変換の間は、v-model が欄の文を reasonForm に入れないので、触れたかどうかは変換が終わってから決める（#170）
const composing = { reason: false, alternatives: false };
const reasonMessage = ref('');
const reasonError = ref('');

// 両方の欄を、今のサーバの値にする（別の仮置きを読んだとき・戻った画面の読み直し・保存の後）
function fillReasonForm() {
    REASON_FIELDS.forEach((key) => {
        reasonForm[key] = kari.value?.[key] ?? '';
        reasonBase[key] = reasonForm[key];
    });
}

// 触れていない欄が、今のサーバの値と違うときは、今のサーバの値に入れ直す。書きかけの欄・変換している欄は残す。
// 触れていない欄＝書き始めたサーバの値（reasonBase）のまま、か、変わる前のサーバの値（prev。読み直しで変わったときだけ渡す）のまま。
// 入れ直したときは、前に保存した「✓ 保存しました。」を消す（欄に見えるのは、もう保存した値ではない＝#169）。
// 書きかけの欄を元の文に戻した後は、戻したときには入れ直さず、欄から離れたとき（blur）か、次にサーバの値が変わったときに入れ直す（#170）
function followServer(key, prev) {
    const now = kari.value?.[key] ?? '';
    const value = serverTrim(reasonForm[key]);
    // 欄から離れた時（blur）は prev を渡さない。その時は、変わる前のサーバの値と同じとはみなさない
    const before = prev === undefined ? null : serverTrim(prev);
    if (composing[key]) {
        // 変換の間でも、欄が変わる前のサーバの値のままなら、その値から書き始めたとみなす。変換を取り消して欄がこの値に戻ったときに、
        // 触れていない欄にする（欄から離れたときに今のサーバの値へ入れ直す）。しないと、取り消した欄を「直した欄」として送る（PR #171 の Approve の限界 1）
        if (value === before) {
            reasonBase[key] = prev;
        }
        return;
    }
    // 欄が今のサーバの値と同じなら、その値から書き始めたとみなす（後でサーバの値がまた変わったとき、入れ直せるように）
    if (value === serverTrim(now)) {
        reasonBase[key] = now;
        return;
    }
    if (value !== serverTrim(reasonBase[key]) && value !== before) {
        return;
    }
    reasonForm[key] = now;
    reasonBase[key] = now;
    reasonMessage.value = '';
}

// 仮置きを読み込んだら、入力欄をその値にする（読み直し＝reload では、書きかけの入力を残す）
watch(() => kari.value?.id, () => {
    fillReasonForm();
    reasonMessage.value = '';
    reasonError.value = '';
}, { immediate: true });

// 読み直し（reload）や、状態を変えた返事（6-4）で、サーバの理由・ほかの候補が変わったとき、この画面で触れていない欄は、
// 今のサーバの値に入れ直す（followServer）。入れ直さないと、ほかのタブ（ほかの人）が直した値の上に、
// 欄に残った前の値を「直した値」として送り、黙って前の値に戻してしまう（触れていないのに「保存」も押せるようになる）。
// 書きかけの欄は、今までどおり残す。別の仮置きを読んだときは、上の watch が入れる
watch(
    [() => kari.value?.id, () => kari.value?.reason, () => kari.value?.alternatives],
    ([id, reason, alternatives], [prevId, prevReason, prevAlternatives]) => {
        if (id === undefined || id !== prevId) {
            return;
        }
        if (reason !== prevReason) {
            followServer('reason', prevReason ?? '');
        }
        if (alternatives !== prevAlternatives) {
            followServer('alternatives', prevAlternatives ?? '');
        }
    },
);

function onCompositionStart(key) {
    composing[key] = true;
}

// 変換を取り消して元の文に戻ったときは、触れていない欄になる（入れ直すのは、欄から離れたとき）。確定したときは、書きかけとして残る。
// compositionend を出さないブラウザに備えて、change でも終わりとみなす（Vue の v-model と同じ扱い）
function onCompositionEnd(key) {
    composing[key] = false;
}

// 直した欄か：書き始めたサーバの値とも、今のサーバの値とも違う。どちらも、サーバと同じく前後の空白・見えない文字を除いて比べる。
// サーバと同じ文なら送る物は無い。サーバに入っている値の端に見えない文字がある時（DB の直書きなど）も、触れていない欄にする
function edited(key) {
    const value = serverTrim(reasonForm[key]);
    return value !== serverTrim(reasonBase[key]) && value !== serverTrim(kari.value?.[key] ?? '');
}

const reasonChanged = computed(() => !!kari.value && REASON_FIELDS.some(edited));

async function saveReason() {
    // 状態の変更と重ねない（後から届いた返事で、状態が前に戻らないように＝PR #73 のレビュー 4）
    if (pending.reasonSaving || pending.statusSaving || waitingOther.value) {
        return;
    }
    // 直した項目だけ送る
    const body = {};
    REASON_FIELDS.forEach((key) => {
        if (edited(key)) {
            body[key] = serverTrim(reasonForm[key]);
        }
    });
    reasonMessage.value = '';
    reasonError.value = '';
    await withKariPending(pending, 'reasonSaving', owner, async () => {
        try {
            // 保存の前に始まった読み直しの返事が後から届いても、保存した値を前の値に戻さない（useApiGet の startPut）
            const put = startPut();
            const res = await api.patch(`/api/karis/${kari.value.id}`, body);
            put(res);
            // 入力欄と書き始めの値（reasonBase）を、サーバが入れた値にする。欄は、前後の空白を除く前の文のままなので、除いた後の値にそろえる
            fillReasonForm();
            reasonMessage.value = '✓ 保存しました。';
            // 下書きがあれば読み直す（AI の案の下書きは、理由を直すと「古い」になる＝6-3）。
            // 書きかけの下書きの入力は、下書きの欄（QuestionDraftEditor）が残す
            await loadDraft();
        } catch (e) {
            reasonError.value = e.status === 422
                ? Object.values(e.body?.errors ?? {}).flat()[0] ?? e.message
                : `保存できませんでした：${e.message}`;
        }
    });
}

// ---- 質問（7-1〜7-4） ----
const questions = computed(() => kari.value?.questions ?? []);
const draftSummary = computed(() => questions.value.find((q) => q.status === 'draft') ?? null);
const sentSummary = computed(() => questions.value.find((q) => q.status === 'sent') ?? null);
// 新しく作れるのは、まだ聞いていない仮置きで、下書きも回答待ちも無いとき（7-1・7-2 の 409 の条件）
const canCreate = computed(() => kari.value?.status === 'unasked' && !draftSummary.value && !sentSummary.value);

// 下書きの中身（7-5）。仮置きの questions には文しか無いので、選択肢やメモは質問の API で読む
const draft = ref(null);
const draftError = ref('');
// 読み込みが重なったとき（理由の保存と、別の仮置きへの移動など）、いちばん新しい読み込みの返事だけを使うための番号
let draftLoad = 0;
// 読めたら（下書きが無いときも）true、読めなかったら false を返す。
// 後から始まった読み込みがあって、この返事を捨てたときは null（読めたかどうかは、後の読み込みが決める＝PR #73 のレビュー）
async function loadDraft() {
    const mine = ++draftLoad;
    draftError.value = '';
    if (!draftSummary.value) {
        draft.value = null;
        return true;
    }
    try {
        const res = await api.get(`/api/questions/${draftSummary.value.id}`);
        if (mine !== draftLoad) {
            return null;
        }
        draft.value = res.data;
        return true;
    } catch (e) {
        if (mine !== draftLoad) {
            return null;
        }
        draftError.value = `下書きを読み込めませんでした：${e.message}`;
        return false;
    }
}
watch(() => draftSummary.value?.id, loadDraft, { immediate: true });

// 回答の中身（7-5）。仮置きの questions には回答が来たかしか無い（6-2）ので、回答が来た質問を読む。
// 質問は1往復で終わり、回答は後から変わらないので、仮置きを読み直しても、同じ質問の回答は読み直さない（URL が同じ間は呼ばない）
const answeredSummary = computed(() => questions.value.find((q) => q.answered) ?? null);
const { data: answeredQuestion, loading: answerLoading } = useApiGet(
    () => (answeredSummary.value ? `/api/questions/${answeredSummary.value.id}` : ''),
);
const answer = computed(() => answeredQuestion.value?.data.answer ?? null);

// AI で作れなかった理由（7-1 の ai_status。値は docs/api.md 7-1 の 6 つ）
const AI_FAILURE = {
    not_configured: 'AI を使う設定がありません',
    invalid_input: '仮置きの情報を AI に渡せませんでした',
    invalid_output: 'AI の返事が読めない形でした',
    timeout: 'AI の返事が時間内に来ませんでした',
    provider_error: 'AI のサービスでエラーが起きました',
    budget_exceeded: 'AI を使える量の上限を超えました',
};

// 7-1 の 409 で、reason があるとき（AI の案は入っていない）
const GENERATE_CONFLICT = {
    draft_changed: 'ほかの人が下書きを作ったか直したので、AI では作りませんでした。今の下書きを確かめてください。',
    changed_during_generation: '作っている間に、下書きか仮置きの情報が変わったので、AI の案は使いませんでした。',
};

function reconcileLabel(status) {
    return ({
        matched: '新版照合済み（変更なし）',
        changed_matched: '新版照合済み（変更検知）',
        ambiguous_hold: '対応不明のため保留（複数候補）',
        not_found_hold: '対応不明のため保留（新版で見つからず）',
    })[status] ?? status;
}

function reconcileClass(status) {
    return ({
        matched: 'border-emerald-300 bg-emerald-50 text-emerald-900',
        changed_matched: 'border-sky-300 bg-sky-50 text-sky-950',
        ambiguous_hold: 'border-amber-300 bg-amber-50 text-amber-950',
        not_found_hold: 'border-amber-300 bg-amber-50 text-amber-950',
    })[status] ?? 'border-slate-300 bg-slate-50 text-slate-800';
}

const createError = ref('');
const aiFailure = ref('');
const aiNoQuestion = ref(null); // { reason, warnings, decision_spec } | null
const writingByHand = ref(false);
// AI で作った・作り直した回数。下書きの欄（QuestionDraftEditor）は、これが変わると、入力欄を AI の案に置き換える。
// 前と同じ案が返っても置き換える（確認の文のとおり＝PR #73 のレビュー C）
const aiRevision = ref(0);
// いま AI の案が入ったばかりの下書きの ID。知らせを出すのに使い、保存する・もう一度作ると消す
const aiFilledId = ref(null);

async function generate(decisionOverrides = null) {
    if (pending.generating || waitingOther.value) {
        return;
    }
    createError.value = '';
    aiFailure.value = '';
    aiNoQuestion.value = null;
    aiFilledId.value = null;
    await withKariPending(pending, 'generating', owner, async () => {
        try {
            // 下書きが出ているときだけ、その draft_version を送る（7-1。見ていない下書きを案で上書きしないため）
            const body = {
                ...(draft.value ? { draft_version: draft.value.draft_version } : {}),
                ...(decisionOverrides ? { decision_overrides: decisionOverrides } : {}),
            };
            const res = await api.post(
                `/api/karis/${kari.value.id}/questions/generate`,
                body,
            );
            if (res?.ai_status === 'no_question') {
                // 「質問なし」は生成失敗（503）と区別し、下書きは作らない・書き換えない
                aiNoQuestion.value = {
                    reason: res.no_question_reason || res.message,
                    warnings: Array.isArray(res.warnings) ? res.warnings : [],
                    decision_spec: res.decision_spec ?? null,
                };
                if (draft.value) {
                    await loadDraft();
                }
                return;
            }
            draftLoad++;
            draft.value = res.data;
            aiRevision.value++;
            aiFilledId.value = res.data.id;
            writingByHand.value = false;
            await reload();
        } catch (e) {
            if (e.status === 503) {
                // 下書きは作られない・変わらない。手で書く欄を開く（下書きがあれば、その欄で直せる）
                aiFailure.value = AI_FAILURE[e.body?.ai_status] ?? e.message;
                writingByHand.value = !draft.value;
            } else if (e.status === 409 && GENERATE_CONFLICT[e.body?.reason]) {
                // 案は入っていない。仮置きと今の下書きを読み直して見せる（7-1）。もう一度作るかは、開発者が選ぶ
                createError.value = GENERATE_CONFLICT[e.body.reason];
                await reload();
                if (!error.value) {
                    await loadDraft();
                }
            } else if (e.status === 409) {
                createError.value = '今は質問を作れません。もう質問を送ったか、回答が来ています。画面を読み直してください。';
            } else {
                createError.value = `質問を作れませんでした：${e.message}`;
            }
        }
    });
}

function regenerate(decisionOverrides = null) {
    const label = decisionOverrides
        ? '修正した決定事項を反映して質問案を作り直しますか？\n今の「お客様に送る文」と選択肢は、新しい案に置き換わります（開発者のメモは残ります）。'
        : 'AI で作り直しますか？\n今の「お客様に送る文」と選択肢は、新しい案に置き換わります（開発者のメモは、保存していない分も残ります）。';
    const ok = window.confirm(label);
    if (ok) {
        generate(decisionOverrides);
    }
}

async function onSaved(question) {
    draftLoad++;
    draft.value = question;
    writingByHand.value = false;
    // 保存できたら、AI で作れなかった・AI の案が入った知らせは消す
    aiFailure.value = '';
    aiFilledId.value = null;
    // 送る途中の保存（7-4 の前）か。読み直す前に見る（読み直しの間に 7-4 が終わると、送った下書きを読みに行ってしまう＝PR #73 のレビュー）
    const whileSending = !!pending.sending;
    await reload();
    // 保存を待っている間に理由を保存していると、返ってきた下書きは「AI の案が古い」（ai_stale）を知らない。
    // 読み直して、今の下書きにする（PR #73 のレビュー 3）。送る途中の保存は、送った後に読み直すので飛ばす
    // （送れなかったときは、下の onSendFailed で下書きだけを読み直す）。
    // 仮置きを読み直せなかったときも飛ばす（古い仮置きを見て、保存した下書きの欄を消さない＝PR #73 のレビュー）
    if (!whileSending && !error.value) {
        await loadDraft();
    }
}

// 送る前に保存したが、送れなかったとき（7-4 の失敗）。送る途中の保存の後は読み直していないので、ここで保存した下書きを読み直す（7-5）。
// 保存を待つ間に理由を保存していると、保存の返事は ai_stale を知らず、「仮置きの情報が変わりました」が消えたままになる（PR #73 の任意の指摘）。
// 仮置きは読み直さない（PR #96 のレビュー）。読み直すと、7-4 がサーバでは済んでいた（返事が届かない）か、ほかの人が先に送っていた（409）ときに
// 下書きの欄ごと「送れなかった」が消える。遅れて届いた読み直しで、もう一度送っている・書いている下書きの欄も消える。
// 下書きがもう draft でない（送られていた）ときは、欄をそのままにする。後から下書きを読んだ・保存した・送ったときは、この返事を捨てる
async function onSendFailed(question) {
    const mine = ++draftLoad;
    try {
        const res = await api.get(`/api/questions/${question.id}`);
        if (mine === draftLoad && res.data.status === 'draft') {
            draft.value = res.data;
        }
    } catch {
        // 読めなかったときは、保存の返事のまま（送れなかったことは、下書きの欄に出ている）
    }
}

// 送った後に出す回答用のリンク（7-4）。この返事の中でしか見られないので、画面を離れるまで出しておく
const sentLink = ref(null);
const copied = ref(false);
async function onSent(res) {
    draftLoad++;
    sentLink.value = res;
    copied.value = false;
    draft.value = null;
    await reload();
}

async function copyLink() {
    try {
        await navigator.clipboard.writeText(sentLink.value.answer_url);
        copied.value = true;
    } catch {
        copied.value = false;
        window.alert('コピーできませんでした。リンクの欄を選んで、コピーしてください。');
    }
}

// ---- 状態（6-4）と履歴 ----
const STATUS_ACTIONS = {
    answered: {
        to: 'fixed',
        label: '修正済みにする',
        variant: 'primary',
        help: '回答どおりにコードを直したら押してください。',
    },
    fixed: {
        to: 'answered',
        label: '修正済みを取り消す',
        variant: 'secondary',
        help: '押し間違えた・まだ直っていなかったときに押します。「回答済み・未修正」に戻ります。',
    },
};
const statusAction = computed(() => STATUS_ACTIONS[kari.value?.status] ?? null);
const statusNote = ref('');
const statusError = ref('');

async function changeStatus() {
    // 理由の保存と重ねない（PR #73 のレビュー 4）
    if (pending.statusSaving || pending.reasonSaving || waitingOther.value) {
        return;
    }
    const body = { status: statusAction.value.to };
    if (statusNote.value.trim()) {
        body.note = statusNote.value.trim();
    }
    statusError.value = '';
    await withKariPending(pending, 'statusSaving', owner, async () => {
        try {
            const put = startPut();
            const res = await api.patch(`/api/karis/${kari.value.id}/status`, body);
            put(res);
            statusNote.value = '';
        } catch (e) {
            statusError.value = e.status === 409
                ? '今の状態では変えられませんでした。ほかの人が変えたかもしれません。画面を読み直してください。'
                : `変えられませんでした：${e.message}`;
        }
    });
}

const historyColumns = [
    { key: 'created_at', label: '日時' },
    { key: 'change', label: '変わり方' },
    { key: 'cause', label: 'きっかけ' },
    { key: 'changed_by', label: '変えた人' },
    { key: 'note', label: 'メモ' },
];

const inputClass = 'mt-1 block w-full rounded border-0 px-3 py-2 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600';
const cardClass = 'space-y-3 rounded bg-white p-4 ring-1 ring-gray-200';
</script>

<template>
    <section class="space-y-6">
        <p
            v-if="loading && !kari"
            class="text-sm text-gray-500"
        >
            読み込んでいます…
        </p>
        <p
            v-else-if="error && !kari"
            class="text-sm text-red-700"
            role="alert"
        >
            {{ errorText }}
        </p>

        <template v-else-if="kari">
            <BackLink :to="{ name: 'karis.index', params: { project: kari.project_id } }">
                仮置き一覧に戻る
            </BackLink>

            <!-- 読み直し（reload）だけが失敗したとき。前に読んだ内容と、送った後の回答用のリンクは出したままにする（PR #73 のレビュー F） -->
            <p
                v-if="error"
                class="text-sm text-red-700"
                role="alert"
            >
                {{ errorText }} 下は、前に読んだ内容です。
            </p>

            <!-- A → B → A と戻った画面で、前の画面の頼みが終わって読み直すまでの間（PR #73 のレビュー） -->
            <p
                v-if="refreshFailed && !othersPending && !refreshing"
                class="rounded bg-red-50 p-3 text-sm text-red-900 ring-1 ring-red-300"
                role="alert"
            >
                前の画面で出した頼みの結果を読めませんでした。下は前に読んだ内容なので、ボタンと入力欄を止めています。
                <BaseButton
                    variant="secondary"
                    class="ml-2"
                    @click="retryRefresh"
                >
                    読み直す
                </BaseButton>
            </p>
            <p
                v-else-if="waitingOther"
                class="rounded bg-gray-50 p-3 text-sm text-gray-700 ring-1 ring-gray-300"
                role="status"
            >
                前の画面の処理が終わるのを待っています…（終わったら読み直して、結果を出します。それまでは、ボタンと入力欄を止めています）
            </p>

            <header class="space-y-2">
                <div class="flex flex-wrap items-center gap-3">
                    <h1 class="font-mono text-2xl font-semibold">
                        {{ kari.code }}
                    </h1>
                    <span
                        v-if="kari.source_type === 'candidate_adopted'"
                        class="rounded border border-violet-300 bg-violet-50 px-2 py-0.5 text-xs font-semibold text-violet-900"
                    >
                        候補採用（目印なし）
                    </span>
                    <span
                        v-else
                        class="rounded border border-slate-300 bg-slate-50 px-2 py-0.5 text-xs font-medium text-slate-700"
                    >
                        目印付き
                    </span>
                    <StatusBadge
                        kind="kari"
                        :value="kari.status"
                    />
                    <StatusBadge
                        v-for="warning in kari.warnings"
                        :key="warning"
                        kind="warning"
                        :value="warning"
                    />
                </div>
                <p class="text-sm text-gray-800">
                    {{ kari.description || '（目印に説明がありません）' }}
                </p>
                <p class="text-xs text-gray-500">
                    最初に見つかった日：{{ formatDateTime(kari.first_seen_at) }}・更新：{{ formatDateTime(kari.updated_at) }}
                </p>
            </header>

            <p
                v-if="advice"
                class="rounded p-3 text-sm ring-1"
                :class="ADVICE_BOX[advice.tone]"
                role="status"
            >
                ⚠ {{ advice.text }}
            </p>

            <!-- 場所（6-1 の locations） -->
            <section
                :class="cardClass"
                aria-labelledby="kari-locations"
            >
                <h2
                    id="kari-locations"
                    class="text-base font-semibold"
                >
                    直す場所
                </h2>
                <p
                    v-if="kari.locations.length > 1"
                    class="text-xs text-gray-600"
                >
                    同じ番号の目印が {{ kari.locations.length }} か所にあります。
                </p>
                <!-- 初めて見つかった時に書式が違う・目印の下にコードが無いと、場所の記録が無いまま仮置きができる（docs/marker.md 6章） -->
                <p
                    v-if="!kari.locations.length"
                    class="text-sm text-gray-700"
                >
                    場所の記録はまだありません。目印の書式が違う・目印の下にコードが無いときは、取込みで場所を残せないためです。目印を直して取り込み直すと、ここに出ます。
                </p>
                <ul
                    v-else
                    class="space-y-3"
                >
                    <li
                        v-for="location in kari.locations"
                        :key="location.id"
                    >
                        <p class="font-mono text-sm">
                            {{ location.file_path }}:{{ location.line }}
                        </p>
                        <pre class="mt-1 overflow-x-auto rounded bg-gray-900 px-3 py-2 text-xs text-gray-100"><code>{{ location.snippet || '（目印の下にコードがありません）' }}</code></pre>
                        <p
                            v-if="!location.marker_present && kari.source_type === 'candidate_adopted'"
                            class="mt-1 text-xs text-violet-900"
                        >
                            目印なし候補から開発者が採用した箇所です（コード内に目印コメントはありません）。
                        </p>
                        <p
                            v-else-if="!location.marker_present"
                            class="mt-1 text-xs text-red-800"
                        >
                            目印のコメントが消えています（コードはこの場所にあります）。
                        </p>
                    </li>
                </ul>
                <p
                    v-if="kari.locations.length"
                    class="text-xs text-gray-500"
                >
                    {{ kari.source_type === 'candidate_adopted' ? '行の番号は、採用・照合された比較条件のコード行です。' : '行の番号は、目印のすぐ下のコードの行です。' }}
                </p>
                <div
                    v-if="kari.reconcile_status"
                    class="rounded border p-2.5 text-xs"
                    :class="reconcileClass(kari.reconcile_status)"
                >
                    <p class="font-semibold">
                        再取込み照合：{{ reconcileLabel(kari.reconcile_status) }}
                    </p>
                    <p
                        v-if="kari.reconcile_note"
                        class="mt-0.5"
                    >
                        {{ kari.reconcile_note }}
                    </p>
                </div>
            </section>

            <!-- 回答に基づく影響箇所（コード自動変更なし） -->
            <section
                v-if="kari.impact_guide && (kari.status === 'answered' || kari.status === 'fixed' || kari.source_type === 'candidate_adopted')"
                :class="cardClass"
                aria-labelledby="kari-impact"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2
                        id="kari-impact"
                        class="font-semibold"
                    >
                        回答に基づく影響箇所（コード自動変更なし）
                    </h2>
                    <span class="rounded border border-slate-300 bg-slate-50 px-2 py-0.5 font-mono text-[10.5px] text-slate-700">
                        auto_code_modified=false
                    </span>
                </div>
                <dl class="grid grid-cols-1 gap-2 text-xs sm:grid-cols-2">
                    <div v-if="kari.impact_guide.origin_symbol">
                        <dt class="font-semibold text-gray-500">
                            確認すべき定数・由来
                        </dt>
                        <dd class="font-mono text-gray-900">
                            {{ kari.impact_guide.origin_symbol }}<span v-if="kari.impact_guide.origin_value !== null"> (= {{ kari.impact_guide.origin_value }})</span>
                            <span
                                v-if="kari.impact_guide.origin_location"
                                class="block text-gray-600"
                            >{{ kari.impact_guide.origin_location }}</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="font-semibold text-gray-500">
                            使用箇所・比較条件
                        </dt>
                        <dd class="font-mono text-gray-900">
                            {{ kari.impact_guide.use_location }}
                            <span class="block text-gray-700">{{ kari.impact_guide.comparison_expression }}</span>
                        </dd>
                    </div>
                    <div v-if="kari.impact_guide.enclosing_node">
                        <dt class="font-semibold text-gray-500">
                            包含ノード
                        </dt>
                        <dd class="font-mono text-gray-900">
                            {{ kari.impact_guide.enclosing_node }}
                        </dd>
                    </div>
                    <div v-if="kari.impact_guide.related_callers?.length || kari.impact_guide.related_callees?.length">
                        <dt class="font-semibold text-gray-500">
                            関連処理（呼び出し元 / 先）
                        </dt>
                        <dd class="font-mono text-gray-800">
                            <span v-if="kari.impact_guide.related_callers?.length">元: {{ kari.impact_guide.related_callers.join(', ') }}</span>
                            <span
                                v-if="kari.impact_guide.related_callees?.length"
                                class="block"
                            >先: {{ kari.impact_guide.related_callees.join(', ') }}</span>
                        </dd>
                    </div>
                </dl>
                <p
                    v-if="kari.impact_guide.answer_summary"
                    class="rounded bg-blue-50 p-2 text-xs text-blue-950"
                >
                    <strong>最新の回答内容：</strong>{{ kari.impact_guide.answer_summary }}
                </p>
                <p class="text-xs text-gray-500">
                    {{ kari.impact_guide.note }}
                </p>
            </section>

            <!-- 理由とほかの候補（6-3） -->
            <form
                :class="cardClass"
                aria-labelledby="kari-reason"
                novalidate
                @submit.prevent="saveReason"
            >
                <h2
                    id="kari-reason"
                    class="text-base font-semibold"
                >
                    仮に決めた理由とほかの候補
                </h2>
                <p class="text-xs text-gray-500">
                    コードのコメントには書かず、ここに入れます。お客様には見えず、AI にも送りません。AI の案を確かめるときや、質問を手で書くときに見てください。
                </p>
                <div>
                    <label
                        for="kari-reason-input"
                        class="block text-sm font-medium"
                    >
                        そう仮に決めた理由
                    </label>
                    <textarea
                        id="kari-reason-input"
                        v-model="reasonForm.reason"
                        rows="2"
                        :class="inputClass"
                        :disabled="reasonSaving || waitingOther"
                        placeholder="例：お客様に聞く前に画面を作る必要があったので、よくある 30 分刻みで仮に作った"
                        @blur="followServer('reason')"
                        @compositionstart="onCompositionStart('reason')"
                        @compositionend="onCompositionEnd('reason')"
                        @change="onCompositionEnd('reason')"
                    />
                </div>
                <div>
                    <label
                        for="kari-alternatives-input"
                        class="block text-sm font-medium"
                    >
                        ほかの候補
                    </label>
                    <textarea
                        id="kari-alternatives-input"
                        v-model="reasonForm.alternatives"
                        rows="2"
                        :class="inputClass"
                        :disabled="reasonSaving || waitingOther"
                        placeholder="例：15 分刻み・60 分刻み"
                        @blur="followServer('alternatives')"
                        @compositionstart="onCompositionStart('alternatives')"
                        @compositionend="onCompositionEnd('alternatives')"
                        @change="onCompositionEnd('alternatives')"
                    />
                </div>
                <p
                    v-if="reasonError"
                    class="text-sm text-red-700"
                    role="alert"
                >
                    {{ reasonError }}
                </p>
                <!-- 「✓ 保存しました。」はボタンの右に出す。欄から離れたときに消えても（#169）、押そうとしているボタンが動かないように -->
                <div class="flex flex-wrap items-center gap-3">
                    <BaseButton
                        type="submit"
                        variant="secondary"
                        :loading="reasonSaving"
                        :disabled="!reasonChanged || statusSaving || waitingOther"
                    >
                        保存
                    </BaseButton>
                    <p
                        v-if="reasonMessage"
                        class="text-sm text-green-800"
                        role="status"
                    >
                        {{ reasonMessage }}
                    </p>
                </div>
            </form>

            <!-- 質問（7-1〜7-4） -->
            <section
                :class="cardClass"
                aria-labelledby="kari-questions"
            >
                <h2
                    id="kari-questions"
                    class="text-base font-semibold"
                >
                    お客様への質問
                </h2>

                <div
                    v-if="sentLink"
                    class="space-y-2 rounded bg-green-50 p-3 text-sm ring-1 ring-green-300"
                    role="status"
                >
                    <p class="font-semibold text-green-900">
                        ✓ 質問を送りました。回答用のリンクを、お客様に知らせてください。
                    </p>
                    <div class="flex flex-wrap items-center gap-2">
                        <label
                            for="answer-url"
                            class="sr-only"
                        >回答用のリンク</label>
                        <input
                            id="answer-url"
                            :value="sentLink.answer_url"
                            readonly
                            class="block min-w-0 flex-1 rounded border-0 bg-white px-3 py-2 font-mono text-xs ring-1 ring-inset ring-gray-300"
                            @focus="$event.target.select()"
                        >
                        <BaseButton
                            variant="secondary"
                            @click="copyLink"
                        >
                            {{ copied ? '✓ コピーしました' : 'リンクをコピー' }}
                        </BaseButton>
                    </div>
                    <p>回答の期限：{{ formatDateTime(sentLink.answer_url_expires_at) }}</p>
                    <p class="text-xs text-gray-700">
                        このリンクは、今しか見られません（後からもう一度出すことはできません）。メールは送られないので、ふだんの連絡手段でお客様に送ってください。
                        コピーしそこねたときは、質問詳細で取り下げて、作り直してください。
                    </p>
                </div>

                <!-- まだ聞いていない：AI で作る・手で書く -->
                <template v-if="canCreate && !draft && !writingByHand">
                    <p class="text-sm text-gray-700">
                        AI が、この仮置きの説明と、目印のすぐ下のコードの 1 行から、お客様向けの質問文と選択肢の案を作ります（理由とほかの候補は AI に送りません）。送る前に確かめて、直せます。
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <BaseButton
                            :loading="generating"
                            :disabled="waitingOther"
                            @click="() => generate()"
                        >
                            {{ generating ? 'AI が作っています…' : 'AI で質問を作る' }}
                        </BaseButton>
                        <BaseButton
                            variant="secondary"
                            :disabled="generating || waitingOther"
                            @click="writingByHand = true"
                        >
                            手で書く
                        </BaseButton>
                    </div>
                </template>

                <div
                    v-if="aiNoQuestion"
                    class="rounded bg-slate-50 p-3 text-sm text-slate-900 ring-1 ring-slate-300"
                    role="status"
                >
                    <p class="font-semibold">
                        顧客への質問は生成されませんでした（質問なし／開発者確認）
                    </p>
                    <p class="mt-1 text-xs text-slate-700">
                        {{ aiNoQuestion.reason }}
                    </p>
                </div>
                <p
                    v-if="aiFailure"
                    class="rounded bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-300"
                    role="alert"
                >
                    ⚠ AI で作れませんでした（{{ aiFailure }}）。{{ draft ? '今の下書きはそのままです。' : '下の欄に、手で書いてください。' }}
                </p>
                <p
                    v-if="createError"
                    class="text-sm text-red-700"
                    role="alert"
                >
                    {{ createError }}
                </p>
                <p
                    v-if="draftError"
                    class="text-sm text-red-700"
                    role="alert"
                >
                    {{ draftError }}
                </p>

                <!-- 下書き（まだ送っていない） -->
                <div
                    v-if="draft || (writingByHand && canCreate)"
                    class="space-y-2"
                >
                    <p class="flex flex-wrap items-center gap-2 text-sm">
                        <StatusBadge
                            kind="question"
                            value="draft"
                        />
                        <span class="text-gray-700">{{ draft ? 'まだ送っていません。確かめて、直してから送ってください。' : '質問を手で書きます。' }}</span>
                    </p>
                    <p
                        v-if="draft && draft.id === aiFilledId"
                        class="text-sm text-green-800"
                        role="status"
                    >
                        ✓ AI の案が入りました。
                        <template v-if="draft.ai_warnings.length">
                            AI が付けた注意が {{ draft.ai_warnings.length }} 件あります。送る前に、下の「AI の案と注意」を開いて読んでください。
                        </template>
                    </p>
                    <QuestionDraftEditor
                        :key="kari.id"
                        :kari-id="kari.id"
                        :question="draft"
                        :owner="owner"
                        :ai-revision="aiRevision"
                        :busy="generating || waitingOther"
                        :generating="generating"
                        @saved="onSaved"
                        @sent="onSent"
                        @send-failed="onSendFailed"
                        @regenerate="regenerate"
                        @cancel="writingByHand = false"
                    />
                </div>

                <p
                    v-else-if="sentSummary && !sentLink"
                    class="text-sm text-gray-700"
                >
                    回答を待っています。回答が来ると、状態が「回答済み・未修正」に変わります。取り下げは、質問詳細の画面でできます。
                </p>
                <div
                    v-else-if="kari.status === 'answered' || kari.status === 'fixed'"
                    class="space-y-2"
                >
                    <h3 class="text-sm font-semibold">
                        お客様の回答
                    </h3>
                    <QuestionAnswer
                        v-if="answer"
                        :answer="answer"
                    />
                    <p
                        v-else-if="answerLoading"
                        class="text-sm text-gray-500"
                    >
                        回答を読み込んでいます…
                    </p>
                    <p
                        v-else
                        class="text-sm text-red-700"
                        role="alert"
                    >
                        回答の中身を読み込めませんでした。下の質問の「質問詳細」で見てください。
                    </p>
                </div>

                <div v-if="questions.length">
                    <h3 class="text-sm font-semibold">
                        この仮置きの質問
                    </h3>
                    <ul class="mt-2 divide-y divide-gray-100 text-sm">
                        <li
                            v-for="question in questions"
                            :key="question.id"
                            class="flex flex-wrap items-start gap-x-3 gap-y-1 py-2"
                        >
                            <StatusBadge
                                kind="question"
                                :value="question.status"
                            />
                            <span
                                v-if="question.status === 'closed'"
                                class="text-xs text-gray-600"
                            >（{{ question.answered ? '回答あり' : '取り下げ' }}）</span>
                            <!-- スマホの幅では、文を次の行に出す（同じ行だと 1〜2 文字しか見えない） -->
                            <span class="order-last min-w-0 basis-full truncate sm:order-none sm:flex-1">{{ question.body.split('\n')[0] || '（文なし）' }}</span>
                            <span class="ml-auto text-xs text-gray-500">{{ formatDateTime(question.created_at) }}</span>
                            <RouterLink
                                :to="{ name: 'questions.show', params: { question: question.id } }"
                                class="text-xs text-blue-700 underline hover:text-blue-900"
                            >
                                質問詳細
                            </RouterLink>
                        </li>
                    </ul>
                </div>
            </section>

            <!-- 状態（6-4）と履歴 -->
            <section
                :class="cardClass"
                aria-labelledby="kari-status"
            >
                <h2
                    id="kari-status"
                    class="text-base font-semibold"
                >
                    状態と履歴
                </h2>
                <div
                    v-if="statusAction"
                    class="space-y-2"
                >
                    <p class="text-sm text-gray-700">
                        {{ statusAction.help }}
                    </p>
                    <div class="flex flex-wrap items-end gap-2">
                        <div class="min-w-64 flex-1">
                            <label
                                for="kari-status-note"
                                class="block text-sm font-medium"
                            >
                                メモ（なくてもよい・履歴に残ります）
                            </label>
                            <input
                                id="kari-status-note"
                                v-model="statusNote"
                                type="text"
                                :class="inputClass"
                                :disabled="statusSaving || waitingOther"
                                :placeholder="statusAction.to === 'fixed' ? '例：15 分刻みに直した' : '例：押し間違えたので戻す'"
                            >
                        </div>
                        <BaseButton
                            :variant="statusAction.variant"
                            :loading="statusSaving"
                            :disabled="reasonSaving || waitingOther"
                            @click="changeStatus"
                        >
                            {{ statusAction.label }}
                        </BaseButton>
                    </div>
                    <p
                        v-if="statusError"
                        class="text-sm text-red-700"
                        role="alert"
                    >
                        {{ statusError }}
                    </p>
                </div>
                <p
                    v-else
                    class="text-sm text-gray-600"
                >
                    「修正済み」にできるのは、お客様の回答が来た後です。
                </p>
                <DataTable
                    :columns="historyColumns"
                    :rows="kari.history"
                    empty-text="まだ履歴はありません"
                >
                    <template #cell-created_at="{ row }">
                        <span class="whitespace-nowrap">{{ formatDateTime(row.created_at) }}</span>
                    </template>
                    <template #cell-change="{ row }">
                        <span class="inline-flex flex-wrap items-center gap-1">
                            <template v-if="row.from_status">
                                <StatusBadge
                                    kind="kari"
                                    :value="row.from_status"
                                />
                                <span aria-label="から">→</span>
                            </template>
                            <StatusBadge
                                kind="kari"
                                :value="row.to_status"
                            />
                        </span>
                    </template>
                    <template #cell-cause="{ row }">
                        {{ KARI_HISTORY_CAUSE[row.cause] ?? row.cause }}
                    </template>
                    <template #cell-changed_by="{ row }">
                        {{ row.changed_by?.name ?? '—' }}
                    </template>
                    <template #cell-note="{ row }">
                        {{ row.note || '—' }}
                    </template>
                </DataTable>
            </section>

            <!-- コード構造グラフ（G5 #39・6-5） -->
            <section
                :class="cardClass"
                aria-labelledby="kari-graph"
            >
                <h2
                    id="kari-graph"
                    class="text-base font-semibold"
                >
                    コード構造グラフ
                </h2>
                <KariGraphPanel
                    :kari-id="kariId"
                    :locations="kari.locations"
                />
            </section>
        </template>
    </section>
</template>

<script setup>
// 仮置き詳細と質問作成（F4 #17・API 仕様 6-2〜6-4・7-1〜7-4）。困りごと③「直す場所」と、必須条件1「理由」の画面。
// - 上から、状態と警告・目印の説明・「何をすればよいか」の一言（utils/kariAdvice.js）・直す場所（KariPlaces.vue）。
//   その下は、質問・理由・履歴（KariHistory.vue）・コード構造グラフのタブ。選んだタブと場所は URL の ?tab= と ?location_id= に入れる
// - 理由とほかの候補は、コードのコメントには書かず、この画面で入れる（PR #54）。お客様には見せず、AI にも送らない
//   （AI に送るのは、仮置きの説明と目印のすぐ下のコードの 1 行だけ＝docs/ai.md 2.3・PR #56）
// - 質問：AI で作る（7-1）か、手で書く（7-2）→ 下書きを直す（7-3）→ 回答ページに追加する（7-4）。AI で作れなかったときは、手で書く欄を開く
//   1つの仮置きに、終わっていない質問（下書き・回答待ち）は1つまで。
//   回答待ちの間は、回答が来たかを数秒ごとに確かめる。お客様の回答は、この画面にも出す（「修正済みにする」を押す画面で、直す中身を読めるように＝#196）
// - 「修正済みにする」と、その取消し（6-4）
// - コード構造グラフ（G5 #39・6-5）。取って描くのは KariGraphPanel.vue（描く部品は担当D の components/graph/KariGraph.vue）
import { computed, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { api } from '../../api/client';
import { useAnswerCheck } from '../../composables/useAnswerCheck';
import { useApiGet } from '../../composables/useApiGet';
import { confirmDialog } from '../../composables/useConfirm';
import { useExpired } from '../../composables/useExpired';
import { KARI_PENDING_KINDS, useKariPending, withKariPending } from '../../composables/useKariPending';
import { useMediaQuery } from '../../composables/useMediaQuery';
import { questionStatus } from '../../constants/status';
import { formatDateTime } from '../../utils/datetime';
import { kariAdvice } from '../../utils/kariAdvice';
import { serverTrim } from '../../utils/serverTrim';
import BackLink from '../ui/BackLink.vue';
import BaseButton from '../ui/BaseButton.vue';
import InfoTip from '../ui/InfoTip.vue';
import StatusBadge from '../ui/StatusBadge.vue';
import TabList from '../ui/TabList.vue';
import UiIcon from '../ui/UiIcon.vue';
import KariGraphPanel from './KariGraphPanel.vue';
import KariHistory from './KariHistory.vue';
import KariPlaces from './KariPlaces.vue';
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
// 読み直しに失敗したときも、前に読んだ内容のまま止めておき、「再読み込み」で読めたら外す。ふだんの1画面の操作では止まらない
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
        return 'このプロジェクトのメンバーだけが見られます。';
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
// 入れ直したときは、前に保存した「保存しました」を消す（欄に見えるのは、もう保存した値ではない＝#169）。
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
            reasonMessage.value = '保存しました';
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

// 今の質問（回答待ちか、回答が来た物）の中身（7-5）。仮置きの questions には、文と、回答が来たかしか無い（6-2）ので、
// 送った日・期限・回答は質問の API で読む。回答は後から変わらないので、読み直すのは、回答待ちだった質問に回答が来たときと、読めなかったときだけ
const currentSummary = computed(() => sentSummary.value ?? questions.value.find((q) => q.answered) ?? null);
const { data: currentData, error: currentError, loading: currentLoading, reload: reloadCurrent } = useApiGet(
    () => (currentSummary.value ? `/api/questions/${currentSummary.value.id}` : ''),
);
const currentQuestion = computed(() => currentData.value?.data ?? null);
watch(() => [currentSummary.value?.id, currentSummary.value?.answered], ([id, answered], [prevId, prevAnswered]) => {
    if (id !== undefined && id === prevId && answered !== prevAnswered) {
        reloadCurrent();
    }
});
// ほかの質問（取り下げた物など）。下書きは上の欄に出ているので入れない
const pastQuestions = computed(() => questions.value.filter((q) => q.status !== 'draft' && q.id !== currentSummary.value?.id));

// 「AI で質問を作れませんでした。」の後ろに出す文（7-1 の ai_status。値は docs/api.md 7-1 の 6 つ）
const AI_FAILURE = {
    not_configured: 'AI を使う設定がありません。',
    invalid_input: '目印に説明が無いか、下にコードが無いか、目印が 1 か所ではありません。',
    invalid_output: 'もう一度お試しください。',
    timeout: '時間がかかりすぎたため、止めました。もう一度お試しください。',
    provider_error: 'AI のサービスでエラーが起きました。時間をおいて、もう一度お試しください。',
    budget_exceeded: 'AI を使える回数の上限に達しました。',
};

// 7-1 の 409 で、reason があるとき（AI の案は入っていない）
const GENERATE_CONFLICT = {
    draft_changed: 'ほかの人が下書きを変更したため、AI では作りませんでした。今の下書きを確認してください。',
    changed_during_generation: '作っている間に内容が変わったため、AI の案は入れていません。',
};

const createError = ref('');
const aiFailure = ref('');
const aiNoQuestion = ref(null); // { reason, warnings, decision_spec } | null
const writingByHand = ref(false);
// AI で作った・作り直した回数。下書きの欄（QuestionDraftEditor）は、これが変わると、入力欄を AI の案に置き換える。
// 前と同じ案が返っても置き換える（確認の文のとおり＝PR #73 のレビュー C）
const aiRevision = ref(0);
// いま入ったばかりの AI の案の draft_version。今の下書きがこの版の間だけ、案が入った知らせを出す。保存する・もう一度作ると消す。
// ほかのタブ（ほかの人）の保存や、理由の保存の後の読み直しで下書きの版が変わったときも、知らせは消える
const aiFilledVersion = ref(null);

async function generate(decisionOverrides = null) {
    if (pending.generating || waitingOther.value) {
        return;
    }
    createError.value = '';
    aiFailure.value = '';
    aiNoQuestion.value = null;
    aiFilledVersion.value = null;
    const startedAt = kari.value.updated_at;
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
            aiFilledVersion.value = res.data.draft_version;
            writingByHand.value = false;
            await reload();
            // 作っている間に理由が保存されていたら、返事の ai_stale は古い。「仮置きの情報が変わりました」を出せるように読み直す
            if (!error.value && kari.value.updated_at !== startedAt) {
                await loadDraft();
            }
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
                createError.value = 'この仮置きの質問は、もう作られています。ページを再読み込みしてください。';
            } else {
                createError.value = `質問を作れませんでした：${e.message}`;
            }
        }
    });
}

// filled＝質問か選択肢に、置き換わる物があるか。無ければ確かめずに作る（自分で書く欄を開いただけの時・AI で作れなかった後の作り直し）
async function regenerate(filled = true) {
    const seen = draft.value?.draft_version;
    const ok = !filled || await confirmDialog({
        title: draft.value ? 'AI で作り直しますか？' : 'AI で作りますか？',
        text: '今の質問と選択肢は、新しい案に置き換わります。開発者のメモは残ります。',
        ok: draft.value ? '作り直す' : '作る',
    });
    if (!ok) {
        return;
    }
    // 窓を出している間に、ほかの人の直しが画面に入っていたら、作り直さない（まだ見ていない下書きを、AI の案で消さないため）
    if (draft.value?.draft_version !== seen) {
        createError.value = GENERATE_CONFLICT.draft_changed;
        return;
    }
    generate(typeof filled === 'object' ? filled : null);
}

async function onSaved(question) {
    draftLoad++;
    draft.value = question;
    writingByHand.value = false;
    // 保存できたら、AI で作れなかった・AI の案が入った知らせは消す
    aiFailure.value = '';
    aiFilledVersion.value = null;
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

// 新しく書いて保存しようとしたら、ほかの人が先に下書きを作っていたとき（7-2 の 409）。下書きの欄が読んだ今の下書きを受け取る。
// 書いた文は下書きの欄に残り、どちらを使うかをそこで選ぶ
async function onFound(question) {
    draftLoad++;
    draft.value = question;
    writingByHand.value = false;
    await reload();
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

// 質問を回答ページに追加したばかりか。回答待ちの間、この画面を離れるまで、お客様に知らせるように出しておく。
// 回答ページのリンクはプロジェクトに 1 つで、いつでも見られる（5-3 の answer_url）ので、この画面には出さない（#219）
const justAdded = ref(false);
async function onSent() {
    draftLoad++;
    justAdded.value = true;
    writingByHand.value = false;
    draft.value = null;
    await reload();
}

// ---- お客様の回答を待つ ----
// 回答の期限を過ぎたか。過ぎると、お客様の回答ページに出なくなる（8-1）。状態は「回答待ち」のまま変わらない
const expired = useExpired(() => (currentQuestion.value?.status === 'sent' ? currentQuestion.value.answer_url_expires_at : null));
// 期限を過ぎると、下の確かめが止まる。タブが隠れている間やスリープの間に、回答と期限の両方が来ても
// 「回答がありませんでした」と出さないように、過ぎた時に 1 回だけ読み直す（開いた時にもう過ぎていた物は、読んだばかりなので読まない）
watch([() => currentQuestion.value?.id, expired], ([id, now], [prevId]) => {
    if (now && id === prevId && !waitingOther.value) {
        reload();
    }
});
// その読み直しに失敗したら、読めるまで 1 分ごとに試す（ほかのタブから戻った時は、すぐに）
useAnswerCheck(
    () => (expired.value && error.value && !waitingOther.value ? `/api/karis/${props.kariId}` : ''),
    () => false, // つながったら、いつも読み直す
    reload,
    60 * 1000,
);
// 今の質問（期限と回答）を読めなかったら、読めるまで数秒ごとに試す。読めないままだと、期限が過ぎたことも、届いた回答も出せない
useAnswerCheck(
    () => (currentError.value && currentSummary.value ? `/api/questions/${currentSummary.value.id}` : ''),
    () => false, // つながったら、いつも読み直す
    reloadCurrent,
);
// 回答待ちの間は、回答が来たかを数秒ごとに確かめる。前の画面の頼みが終わるのを待っている間は、その後の読み直し（refreshAfterOther）に任せる
// 質問の id も比べる。ほかの人が取り下げて別の質問を追加すると、状態は「回答待ち」のまま、質問だけが替わるため
useAnswerCheck(
    () => (kari.value?.status === 'asked' && !expired.value && !waitingOther.value ? `/api/karis/${props.kariId}` : ''),
    (now) => now.status === 'asked' && now.questions.find((q) => q.status === 'sent')?.id === sentSummary.value?.id,
    reload,
);

// 開いている間に、その質問の回答待ちが終わったら（別の質問に替わった時も）、「回答ページに追加しました」を片付け、回答が来たのなら知らせる
const answerArrived = ref(false);
watch([() => kari.value?.status, () => sentSummary.value?.id], ([now], [before]) => {
    answerArrived.value = before === 'asked' && now === 'answered';
    if (before === 'asked') {
        justAdded.value = false;
    }
});

// ---- 状態（6-4）と履歴 ----
const STATUS_ACTIONS = {
    answered: {
        to: 'fixed',
        label: '修正済みにする',
        variant: 'primary',
    },
    fixed: {
        to: 'answered',
        label: '修正済みを取り消す',
        variant: 'secondary',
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
                ? '状態を変更できませんでした。ほかの人が先に変更した可能性があります。ページを再読み込みしてください。'
                : `状態を変更できませんでした：${e.message}`;
        }
    });
}

// ---- タブ ----
// 選んだタブは URL の ?tab= に入れる（読み直しても・質問詳細から戻っても、同じタブが開く）。
// 広い画面（Tailwind の lg から）では、理由の欄を右に並べるので、理由のタブは出さない
const route = useRoute();
const router = useRouter();
const isWide = useMediaQuery('(min-width: 64rem)');
const tabs = computed(() => [
    { key: 'question', label: '質問' },
    ...(isWide.value ? [] : [{ key: 'reason', label: '理由' }]),
    { key: 'history', label: '履歴', count: kari.value?.history.length },
    { key: 'graph', label: 'コード構造グラフ' },
]);
const shownTab = computed(() => (tabs.value.some((item) => item.key === route.query.tab) ? route.query.tab : 'question'));
const tab = computed({
    get: () => shownTab.value,
    set: (key) => router.replace({ query: { ...route.query, tab: key === 'question' ? undefined : key } }),
});
// 選んだ場所（?location_id=）。構造マップ（G5 #39）は、押した場所を付けてこの画面を開く。グラフのタブで場所を選んだときも入れる
const chosenLocationId = computed({
    get: () => Number(route.query.location_id) || null,
    set: (id) => router.replace({ query: { ...route.query, location_id: id } }),
});
// グラフは、タブを開いたときに初めて取りに行く（開いた後は、ほかのタブへ移っても残す）
const graphOpened = ref(false);
watch(shownTab, (key) => {
    graphOpened.value ||= key === 'graph';
}, { immediate: true });

const inputClass = 'mt-1.5 block w-full rounded border-0 bg-white px-3 py-2 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600';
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
</script>


<template>
    <!-- 説明や質問に長い URL が入っても横にはみ出さず、日本語は文節で折る -->
    <section class="space-y-5 wrap-anywhere [word-break:auto-phrase]">
        <p
            v-if="loading && !kari"
            class="text-sm text-gray-600"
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
                仮置き一覧
            </BackLink>

            <!-- 読み直し（reload）だけが失敗したとき。前に読んだ内容は出したままにする（PR #73 のレビュー F） -->
            <p
                v-if="error"
                class="text-sm text-red-700"
                role="alert"
            >
                {{ errorText }} 前に読み込んだ内容を表示しています。
            </p>

            <!-- A → B → A と戻った画面で、前の画面の頼みが終わって読み直すまでの間（PR #73 のレビュー） -->
            <div
                v-if="refreshFailed && !othersPending && !refreshing"
                class="flex flex-wrap items-center justify-between gap-3 rounded-md bg-red-50 px-4 py-3 text-sm text-red-900 ring-1 ring-red-300"
                role="alert"
            >
                <p>前の操作の結果を読み込めませんでした。</p>
                <BaseButton
                    variant="secondary"
                    @click="retryRefresh"
                >
                    再読み込み
                </BaseButton>
            </div>
            <p
                v-else-if="waitingOther"
                class="rounded-md bg-gray-100 px-4 py-3 text-sm text-gray-700"
                role="status"
            >
                前の操作が終わるのを待っています…
            </p>

            <header>
                <StatusBadge
                    kind="kari"
                    :value="kari.status"
                />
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
                <h1 class="mt-1.5 text-xl font-semibold leading-snug">
                    {{ kari.description || '（説明なし）' }}
                </h1>
            </header>

            <p
                v-if="advice"
                class="flex gap-2 rounded-md px-4 py-3 text-sm ring-1"
                :class="ADVICE_BOX[advice.tone]"
                role="status"
            >
                <UiIcon
                    :name="advice.tone === 'blue' ? 'info' : 'warning'"
                    class="mt-0.5"
                />
                {{ advice.reason }}{{ advice.text }}
            </p>

            <!-- この画面を開いている間に、回答が届いたとき -->
            <p
                v-if="answerArrived"
                class="flex flex-wrap items-center gap-2 rounded-md bg-green-50 px-4 py-3 text-sm font-medium text-green-900 ring-1 ring-green-300"
                role="status"
            >
                <UiIcon name="check" />
                お客様の回答が届きました
                <button
                    v-if="shownTab !== 'question'"
                    type="button"
                    class="font-normal text-blue-700 hover:underline"
                    @click="tab = 'question'"
                >
                    回答を見る
                </button>
            </p>

            <div class="grid items-start gap-x-6 gap-y-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
                <div class="min-w-0">
                    <KariPlaces
                        class="mb-5"
                        :adopted="kari.source_type === 'candidate_adopted'"
                        :code="kari.code"
                        :locations="kari.locations"
                        :chosen-id="chosenLocationId"
                    />

                    <div
                        v-if="kari.reconcile_status"
                        class="mb-5 rounded border p-2.5 text-xs"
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


                    <!-- 回答に基づく影響箇所（コード自動変更なし） -->
                    <section
                        v-if="kari.impact_guide && (kari.status === 'answered' || kari.status === 'fixed' || kari.source_type === 'candidate_adopted')"
                        class="card mb-5 space-y-3 p-4"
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

                    <TabList
                        v-model="tab"
                        name="kari"
                        label="仮置きの中身"
                        :tabs="tabs"
                    />

                    <!-- 質問（7-1〜7-5） -->
                    <div
                        v-show="shownTab === 'question'"
                        id="kari-panel-question"
                        role="tabpanel"
                        aria-labelledby="kari-tab-question"
                        class="card space-y-5 rounded-t-none p-4 sm:p-5"
                        :class="{ 'rounded-b-none': statusAction }"
                    >
                        <div
                            v-if="justAdded"
                            class="space-y-1 rounded-md bg-green-50 px-4 py-3 text-sm text-green-900 ring-1 ring-green-300"
                            role="status"
                        >
                            <p class="flex items-center gap-1.5 font-semibold">
                                <UiIcon name="check" />
                                回答ページに追加しました
                            </p>
                            <p>
                                お客様に回答ページの URL をまだ知らせていなければ、知らせてください。URL は、<RouterLink
                                    :to="{ name: 'projects.show', params: { project: kari.project_id } }"
                                    class="font-medium underline"
                                >プロジェクトの画面</RouterLink>でコピーできます。
                            </p>
                        </div>

                        <!-- まだ聞いていない：AI で作る・自分で書く -->
                        <div
                            v-if="canCreate && !draft && !writingByHand"
                            class="flex flex-wrap items-center gap-2"
                        >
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
                                自分で書く
                            </BaseButton>
                            <InfoTip label="AI に送る内容">
                                AI に送るのは、仮置きの説明と、目印の下のコード 1 行だけです。
                            </InfoTip>
                        </div>

                        <p
                            v-if="aiFailure"
                            class="flex gap-2 rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-300"
                            role="alert"
                        >
                            <UiIcon
                                name="warning"
                                class="mt-0.5"
                            />
                            AI で質問を作れませんでした。{{ aiFailure }}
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

                        <p
                            v-if="aiNoQuestion"
                            role="status"
                            class="text-sm text-slate-700"
                        >
                            {{ aiNoQuestion.reason }}
                        </p>
                        <!-- 下書き（まだ送っていない） -->
                        <p
                            v-if="draftSummary && !draft && !draftError && !justAdded"
                            class="text-sm text-gray-600"
                        >
                            下書きを読み込んでいます…
                        </p>
                        <QuestionDraftEditor
                            v-if="draft || (writingByHand && (canCreate || draftSummary))"
                            :key="kari.id"
                            :kari-id="kari.id"
                            :kari-name="kari.description || kari.code"
                            :question="draft"
                            :owner="owner"
                            :ai-revision="aiRevision"
                            :ai-filled="!!draft && draft.draft_version === aiFilledVersion"
                            :busy="generating || waitingOther"
                            :generating="generating"
                            @saved="onSaved"
                            @found="onFound"
                            @sent="onSent"
                            @send-failed="onSendFailed"
                            @regenerate="regenerate"
                            @conflict="aiFilledVersion = null"
                            @cancel="writingByHand = false"
                        />

                        <!-- 送った質問と、お客様の回答 -->
                        <template v-if="currentSummary">
                            <section aria-labelledby="kari-question">
                                <div class="flex items-center justify-between gap-3">
                                    <h2
                                        id="kari-question"
                                        class="text-sm font-semibold"
                                    >
                                        お客様への質問
                                    </h2>
                                    <RouterLink
                                        :to="{ name: 'questions.show', params: { question: currentSummary.id } }"
                                        class="text-sm text-blue-700 hover:underline"
                                    >
                                        質問詳細
                                    </RouterLink>
                                </div>
                                <p class="mt-1.5 whitespace-pre-line text-sm text-gray-800">
                                    {{ currentSummary.body }}
                                </p>
                                <p
                                    v-if="currentQuestion?.status === 'sent'"
                                    class="mt-2 text-sm text-gray-600"
                                >
                                    追加 {{ formatDateTime(currentQuestion.sent_at) }}<span class="mx-2 text-gray-300">|</span>回答の期限 {{ formatDateTime(currentQuestion.answer_url_expires_at) }}
                                </p>
                                <p
                                    v-if="expired && !currentSummary.answered"
                                    class="mt-3 flex gap-2 rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-300"
                                    role="status"
                                >
                                    <UiIcon
                                        name="warning"
                                        class="mt-0.5"
                                    />
                                    期限までに回答がありませんでした。質問詳細で取り下げると、もう一度質問を作れます。
                                </p>
                            </section>

                            <section
                                v-if="currentSummary.answered"
                                aria-labelledby="kari-answer"
                                class="border-t border-gray-200 pt-4"
                            >
                                <h2
                                    id="kari-answer"
                                    class="mb-1.5 text-sm font-semibold"
                                >
                                    回答
                                </h2>
                                <QuestionAnswer
                                    v-if="currentQuestion?.answer"
                                    :answer="currentQuestion.answer"
                                />
                                <p
                                    v-else-if="currentLoading"
                                    class="text-sm text-gray-600"
                                >
                                    読み込んでいます…
                                </p>
                                <p
                                    v-else
                                    class="text-sm text-red-700"
                                    role="alert"
                                >
                                    回答を読み込めませんでした。質問詳細で見てください。
                                </p>
                            </section>
                        </template>

                        <!-- 前に取り下げた質問など -->
                        <section
                            v-if="pastQuestions.length"
                            aria-labelledby="kari-past"
                            class="border-t border-gray-200 pt-4"
                        >
                            <h2
                                id="kari-past"
                                class="text-sm font-semibold"
                            >
                                前の質問
                            </h2>
                            <ul class="mt-1 divide-y divide-gray-100 text-sm">
                                <li
                                    v-for="question in pastQuestions"
                                    :key="question.id"
                                >
                                    <RouterLink
                                        :to="{ name: 'questions.show', params: { question: question.id } }"
                                        class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2.5 hover:text-blue-700"
                                    >
                                        <StatusBadge
                                            kind="question"
                                            :value="questionStatus(question.status, question.answered)"
                                        />
                                        <span class="min-w-0 flex-1 truncate">{{ question.body.split('\n')[0] || '（未入力）' }}</span>
                                        <span class="shrink-0 text-gray-600">{{ formatDateTime(question.created_at) }}</span>
                                    </RouterLink>
                                </li>
                            </ul>
                        </section>
                    </div>

                    <div
                        v-show="shownTab === 'history'"
                        id="kari-panel-history"
                        role="tabpanel"
                        aria-labelledby="kari-tab-history"
                        class="card rounded-t-none p-4 sm:p-5"
                    >
                        <KariHistory :rows="kari.history" />
                    </div>

                    <!-- コード構造グラフ（G5 #39・6-5）。タブを開くまで取りに行かない -->
                    <div
                        v-show="shownTab === 'graph'"
                        id="kari-panel-graph"
                        role="tabpanel"
                        aria-labelledby="kari-tab-graph"
                        class="card rounded-t-none p-4 sm:p-5"
                    >
                        <KariGraphPanel
                            v-if="graphOpened"
                            v-model:chosen-id="chosenLocationId"
                            :kari-id="kariId"
                            :locations="kari.locations"
                        />
                    </div>

                    <!-- 修正済みにする・取り消す（6-4）。「修正済みにする」は、開いてすぐ押せるように、画面の下に貼り付ける。
                         sticky は親の枠の中でしか動かないので、直す場所も入った枠の最後に置く（直す場所が多くても、開いてすぐ画面に入る） -->
                    <div
                        v-if="statusAction"
                        v-show="shownTab === 'question'"
                        data-bottom-bar
                        class="card flex flex-wrap items-center gap-2 rounded-t-none px-4 py-3 max-lg:-mx-4 max-lg:rounded-none lg:px-5"
                        :class="{ 'sticky bottom-0 z-10': statusAction.to === 'fixed' }"
                    >
                        <p
                            v-if="statusError"
                            class="basis-full text-sm text-red-700"
                            role="alert"
                        >
                            {{ statusError }}
                        </p>
                        <input
                            id="kari-status-note"
                            v-model="statusNote"
                            type="text"
                            aria-label="履歴に残すメモ（任意）"
                            :placeholder="isWide ? '履歴に残すメモ（任意）' : 'メモ（任意）'"
                            class="block min-w-0 flex-1 rounded border-0 px-3 py-2 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600"
                            :disabled="statusSaving || waitingOther"
                        >
                        <BaseButton
                            :variant="statusAction.variant"
                            :loading="statusSaving"
                            :disabled="reasonSaving || waitingOther"
                            @click="changeStatus"
                        >
                            {{ statusAction.label }}
                        </BaseButton>
                    </div>
                </div>

                <!-- 理由とほかの候補（6-3）。広い画面では右に並べ、狭い画面ではタブの中に出す -->
                <form
                    v-show="isWide || shownTab === 'reason'"
                    id="kari-panel-reason"
                    :role="isWide ? undefined : 'tabpanel'"
                    :aria-label="isWide ? '理由とほかの候補' : undefined"
                    :aria-labelledby="isWide ? undefined : 'kari-tab-reason'"
                    class="space-y-4 max-lg:card max-lg:p-4"
                    novalidate
                    @submit.prevent="saveReason"
                >
                    <div>
                        <div class="flex items-center gap-1.5">
                            <label
                                for="kari-reason-input"
                                class="text-sm font-semibold"
                            >
                                仮決めの理由
                            </label>
                            <InfoTip label="理由とほかの候補">
                                お客様には表示されず、AI にも送りません。
                            </InfoTip>
                        </div>
                        <textarea
                            id="kari-reason-input"
                            v-model="reasonForm.reason"
                            rows="3"
                            :class="inputClass"
                            :disabled="reasonSaving || waitingOther"
                            placeholder="例：先に画面を作る必要があった"
                            @blur="followServer('reason')"
                            @compositionstart="onCompositionStart('reason')"
                            @compositionend="onCompositionEnd('reason')"
                            @change="onCompositionEnd('reason')"
                        />
                    </div>
                    <div>
                        <label
                            for="kari-alternatives-input"
                            class="block text-sm font-semibold"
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
                    <!-- 「保存しました」はボタンの右に出す。欄から離れたときに消えても（#169）、押そうとしているボタンが動かないように -->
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
            </div>
        </template>
    </section>
</template>

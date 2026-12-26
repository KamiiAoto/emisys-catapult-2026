// お客様の回答ページ（API 仕様 8章）の付箋。質問の一覧（8-1）を付箋にし、書きかけの答えを端末に残し、まとめて送る（8-2）。
//
// 付箋 1 枚の中身：
//   id・question・options・expiresAt … 8-1 の質問
//   optionId・body … お客様の答え（書きかけ）
//   boxed … 送るフォルダの中か。held … フォルダから壁へ戻したか（戻した物は、答えを変えるまで集め直さない。書きかけと一緒に残す）
//   err … 送れない理由（WHY のどれか。無ければ空）。unsure … 前に通信が切れて、答えが届いたか分からないか。sent … 送れた答え（8-2 の返事から作る）
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { api } from '../api/client';
import { serverTrim } from '../utils/serverTrim';
import { useApiGet } from './useApiGet';

// 送れない理由の文。net（通信の失敗）・busy（429。回数の上限）・invalid（422）は、もう一度送れる
const WHY = {
    expired: '回答期限を過ぎたため、送信できません。開発担当者にお問い合わせください。',
    answered: 'この質問は、すでに回答されています。',
    // 通信が切れて返事が届かなかった後に、回答済みと分かったとき（自分の答えが届いていたとみられる）
    arrived: 'この質問への回答は届いています。',
    closed: 'この質問は取り下げられました。回答の必要はありません。',
    link: 'このリンクは使用できなくなりました。開発担当者にお問い合わせください。',
    net: '送信できませんでした。通信環境を確認して、もう一度お試しください。',
    busy: '送信が混み合っています。1 分ほど待ってから、もう一度お試しください。',
    invalid: '送信できませんでした。回答の内容を確認してください。',
};
const GONE = ['expired', 'answered', 'closed'];
const DEAD = [...GONE, 'arrived', 'link'];

export const whyText = (note) => WHY[note.err] ?? '';
export const isDead = (note) => DEAD.includes(note.err);
export const hasAnswer = (note) => note.optionId !== null || serverTrim(note.body) !== '';
export function answerText(note) {
    if (note.sent) {
        return note.sent;
    }
    const option = note.options.find((o) => o.id === note.optionId);
    return [option?.body, serverTrim(note.body)].filter(Boolean).join('\n');
}

// 書きかけの答えは、質問ごとに、この端末にだけ残す（お名前は残さない）。質問の ID で持つので、リンクを作り直しても残る
const DRAFT = 'answer-draft-';

function readDraft(id) {
    try {
        return JSON.parse(localStorage.getItem(DRAFT + id)) ?? {};
    } catch {
        return {};
    }
}

function removeDraft(id) {
    try {
        localStorage.removeItem(DRAFT + id);
    } catch {
        // 端末に残せない設定のとき（残っていないので、消す物も無い）
    }
}

// 期限が過ぎた質問の書きかけを消す
function sweepDrafts() {
    try {
        Object.keys(localStorage)
            .filter((key) => key.startsWith(DRAFT))
            .map((key) => key.slice(DRAFT.length))
            .filter((id) => !(new Date(readDraft(id).until) > new Date()))
            .forEach(removeDraft);
    } catch {
        // 端末に残せない設定のとき
    }
}

export function useAnswerBoard(token) {
    // リンクの文字は、サーバのアクセスログに残らないように、URL でなくヘッダーで送る（#244）。
    // ヘッダーに入れられない文字（日本語など）が混ざったリンクも、送って「無いリンク」（404）にするため、エンコードする
    const headers = { 'X-Answer-Token': encodeURIComponent(token) };
    const { data, error, loading, reload } = useApiGet('/api/answer', { headers });
    const notes = ref([]);
    const sending = ref(false);
    // 書きかけを端末に残せたか。残せないときだけ、閉じると消えることを知らせる
    const draftsKept = ref(true);

    const wall = computed(() => notes.value.filter((n) => !n.boxed && !n.sent));
    const box = computed(() => notes.value.filter((n) => n.boxed && !n.sent));
    const ready = computed(() => box.value.filter((n) => !isDead(n)));
    const sent = computed(() => notes.value.filter((n) => n.sent));
    const answered = computed(() => wall.value.filter((n) => hasAnswer(n) && !isDead(n)));
    const blank = computed(() => wall.value.filter((n) => !hasAnswer(n) && !isDead(n)));

    function newNote(q) {
        const draft = readDraft(q.id);
        return {
            id: q.id,
            question: q.body,
            options: q.options,
            expiresAt: q.expires_at,
            optionId: q.options.some((o) => o.id === draft.optionId) ? draft.optionId : null,
            body: typeof draft.body === 'string' ? draft.body : '',
            boxed: false,
            held: draft.held === true,
            err: '',
            unsure: false,
            sent: '',
        };
    }

    // もう一度送れる理由（net・busy・invalid）と、リンクが無い理由（link）を付ける。
    // 429（busy）は受け付けられなかっただけなので、前に送った答えが届いたか分からないことは変わらない
    function markRetry(note, err) {
        note.unsure = err === 'net' || (err === 'busy' && note.unsure);
        note.err = err;
    }

    // サーバが返した理由（8-1・8-2）を付箋に付ける。通信が切れて送れたか分からなかった付箋が回答済みなら、「届いています」にする
    function markGone(note, reason) {
        note.err = reason === 'answered' && note.unsure ? 'arrived' : reason;
    }

    // 読み直した一覧を付箋に入れる。答えられなくなった付箋は、書いた答えと一緒に残し、理由を付ける
    function merge({ questions, gone_questions: gone }) {
        for (const note of notes.value) {
            if (note.sent) {
                continue;
            }
            if (questions.some((q) => q.id === note.id)) {
                note.err = isDead(note) ? '' : note.err;
            } else {
                markGone(note, gone.find((q) => q.id === note.id)?.reason ?? 'closed');
            }
        }
        const known = new Set(notes.value.map((n) => n.id));
        notes.value.push(...questions.filter((q) => !known.has(q.id)).map(newNote));
    }

    // 送っている間の一覧は使わない（自分が今送った質問を「回答済み」にしてしまうため）。送り終えたら読み直す
    watch(data, (res) => {
        if (res && !sending.value) {
            merge(res.data);
        }
    });

    function write(note, change) {
        save(Object.assign(note, change, { held: false }));
    }

    function save(note) {
        if (!hasAnswer(note)) {
            removeDraft(note.id);
            return;
        }
        try {
            localStorage.setItem(DRAFT + note.id, JSON.stringify({ optionId: note.optionId, body: note.body, held: note.held, until: note.expiresAt }));
            draftsKept.value = true;
        } catch {
            draftsKept.value = false;
        }
    }

    function put(note) {
        save(Object.assign(note, { boxed: true, held: false }));
    }

    function takeOut(note) {
        save(Object.assign(note, { boxed: false, held: true, err: '', unsure: false }));
    }

    // 答えた付箋をフォルダに集める。壁へ戻した物は、ほかに送る物が無いときだけ集める
    function gather() {
        const fresh = answered.value.filter((n) => !n.held);
        (fresh.length || ready.value.length ? fresh : answered.value).forEach(put);
    }

    async function sendOne(note, name) {
        const body = serverTrim(note.body);
        const res = await api.post(`/api/answer/questions/${note.id}`, {
            ...(note.optionId !== null && { question_option_id: note.optionId }),
            ...(body && { body }),
            ...(name && { respondent_name: name }),
        }, headers);
        note.sent = [res.data.option_body, res.data.body].filter(Boolean).join('\n');
        note.err = '';
        removeDraft(note.id);
    }

    function markFailed(note, e) {
        if (e.status === 410) {
            markGone(note, GONE.includes(e.body?.reason) ? e.body.reason : 'closed');
            return;
        }
        markRetry(note, { 404: 'link', 422: 'invalid', 429: 'busy' }[e.status] ?? 'net');
    }

    // フォルダの中を 1 つずつ送る。1 つが受け付けられなくても、残りは送る。通信が切れたとき（状態コードが無い）と、
    // 回数の上限を超えたとき（429）は、続けても送れないので、そこで止める
    // 返す数は、このとき送れた件数・返事は無かったが届いていた件数・まだ送れていない付箋（前から理由が付いて残っている物も）
    async function send(name) {
        sending.value = true;
        const list = ready.value;
        let offline = false;
        let busy = false;
        for (const note of list) {
            if (offline) {
                markRetry(note, 'net');
                continue;
            }
            if (busy) {
                markRetry(note, 'busy');
                continue;
            }
            try {
                await sendOne(note, serverTrim(name));
            } catch (e) {
                markFailed(note, e);
                offline = e.status === undefined;
                busy = e.status === 429;
            }
        }
        if (offline) {
            // 返事だけが途切れて、答えは届いていることがある。伝える前に、一覧を読み直して確かめる
            const before = data.value;
            await reload();
            if (data.value !== before) {
                merge(data.value.data);
            }
        } else {
            reload();
        }
        sending.value = false;
        return {
            ok: list.filter((n) => n.sent).length,
            arrived: list.filter((n) => n.err === 'arrived').length,
            ng: box.value.filter((n) => n.err !== 'arrived'),
        };
    }

    // ほかのタブやアプリから戻ったら読み直す
    function refresh() {
        if (document.visibilityState === 'visible' && !loading.value && !sending.value) {
            reload();
        }
    }

    onMounted(() => {
        sweepDrafts();
        window.addEventListener('focus', refresh);
        document.addEventListener('visibilitychange', refresh);
    });
    onUnmounted(() => {
        window.removeEventListener('focus', refresh);
        document.removeEventListener('visibilitychange', refresh);
    });

    return { data, error, loading, notes, wall, box, ready, sent, answered, blank, sending, draftsKept, write, put, takeOut, gather, send };
}

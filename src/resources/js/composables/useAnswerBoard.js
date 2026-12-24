// お客様の回答ページ（API 仕様 8章）の付箋。質問の一覧（8-1）を付箋にし、書きかけの答えを端末に残し、まとめて送る（8-2）。
//
// 付箋 1 枚の中身：
//   id・question・options・expiresAt … 8-1 の質問
//   optionId・body … お客様の答え（書きかけ）
//   boxed … 送るフォルダの中か。held … フォルダから壁へ戻したか（戻した物は、直すまで集め直さない）
//   err … 送れない理由（WHY のどれか。無ければ空）。sent … 送れた答え（8-2 の返事から作る）
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { api } from '../api/client';
import { serverTrim } from '../utils/serverTrim';
import { useApiGet } from './useApiGet';

// 送れない理由の文。net（通信の失敗）と invalid（422）は、もう一度送れる
const WHY = {
    expired: '回答期限を過ぎたため、送信できません。開発担当者にお問い合わせください。',
    answered: 'この質問は、すでに回答されています。',
    closed: 'この質問は取り下げられました。回答の必要はありません。',
    link: 'このリンクは使用できなくなりました。開発担当者にお問い合わせください。',
    net: '送信できませんでした。通信環境を確認して、もう一度お試しください。',
    invalid: '送信できませんでした。回答の内容を確認してください。',
};
const DEAD = ['expired', 'answered', 'closed', 'link'];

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

export function useAnswerBoard(path) {
    const { data, error, loading, reload } = useApiGet(path);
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
            held: false,
            err: '',
            sent: '',
        };
    }

    // 読み直した一覧を付箋に入れる。答えられなくなった付箋は、書いた答えと一緒に残し、理由を付ける
    function merge({ questions, answered_question_ids: answeredIds }) {
        for (const note of notes.value) {
            if (note.sent) {
                continue;
            }
            if (questions.some((q) => q.id === note.id)) {
                note.err = isDead(note) ? '' : note.err;
            } else if (answeredIds.includes(note.id)) {
                note.err = 'answered';
            } else if (!isDead(note) || note.err === 'link') {
                // 送ったときにサーバが返した理由（410）があれば、そちらを残す。端末の時計はずれていることがある
                note.err = new Date(note.expiresAt) <= new Date() ? 'expired' : 'closed';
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
        Object.assign(note, change, { held: false });
        if (!hasAnswer(note)) {
            removeDraft(note.id);
            return;
        }
        try {
            localStorage.setItem(DRAFT + note.id, JSON.stringify({ optionId: note.optionId, body: note.body, until: note.expiresAt }));
            draftsKept.value = true;
        } catch {
            draftsKept.value = false;
        }
    }

    function put(note) {
        Object.assign(note, { boxed: true, held: false });
    }

    function takeOut(note) {
        Object.assign(note, { boxed: false, held: true, err: '' });
    }

    // 答えた付箋をフォルダに集める。壁へ戻した物は、ほかに送る物が無いときだけ集める
    function gather() {
        const fresh = answered.value.filter((n) => !n.held);
        (fresh.length || ready.value.length ? fresh : answered.value).forEach(put);
    }

    async function sendOne(note, name) {
        const body = serverTrim(note.body);
        const res = await api.post(`${path}/questions/${note.id}`, {
            ...(note.optionId !== null && { question_option_id: note.optionId }),
            ...(body && { body }),
            ...(name && { respondent_name: name }),
        });
        note.sent = [res.data.option_body, res.data.body].filter(Boolean).join('\n');
        note.err = '';
        removeDraft(note.id);
    }

    function reasonOf(e) {
        if (e.status === 410) {
            return DEAD.includes(e.body?.reason) ? e.body.reason : 'closed';
        }
        return { 404: 'link', 422: 'invalid' }[e.status] ?? 'net';
    }

    // フォルダの中を 1 つずつ送る。1 つが受け付けられなくても、残りは送る。通信が切れたら（状態コードが無い）、そこで止める
    async function send(name) {
        sending.value = true;
        const list = ready.value;
        let offline = false;
        for (const note of list) {
            if (offline) {
                note.err = 'net';
                continue;
            }
            try {
                await sendOne(note, serverTrim(name));
            } catch (e) {
                note.err = reasonOf(e);
                offline = e.status === undefined;
            }
        }
        sending.value = false;
        reload();
        return { ok: list.filter((n) => n.sent), ng: list.filter((n) => !n.sent) };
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

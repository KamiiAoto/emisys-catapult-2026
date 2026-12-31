// お客様の回答ページ（API 仕様 8章）の質問と回答。質問の一覧（8-1）を読み、書きかけの答えを端末に残し、まとめて送る（8-2）。
//
// 質問 1 つの中身：
//   id・body・options・expiresAt … 8-1 の質問
//   optionId・text … お客様の答え（書きかけ）
//   err … 送れない理由（WHY のどれか。無ければ空）。unsure … 前に送った答えの返事が無く、届いたか分からないか
//   edited … 届いたか分からない答えを、その後で書き換えたか
//   sent … 送れた答え（8-2 の返事）。まだなら null
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { api } from '../api/client';
import { deviceStore } from '../utils/deviceStore';
import { serverTrim } from '../utils/serverTrim';
import { useApiGet } from './useApiGet';

// 送れない理由の文。net（通信の失敗）・busy（429。回数の上限）・invalid（422）は、もう一度送れる
const WHY = {
    expired: '回答期限を過ぎました。開発担当者にお問い合わせください。',
    answered: 'この質問は、すでに回答されています。',
    // 送ったが返事が無く、後で回答済みと分かったとき。自分の回答か、ほかの人の回答かは見分けられない
    unknown: 'この質問には、すでに回答が届いています。送信中に通信が途切れたため、ご自身の回答かどうかは確認できません。開発担当者にご確認ください。',
    closed: 'この質問は取り下げられました。回答の必要はありません。',
    link: 'このリンクは使用できなくなりました。開発担当者にお問い合わせください。',
    net: '送信できませんでした。通信環境を確認して、もう一度お試しください。',
    busy: 'ただいま混み合っています。1 分ほど待ってから、もう一度お試しください。',
    invalid: '送信できませんでした。回答の内容を確認してください。',
};
const GONE = ['expired', 'answered', 'closed'];
const DEAD = [...GONE, 'unknown', 'link'];

export const whyText = (question) => WHY[question.err] ?? '';
export const isDead = (question) => DEAD.includes(question.err);
export const hasAnswer = (question) => question.optionId !== null || serverTrim(question.text) !== '';

// 書いた答えを、文にする（もう答えられない質問で見せる）
export function answerText(question) {
    const option = question.options.find((o) => o.id === question.optionId);
    return [option?.body, serverTrim(question.text)].filter(Boolean).join('\n');
}

// constants/status.js の ANSWER_STATUS の値。todo・draft の質問だけが答えられる
// done は自分の答えが届いた質問。answered は、回答済みで、ここで書いた答えはもう送れない質問
export function stateOf(question) {
    if (question.sent) {
        return 'done';
    }
    if (question.err === 'unknown') {
        return 'answered';
    }
    if (isDead(question)) {
        return question.err;
    }
    return hasAnswer(question) ? 'draft' : 'todo';
}

// 書きかけの答えは、質問ごとに、この端末にだけ残す（お名前は残さない）。質問の ID で持つので、リンクを作り直しても残る
const drafts = deviceStore('answer-draft-');

export function useAnswers(token) {
    // リンクの文字は、サーバのアクセスログに残らないように、URL でなくヘッダーで送る（#244）。
    // ヘッダーに入れられない文字（日本語など）が混ざったリンクも、送って「無いリンク」（404）にするため、エンコードする
    const headers = { 'X-Answer-Token': encodeURIComponent(token) };
    const { data, error, loading, reload } = useApiGet('/api/answer', { headers });
    const questions = ref([]);
    const sending = ref(false);
    // 書きかけを端末に残せたか。残せないときだけ、閉じると消えることを知らせる
    const draftsKept = ref(true);

    const ready = computed(() => questions.value.filter((q) => stateOf(q) === 'draft'));

    function newQuestion(q) {
        const draft = drafts.read(q.id);
        return {
            id: q.id,
            body: q.body,
            options: q.options,
            expiresAt: q.expires_at,
            optionId: q.options.some((o) => o.id === draft.optionId) ? draft.optionId : null,
            text: typeof draft.body === 'string' ? draft.body : '',
            err: '',
            unsure: false,
            edited: false,
            sent: null,
        };
    }

    // もう一度送れる理由（net・busy・invalid）と、リンクが無い理由（link）を付ける。
    // 429（busy）は受け付けられなかっただけなので、前に送った答えが届いたか分からないことは変わらない
    function markRetry(question, err) {
        question.unsure = err === 'net' || (err === 'busy' && question.unsure);
        question.edited = err !== 'net' && question.edited;
        question.err = err;
    }

    // サーバが返した理由（8-1・8-2）を付ける
    function markGone(question, reason) {
        question.err = reason === 'answered' && question.unsure ? 'unknown' : reason;
    }

    function markSent(question, sent) {
        question.sent = sent;
        question.err = '';
        drafts.remove(question.id);
    }

    // 読み直した一覧を入れる。答えられなくなった質問は、書いた答えと一緒に残し、理由を付ける
    function merge({ questions: list, gone_questions: gone }) {
        for (const question of questions.value) {
            if (question.sent) {
                continue;
            }
            if (list.some((q) => q.id === question.id)) {
                question.err = isDead(question) ? '' : question.err;
            } else {
                markGone(question, gone.find((q) => q.id === question.id)?.reason ?? 'closed');
            }
        }
        const known = new Set(questions.value.map((q) => q.id));
        questions.value.push(...list.filter((q) => !known.has(q.id)).map(newQuestion));
    }

    // 送っている間の一覧は使わない（自分が今送った質問を「回答済み」にしてしまうため）。送り終えたら読み直す
    watch(data, (res) => {
        if (res && !sending.value) {
            merge(res.data);
        }
    });

    // 答えを書き換える（change は { optionId } か { text }）。前に送れなかった理由は消す
    function write(question, change) {
        Object.assign(question, change, { err: '', edited: question.unsure });
        if (!hasAnswer(question)) {
            drafts.remove(question.id);
            return;
        }
        draftsKept.value = drafts.write(question.id, { optionId: question.optionId, body: question.text, until: question.expiresAt });
    }

    async function sendOne(question, name) {
        const body = serverTrim(question.text);
        const res = await api.post(`/api/answer/questions/${question.id}`, {
            ...(question.optionId !== null && { question_option_id: question.optionId }),
            ...(body && { body }),
            ...(name && { respondent_name: name }),
        }, headers);
        markSent(question, res.data);
    }

    // 返事だけが途切れた答え（lost）が、すぐ後の一覧で回答済みなら、届いたとみて、送れた物にする
    function markDelivered(lost, { gone_questions: gone }) {
        for (const question of lost) {
            if (gone.some((q) => q.id === question.id && q.reason === 'answered')) {
                const option = question.options.find((o) => o.id === question.optionId);
                markSent(question, { option_label: option?.label ?? null, body: serverTrim(question.text) });
            }
        }
    }

    function markFailed(question, e) {
        if (e.status === 410) {
            markGone(question, GONE.includes(e.body?.reason) ? e.body.reason : 'closed');
            return;
        }
        markRetry(question, { 404: 'link', 422: 'invalid', 429: 'busy' }[e.status] ?? 'net');
    }

    // 答えた質問を 1 つずつ送り、送ろうとした質問を返す。1 つが受け付けられなくても、残りは送る。
    // 通信が切れたとき（状態コードが 0）と、回数の上限を超えたとき（429）は、続けても送れないので、そこで止める
    async function send(name) {
        sending.value = true;
        const list = ready.value;
        // 止めた理由（net・busy）
        let stopped = '';
        // 届いたか分からない答えがあるか（返事が無い・途中のサーバの失敗）
        let unsure = false;
        // そのうち、今回初めて送った物
        const lost = [];
        for (const question of list) {
            const first = !question.unsure;
            if (stopped) {
                // 送っていないので、届いたか分からない物（unsure）にはしない
                question.err = stopped;
                continue;
            }
            try {
                await sendOne(question, serverTrim(name));
            } catch (e) {
                markFailed(question, e);
                unsure ||= question.unsure;
                if (first && question.unsure) {
                    lost.push(question);
                }
                if (!e.status || e.status === 429) {
                    stopped = question.err;
                }
            }
        }
        if (unsure) {
            // 返事だけが途切れて、答えは届いていることがある。伝える前に、一覧を読み直して確かめる
            const before = data.value;
            await reload();
            if (data.value !== before) {
                markDelivered(lost, data.value.data);
                merge(data.value.data);
            }
        } else {
            reload();
        }
        sending.value = false;
        return list;
    }

    // ほかのタブやアプリから戻ったら読み直す
    function refresh() {
        if (document.visibilityState === 'visible' && !loading.value && !sending.value) {
            reload();
        }
    }

    onMounted(() => {
        drafts.sweep();
        window.addEventListener('focus', refresh);
        document.addEventListener('visibilitychange', refresh);
    });
    onUnmounted(() => {
        window.removeEventListener('focus', refresh);
        document.removeEventListener('visibilitychange', refresh);
    });

    return { data, error, questions, ready, sending, draftsKept, write, send };
}

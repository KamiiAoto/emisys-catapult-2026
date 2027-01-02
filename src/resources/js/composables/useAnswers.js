// お客様の回答ページ（API 仕様 8章）の質問と回答。質問の一覧（8-1）を読み、書きかけの答えを端末に残し、まとめて送る（8-2）。
//
// 質問 1 つの中身：
//   id・body・options・expiresAt … 8-1 の質問
//   optionId・text … お客様の答え（書きかけ）
//   err … 送れない理由（WHY のどれか。無ければ空）
//   unsure … 送ったが返事が無く、届いたか分からない物（{ answer, name }）。違う答えかお名前で送り直すと増える
//   checked … 返事が無かった後に読めた一覧に、まだ答えられる質問として載っていたか（載っていれば、そのときは届いていない）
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
    // 返事が無く、届いたか分からないとき。送り直しても、サーバは 2 回目を受け付けないので、二重にはならない
    unsure: '送信できたか確認できませんでした。通信環境を確認して、もう一度お試しください。',
    busy: 'ただいま混み合っています。1 分ほど待ってから、もう一度お試しください。',
    invalid: '送信できませんでした。回答の内容を確認してください。',
};
const GONE = ['expired', 'answered', 'closed'];
const DEAD = [...GONE, 'unknown', 'link'];

// 届いたか分からない答えを、その後で書き換えていたとき。書き換えた答えを、別のタブから送っていることもあるので、言い切らない
const EDITED_WHY = 'この質問には、すでに回答が届いています。変更後の内容が届いているかは確認できません。開発担当者にご確認ください。';

// 答えの中身。前に送った物と同じかを比べる
const answerOf = (question) => JSON.stringify([question.optionId, serverTrim(question.text)]);
export const hasAnswer = (question) => question.optionId !== null || serverTrim(question.text) !== '';
// 今の答えを送って返事が無く、その後の一覧でも、届いたかどうかが分かっていないか
const isUnsure = (question) => !question.checked && question.unsure.some((sent) => sent.answer === answerOf(question));
// 「送信できませんでした」と言い切れないか。回答済みの質問（unknown）では、違う答えに書き換えていれば、その答えは受け付けられていない。
// 答えを消しただけなら、書き換えた答えは無い
export const isUnknown = (question) => (question.err === 'unknown'
    ? !hasAnswer(question) || question.unsure.some((sent) => sent.answer === answerOf(question))
    : ['net', 'busy', 'link'].includes(question.err) && isUnsure(question));
export function whyText(question) {
    if (question.err === 'unknown' && !isUnknown(question)) {
        return EDITED_WHY;
    }
    return WHY[question.err === 'net' && isUnsure(question) ? 'unsure' : question.err] ?? '';
}
// 書いた答えが、届いていないと言い切れるか。回答済みの質問では、別のタブから送った答えが届いていることもある
export const isUnsent = (question) => !['answered', 'unknown'].includes(question.err) && !isUnknown(question);
export const isDead = (question) => DEAD.includes(question.err);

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
            unsure: [],
            checked: false,
            sent: null,
        };
    }

    // もう一度送れる理由（net・busy・invalid）と、リンクが無い理由（link）を付ける。
    // 429（busy）とリンクの作り直し（link）は、今の送信が受け付けられなかっただけなので、前に送った答えが届いたか分からないことは変わらない
    function markRetry(question, err, name) {
        if (err === 'net') {
            const answer = answerOf(question);
            if (!question.unsure.some((sent) => sent.answer === answer && sent.name === name)) {
                question.unsure.push({ answer, name });
            }
            question.checked = false;
        } else if (err === 'invalid') {
            question.unsure = [];
        }
        question.err = err;
    }

    function markSent(question, sent) {
        question.sent = sent;
        question.err = '';
        drafts.remove(question.id);
    }

    // サーバが返した理由（8-1・8-2）を付ける。回答済みで、送って返事が無かった答えが今の答えの 1 通りだけなら、それが届いたとみる。
    // 途中の一覧でまだ答えられた質問（checked）は、その後でほかの人が答えたのかもしれないので、届いたとはみない
    function markGone(question, reason) {
        if (reason === 'answered' && question.unsure.length === 1 && isUnsure(question)) {
            const option = question.options.find((o) => o.id === question.optionId);
            markSent(question, { option_label: option?.label ?? null, body: serverTrim(question.text) });
            return;
        }
        question.err = reason === 'answered' && question.unsure.length ? 'unknown' : reason;
    }

    // 読み直した一覧を入れる。答えられなくなった質問は、書いた答えと一緒に残し、理由を付ける
    function merge({ questions: list, gone_questions: gone }) {
        for (const question of questions.value) {
            if (question.sent) {
                continue;
            }
            if (list.some((q) => q.id === question.id)) {
                question.err = isDead(question) ? '' : question.err;
                question.checked = true;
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
        Object.assign(question, change, { err: '' });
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

    function markFailed(question, e, name) {
        if (e.status === 410) {
            markGone(question, GONE.includes(e.body?.reason) ? e.body.reason : 'closed');
            return;
        }
        markRetry(question, { 404: 'link', 422: 'invalid', 429: 'busy' }[e.status] ?? 'net', name);
    }

    // 答えた質問を 1 つずつ送り、送ろうとした質問を返す。1 つが受け付けられなくても、残りは送る。
    // 通信が切れたとき（状態コードが 0）と、回数の上限を超えたとき（429）は、続けても送れないので、そこで止める
    async function send(typedName) {
        sending.value = true;
        const name = serverTrim(typedName);
        const list = ready.value;
        // 止めた理由（net・busy）
        let stopped = '';
        // 届いたか分からない答えがあるか（返事が無い・途中のサーバの失敗）
        let unsure = false;
        for (const question of list) {
            if (stopped) {
                // 送っていないので、届いたか分からない物（unsure）にはしない
                question.err = stopped;
                continue;
            }
            try {
                await sendOne(question, name);
            } catch (e) {
                markFailed(question, e, name);
                unsure ||= question.unsure.length > 0;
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

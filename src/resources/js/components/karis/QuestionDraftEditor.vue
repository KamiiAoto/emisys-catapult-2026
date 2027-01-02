<script setup>
// 質問の下書きを書く・直す・送る欄（仮置き詳細 F4 の中で使う・API 仕様 7-2〜7-4）。
// - question が null なら、新しく手で書く（7-2）。下書きがあれば、それを直す（7-3）
// - 「回答ページに追加」は、直した所があれば先に保存してから、7-4（send）を呼ぶ。質問は、プロジェクトに 1 つの回答ページに出る。アプリはメールなどを送らない＝お客様には開発者が知らせる
// - AI の案（ai_body）と注意（ai_warnings）は、送る前に読めるように出す。仮置きの情報が変わった（ai_stale）ときは知らせる
// 親に知らせること：saved（保存した下書き）・found（新しく書いて保存しようとしたら、もうあった下書き）・sent（回答ページに追加した）・send-failed（送る前に保存したが、送れなかった。保存した下書きを渡す）・regenerate（AI で作りたい・作り直したい。置き換わる物があるかを渡す）・conflict（ほかの人が先に変えていた）・cancel（新しく書くのをやめた）
// - 保存・送る・AI で作っている間は、入力欄も触れないようにする（返事で書きかけが消えないように）
// - 保存中・送っている間の印は、仮置きごとに部品の外に持つ（composables/useKariPending.js・PR #73 のレビュー 1）
// - 7-3・7-4 には、画面が見ていた下書きの draft_version を送る。ほかの人が直していたら 409（draft_changed）になる（A2 #32・PR #115）
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { me } from '../../api/auth';
import { api } from '../../api/client';
import { confirmDialog } from '../../composables/useConfirm';
import { useKariPending, withKariPending } from '../../composables/useKariPending';
import { closeNotice, showNotice } from '../../composables/useNotice';
import { serverTrim } from '../../utils/serverTrim';
import BaseButton from '../ui/BaseButton.vue';
import InfoTip from '../ui/InfoTip.vue';
import StatusBadge from '../ui/StatusBadge.vue';
import UiIcon from '../ui/UiIcon.vue';

const props = defineProps({
    kariId: { type: Number, required: true },
    // 仮置きの説明（無ければ番号）。この画面を離れた後の知らせに、どの仮置きの質問かを出す
    kariName: { type: String, required: true },
    // 下書き（7-5 の形）。null なら新しく書く
    question: { type: Object, default: null },
    // 親（KariDetail）の印。この欄が出した頼みを、親が「自分の頼み」と見分けるのに使う
    owner: { type: Symbol, required: true },
    // 親が AI で作った・作り直した回数。変わったら、入力欄を AI の案（question）に置き換える
    aiRevision: { type: Number, default: 0 },
    // AI の案が入ったばかりか（親が、今の下書きの版で決める）
    aiFilled: { type: Boolean, default: false },
    // 親が AI で作り直している間は、ボタンを押せないようにする
    busy: { type: Boolean, default: false },
    // 親が AI で作り直している間は、「AI で作り直す」のボタンに「作っています」を出す
    generating: { type: Boolean, default: false },
});

const emit = defineEmits(['saved', 'found', 'sent', 'send-failed', 'regenerate', 'conflict', 'cancel']);

// 入力欄。選択肢は、並べた順にサーバが A・B・C… を振る（7-2）
const form = reactive({ body: '', dev_note: '', options: [] });
const decisionEdit = reactive({ subject: '', decision_item: '', unit: '', scope: '' });
let nextKey = 0;
// 入力欄に最後に入れた、サーバのメモ。今の欄と同じなら、この画面ではメモを直していない
let loadedNote = '';

function toForm(question) {
    form.body = question?.body ?? '';
    loadedNote = question?.dev_note ?? '';
    form.dev_note = loadedNote;
    form.options = (question?.options ?? []).map((option) => ({ key: nextKey++, body: option.body }));
    const ds = question?.decision_spec;
    decisionEdit.subject = ds?.subject ?? '';
    decisionEdit.decision_item = ds?.decision_item ?? '';
    decisionEdit.unit = ds?.unit ?? '';
    decisionEdit.scope = Array.isArray(ds?.scope) ? ds.scope.join(', ') : '';
}

const sourceMeta = computed(() => {
    const src = props.question?.generation_source ?? 'manual';
    if (src === 'decision_direct_template') {
        return { label: '直接生成（AI不使用・利用枠0）', cls: 'bg-teal-50 text-teal-900 ring-teal-300' };
    }
    if (src === 'ai_v3_1') {
        return { label: `AI生成（v3.1・${props.question?.generation_provider || 'external'}）`, cls: 'bg-indigo-50 text-indigo-900 ring-indigo-300' };
    }
    if (src === 'ai_v2' || src === 'ai_v1') {
        return { label: `AI生成（${src}・${props.question?.generation_provider || 'external'}）`, cls: 'bg-indigo-50 text-indigo-900 ring-indigo-300' };
    }
    return { label: '手書き下書き', cls: 'bg-gray-100 text-gray-800 ring-gray-300' };
});

function emitRegenerateWithDecision() {
    const scope = decisionEdit.scope
        .split(/[,、]/)
        .map((s) => s.trim())
        .filter(Boolean);
    emit('regenerate', {
        subject: decisionEdit.subject.trim(),
        decision_item: decisionEdit.decision_item.trim(),
        unit: decisionEdit.unit.trim(),
        scope,
    });
}

function noteChanged() {
    return form.dev_note.trim() !== loadedNote;
}

// 文・選択肢・メモが同じか
function sameContent(a, b) {
    return a.body === b.body
        && a.dev_note === b.dev_note
        && JSON.stringify(a.options.map((o) => o.body)) === JSON.stringify(b.options.map((o) => o.body));
}

// ほかの人が直した（作った）今の下書き。書きかけの入力とどちらを使うか、開発者が選ぶまで見せておく
const latest = ref(null);

// 別の下書きになったとき・保存で中身が変わったときは、入力欄をその中身にする。
// 同じ下書きを読み直しただけ（文・選択肢・メモがサーバで変わっていない）なら、書きかけの入力は残す。
// 例：仮置きの理由を保存すると、親が下書きを読み直し、ai_stale（AI の案が古いか）だけが変わる（PR #73 のレビュー）
// AI で作り直したとき（aiRevision が変わる）は、前と同じ案が返っても、お客様に送る文と選択肢を案に置き換える（PR #73 のレビュー C）。
// 開発者のメモはサーバでも残る（7-1）ので、保存していない書きかけのメモも入力欄に残す（PR #73 のレビュー E）。直していないメモは、今のサーバのメモにする
watch([() => props.question, () => props.aiRevision], ([next, revision], [prev, prevRevision] = []) => {
    if (next && prevRevision !== undefined && revision !== prevRevision) {
        const devNote = noteChanged() ? form.dev_note : null;
        toForm(next);
        form.dev_note = devNote ?? form.dev_note;
        // 置き換える前の文についての知らせと、ほかの人の下書きは消す
        latest.value = null;
        fieldErrors.value = {};
        errorText.value = '';
        message.value = '';
        return;
    }
    if (next && prev && next.id === prev.id && sameContent(next, prev)) {
        return;
    }
    // 書いている間に、ほかの人が下書きを作っていた・直していた。書いた物は残し、ほかの人の下書きも見せて、どちらを使うか選んでもらう
    const writing = prev ? !sameContent(prev, payload()) : prev === null && hasAnyInput();
    if (next && writing && !sameContent(next, payload())) {
        latest.value = next;
        return;
    }
    if (latest.value) {
        latest.value = null;
        errorText.value = '';
    }
    toForm(next);
}, { immediate: true });

const LABELS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

// 開発者のメモの欄を開いたか（書いてあるときは、いつも出す）
const noteOpened = ref(false);
const noteInput = ref(null);

async function openNote() {
    noteOpened.value = true;
    await nextTick();
    noteInput.value?.focus();
}

// AI が最初に作った文から直したか（直したときだけ、元の文を見比べられるように出す）
const aiBodyDiffers = computed(() => !!props.question?.ai_body && serverTrim(props.question.ai_body) !== serverTrim(form.body));

function addOption() {
    form.options.push({ key: nextKey++, body: '' });
}

function removeOption(index) {
    form.options.splice(index, 1);
}

// 送る中身。空の選択肢は送らない
function payload() {
    return {
        body: form.body.trim(),
        dev_note: form.dev_note.trim(),
        options: form.options.map((option) => ({ body: option.body.trim() })).filter((option) => option.body),
    };
}

// メモも入れて、何か書いてあるか
function hasAnyInput() {
    return hasInput.value || !!form.dev_note.trim();
}

// 質問か選択肢に、何か書いてあるか
const hasInput = computed(() => {
    const now = payload();
    return !!now.body || now.options.length > 0;
});
const aiLabel = computed(() => {
    if (props.generating) {
        return 'AI が作っています…';
    }
    return props.question ? 'AI で作り直す' : 'AI で作る';
});

// 保存した下書きと違うか（新しく書くときは、いつも「違う」）
const changed = computed(() => {
    if (!props.question) {
        return true;
    }
    const now = payload();
    return now.body !== props.question.body
        || now.dev_note !== props.question.dev_note
        || JSON.stringify(now.options.map((o) => o.body)) !== JSON.stringify(props.question.options.map((o) => o.body));
});

const pending = useKariPending(props.kariId);
const saving = computed(() => !!pending.draftSaving);
const sending = computed(() => !!pending.sending);
const message = ref('');
const errorText = ref('');
const fieldErrors = ref({});
const bodyInput = ref(null);

// 入力欄の下に出せる 422 の項目。選択肢の中身（options.0.body など）は、選択肢の欄の下に出す
function fieldOf(name) {
    if (name === 'body') {
        return 'body';
    }
    return name === 'options' || name.startsWith('options.') ? 'options' : null;
}

// 開発者が見て決めた下書きから変わっていたので、追加しなかったとき（7-4 の 409 の draft_changed と、下の send）
const DRAFT_CHANGED = '下書きか仮置きの情報が変わったため、回答ページに追加していません。質問を確認して、もう一度「回答ページに追加」を押してください。';

// failed は「保存できませんでした」など、できなかったことの文
function showError(e, failed) {
    if (e.status === 409) {
        emit('conflict');
    }
    if (e.status === 422 && e.body?.errors) {
        // 欄の下に出せない名前（dev_note など）は、上のエラーの欄に出す（何も出ない、を無くす＝PR #73 のレビュー 2）
        const byField = {};
        const others = [];
        for (const [name, messages] of Object.entries(e.body.errors)) {
            const field = fieldOf(name);
            if (field) {
                byField[field] = [...(byField[field] ?? []), ...messages];
            } else {
                others.push(...messages);
            }
        }
        fieldErrors.value = byField;
        if (others.length || !Object.keys(byField).length) {
            errorText.value = `${failed}：${others.length ? others.join(' ') : e.message}`;
        }
        return;
    }
    if (e.status === 409 && e.body?.reason === 'ai_stale') {
        // 送る前の確かめ（下の send）が抜けたときの守り（7-4）。親が下書きを読み直すので、もう一度押すと確かめが出る
        errorText.value = '仮置きの情報が変わったため、回答ページに追加していません。質問を確認して、もう一度「回答ページに追加」を押してください。';
        return;
    }
    if (e.status === 409 && e.body?.reason === 'draft_changed') {
        errorText.value = DRAFT_CHANGED;
        return;
    }
    if (e.status === 409) {
        errorText.value = `${failed}。ほかの人が先に変更した可能性があります。ページを再読み込みしてください。`;
        return;
    }
    errorText.value = `${failed}：${e.message}`;
}

// 保存する。新しければ作り（7-2）、あれば直した所だけ送る（7-3）。保存した下書きを返す。
// 7-3 には、画面が見ていた下書きの draft_version を送る（ほかの人の直しを、黙って上書きしないため）。
// version を渡すのは、ほかの人が直した下書きを見たうえで、書きかけの入力で上書きするときだけ。
// 保存できたら、入力欄を保存した中身（返事）にする（#147）。サーバは前後の見えない文字（ゼロ幅の空白など）も取り除いて入れるので、
// 押す前の入力のまま残すと「下書きを保存」が押せるままになる（中身が前と同じだと、上の watch は入力欄を書き換えない）。
// 保存している間は入力欄を触れないので、置き換えても書きかけの入力は消えない。
// メモは draft_version に入らない（7-5）ので、ほかの人が直していても 409 にならない。この画面で直していないメモは送らず、ほかの人のメモを残す
async function save(version = props.question?.draft_version) {
    const body = payload();
    if (props.question && !noteChanged()) {
        delete body.dev_note;
    }
    const res = props.question
        ? await api.patch(`/api/questions/${props.question.id}`, { ...body, draft_version: version })
        : await api.post(`/api/karis/${props.kariId}/questions`, body);
    toForm(res.data);
    return res.data;
}

// 7-3 が 409（draft_changed）のとき＝ほかの人が下書きを直していた。書きかけの入力は消さずに残し、今の下書き（7-5）も見せる。
// どちらを残すかは開発者が選ぶ（今の下書きに切り替える／書きかけの入力で上書きする）
const CHOOSE_DRAFT = 'ほかの人が先に下書きを変更しました。「ほかの人が直した下書き」で、どちらを使うか選んでください。';
function isDraftChanged(e) {
    return e.status === 409 && e.body?.reason === 'draft_changed';
}
async function showLatest() {
    emit('conflict');
    errorText.value = CHOOSE_DRAFT;
    try {
        const res = await api.get(`/api/questions/${props.question.id}`);
        latest.value = res.data.status === 'draft' ? res.data : null;
        if (!latest.value) {
            errorText.value = 'この質問は、もう回答ページに追加されています。ページを再読み込みしてください。';
        }
    } catch {
        latest.value = null;
        errorText.value = 'ほかの人が下書きを変更しましたが、読み込めませんでした。もう一度「下書きを保存」を押してください。';
    }
}
// 新しく書いた物の保存（7-2）が 409 のとき＝もう質問がある。ほかの人の下書きなら、読んで親に渡し、どちらを使うか選んでもらう（上の watch が見せる）。
// もう回答ページに追加されていた時などは、書いた文を写せるように、欄を残したまま知らせる。
// 同じ中身がもう保存されていて、することが無いときは false、ほかは true を返す
async function showFound() {
    emit('conflict');
    try {
        const kari = (await api.get(`/api/karis/${props.kariId}`)).data;
        const summary = kari.questions.find((q) => q.status === 'draft');
        const found = summary ? (await api.get(`/api/questions/${summary.id}`)).data : null;
        if (found?.status !== 'draft') {
            errorText.value = 'この仮置きの質問は、もう作られています。書いた文を使うときは、コピーしてから、ページを再読み込みしてください。';
            return true;
        }
        const same = sameContent(found, payload());
        if (!same) {
            errorText.value = CHOOSE_DRAFT;
        } else if (sending.value) {
            errorText.value = '同じ内容の下書きが、もう保存されていたため、回答ページに追加していません。もう一度「回答ページに追加」を押してください。';
        } else {
            message.value = '同じ内容の下書きが、もう保存されています';
        }
        emit('found', found);
        return !same || sending.value;
    } catch {
        errorText.value = 'ほかの人が先に質問を作りましたが、読み込めませんでした。もう一度お試しください。';
        return true;
    }
}
// 保存（7-2・7-3）の失敗のうち、移った先で知らせる物（text）と、どちらを使うか選んでもらう物を出す。出したら true。
// creating は、新しく作る頼み（7-2）だったか。頼んでいる間に、ほかの人の下書きが読み直しで届くことがあるので、頼む前に見ておく
async function showSaveError(e, creating, text) {
    if (tellIfLeft(text)) {
        return true;
    }
    if (isDraftChanged(e)) {
        await showLatest();
        tellIfLeft(text);
        return true;
    }
    if (e.status === 409 && creating) {
        if (await showFound()) {
            tellIfLeft(text);
        }
        return true;
    }
    return false;
}
// 今の下書きに切り替える（書きかけの入力は消える）。親が下書きを置き換え、入力欄もその中身にする。
// 中身が前と同じ（AI の案の下書きで、仮置きの情報だけが変わって 409 になったときなど）だと、上の watch は入力欄を書き換えないので、ここで置き換える（#147）
function useLatest() {
    const question = latest.value;
    closeNotice(noticeKey);
    latest.value = null;
    errorText.value = '';
    toForm(question);
    emit('saved', question);
}
// 書きかけの入力で上書きする。見せた「今の下書き」の draft_version で 7-3 を送る（その後にまた直されていれば、また 409）
async function overwriteLatest() {
    if (locked.value || !checkBody()) {
        return;
    }
    const version = latest.value?.draft_version;
    closeNotice(noticeKey);
    await withKariPending(pending, 'draftSaving', props.owner, async () => {
        try {
            const saved = await save(version);
            latest.value = null;
            message.value = '自分の入力で上書きしました';
            emit('saved', saved);
        } catch (e) {
            if (!await showSaveError(e, false, NOT_SAVED)) {
                showError(e, '保存できませんでした');
            }
        }
    });
}
// ほかの人の下書きを見せていて、まだどちらを使うか選んでいないか。選ぶまでは、保存も追加もしない。
// 新しく書いている間に入った下書きや、読み直した後は、画面の draft_version がもう今の下書きの物で、保存しても 409 にならず、黙って上書きしてしまう
function mustChoose() {
    if (!latest.value) {
        return false;
    }
    errorText.value = CHOOSE_DRAFT;
    return true;
}

function checkBody() {
    fieldErrors.value = {};
    errorText.value = '';
    message.value = '';
    if (!form.body.trim()) {
        fieldErrors.value = { body: ['質問を入力してください。'] };
        // 長い下書きで、欄が画面の外にあっても気づけるように
        bodyInput.value?.focus();
        bodyInput.value?.scrollIntoView?.({ block: 'center' });
        return false;
    }
    return true;
}

async function saveDraft() {
    if (locked.value || !checkBody() || mustChoose()) {
        return;
    }
    closeNotice(noticeKey);
    const creating = !props.question;
    await withKariPending(pending, 'draftSaving', props.owner, async () => {
        try {
            const saved = await save();
            latest.value = null;
            message.value = '下書きを保存しました';
            emit('saved', saved);
        } catch (e) {
            if (!await showSaveError(e, creating, NOT_SAVED)) {
                showError(e, '保存できませんでした');
            }
        }
    });
}

// この欄を離れたか（別の仮置き・ほかの画面へ移った）。離れた後も、送っている途中の頼みは続いている
let left = false;
onBeforeUnmount(() => {
    left = true;
});
// 離れた後に失敗したときは、移った先の画面で知らせる（この欄はもう無いので、エラーの文を出せない）。知らせたら true
const noticeKey = `kari-${props.kariId}`;
const userId = me.value?.id;
const NOT_SAVED = '質問の下書きを保存できませんでした。';
function tellIfLeft(text) {
    if (left) {
        showNotice(noticeKey, { userId, title: props.kariName, text, to: { name: 'karis.show', params: { kari: props.kariId } }, link: '仮置きを開く' });
    }
    return left;
}

async function send() {
    if (locked.value || !checkBody() || mustChoose()) {
        return;
    }
    const seen = props.question?.draft_version;
    const ok = await confirmDialog({
        title: '回答ページに追加しますか？',
        text: '追加した後は、質問と選択肢を変更できません。',
        ok: '追加する',
    });
    // 窓を出している間に、下書きの読み直しなどが終わることがあるので、送れるかをもう一度見る
    if (!ok || locked.value || !checkBody()) {
        return;
    }
    // 窓を出している間に、ほかの人の直しが画面に入っていたら、送らない（まだ見ていない中身を、お客様に出さないため）。
    // 書きかけの文があれば、どちらを使うかを先に選んでもらう
    if (mustChoose()) {
        return;
    }
    if (props.question?.draft_version !== seen) {
        errorText.value = DRAFT_CHANGED;
        return;
    }
    closeNotice(noticeKey);
    await withKariPending(pending, 'sending', props.owner, async () => {
        // 送る前に保存した下書き（保存しなかったときは null）
        let saved = null;
        let question = props.question;
        try {
            if (changed.value) {
                const creating = !props.question;
                try {
                    question = await save();
                } catch (e) {
                    // 保存の 409 は、下書きの保存と同じく、書きかけの入力を残して今の下書きを見せる（7-2・7-3）
                    if (await showSaveError(e, creating, '下書きを保存できなかったため、質問を回答ページに追加していません。')) {
                        return;
                    }
                    throw e;
                }
                saved = question;
                latest.value = null;
                emit('saved', question);
            }
            // AI の案が古いときは、送る前に確かめる（7-4）。送るなら accept_stale を true にする。
            // 保存を待つ間にほかの画面へ移っていたら、窓を出さずに、追加するのをやめる（移った先の画面に、前の仮置きの窓を出さないため）。
            // 下書きは保存してあり、戻ると「仮置きの情報が変わりました」が出る
            let acceptStale = false;
            if (question.requires_regeneration) {
                errorText.value = '最新の根拠で質問案を作り直してください。';
                return;
            }
            if (question.ai_stale) {
                if (tellIfLeft('仮置きの情報が変わったため、質問を回答ページに追加していません。')) {
                    return;
                }
                acceptStale = await confirmDialog({
                    title: 'このまま回答ページに追加しますか？',
                    text: 'AI の案を作った後に、仮置きの情報が変わりました。',
                    ok: 'このまま追加する',
                });
                if (!acceptStale) {
                    if (saved) {
                        emit('send-failed', saved);
                    }
                    return;
                }
            }
            // 送るのは、保存の返事（保存しなかったときは見ていた下書き）の draft_version（7-4）
            await api.post(`/api/questions/${question.id}/send`, {
                draft_version: question.draft_version,
                ...(acceptStale ? { accept_stale: true } : {}),
            });
            emit('sent');
        } catch (e) {
            if (tellIfLeft('質問を回答ページに追加できませんでした。')) {
                return;
            }
            showError(e, '回答ページに追加できませんでした');
            // 送る前に保存してから送れなかったときは、保存した下書きを渡して、親に読み直してもらう。
            // 親は送る途中の保存の後に読み直さない（送った後に読み直すため）ので、このままだと保存の返事のまま残る。
            // 保存を待つ間に理由を保存していると、保存の返事は「AI の案が古い」（ai_stale）を知らない（PR #73 の任意の指摘）。
            // 下書きか仮置きの情報が変わっていた（409 の draft_changed・ai_stale）ときも、保存していなくても今の中身を読み直す（7-4）
            const conflict = e.status === 409 && ['draft_changed', 'ai_stale'].includes(e.body?.reason);
            if (saved || conflict) {
                emit('send-failed', saved ?? question);
            }
        }
    });
}

const locked = computed(() => saving.value || sending.value || props.busy);

const inputClass = 'mt-1.5 block w-full rounded border-0 px-3 py-2 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600';
</script>


<template>
    <form
        class="space-y-5"
        novalidate
        @submit.prevent="saveDraft"
    >
        <div
            v-if="question"
            class="flex flex-wrap items-center gap-2 text-xs"
        >
            <span
                class="rounded px-2 py-0.5 font-semibold ring-1"
                :class="sourceMeta.cls"
            >
                出典: {{ sourceMeta.label }}
            </span>
            <span
                v-if="question.external_ai_called === false"
                class="text-gray-600"
            >
                外部AI呼出し: なし
            </span>
        </div>

        <div
            v-if="question?.decision_spec"
            class="space-y-2 rounded bg-teal-50/70 p-3 text-xs ring-1 ring-teal-200"
        >
            <p class="font-semibold text-teal-950">
                決定事項（開発者確認・修正可）
            </p>
            <p>{{ question.decision_spec.route_reason }}</p>
            <div class="grid gap-2 sm:grid-cols-2">
                <label class="block">
                    <span class="font-medium text-gray-700">質問対象</span>
                    <input
                        v-model="decisionEdit.subject"
                        type="text"
                        class="mt-0.5 block w-full rounded border-0 bg-white px-2 py-1 text-xs ring-1 ring-inset ring-teal-300"
                        :disabled="locked"
                    >
                </label>
                <label class="block">
                    <span class="font-medium text-gray-700">決める値・条件</span>
                    <input
                        v-model="decisionEdit.decision_item"
                        type="text"
                        class="mt-0.5 block w-full rounded border-0 bg-white px-2 py-1 text-xs ring-1 ring-inset ring-teal-300"
                        :disabled="locked"
                    >
                </label>
                <label class="block">
                    <span class="font-medium text-gray-700">単位</span>
                    <input
                        v-model="decisionEdit.unit"
                        type="text"
                        class="mt-0.5 block w-full rounded border-0 bg-white px-2 py-1 text-xs ring-1 ring-inset ring-teal-300"
                        :disabled="locked"
                    >
                </label>
                <label class="block">
                    <span class="font-medium text-gray-700">対象範囲（カンマ区切り）</span>
                    <input
                        v-model="decisionEdit.scope"
                        type="text"
                        class="mt-0.5 block w-full rounded border-0 bg-white px-2 py-1 text-xs ring-1 ring-inset ring-teal-300"
                        :disabled="locked"
                    >
                </label>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="text-[11px] text-gray-600">
                    反映先（非送信）: <code>{{ question.decision_spec.internal_binding?.file }}:{{ question.decision_spec.internal_binding?.start_line }}</code>
                </span>
                <BaseButton
                    variant="secondary"
                    :loading="generating"
                    :disabled="locked"
                    @click="emitRegenerateWithDecision"
                >
                    決定事項を反映して再生成
                </BaseButton>
            </div>
        </div>

        <div
            v-if="question?.ai_stale"
            class="flex flex-wrap items-center justify-between gap-3 rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-300"
            role="status"
        >
            <p class="flex gap-2">
                <UiIcon
                    name="warning"
                    class="mt-0.5"
                />
                AI の案を作った後に、仮置きの情報が変わりました。
            </p>
            <BaseButton
                variant="secondary"
                :loading="generating"
                :disabled="locked"
                @click="emit('regenerate')"
            >
                {{ generating ? 'AI が作っています…' : 'AI で作り直す' }}
            </BaseButton>
        </div>

        <!-- ほかの人が直した、今の下書き（7-3 の 409）。書きかけの入力は下の欄に残っている -->
        <div
            v-if="latest"
            class="rounded-md bg-blue-50 p-4 text-sm text-blue-950 ring-1 ring-blue-300"
            role="status"
            data-testid="latest-draft"
        >
            <p class="font-semibold">
                ほかの人が直した下書き
            </p>
            <p class="mt-1 whitespace-pre-wrap">
                {{ latest.body || '（未入力）' }}
            </p>
            <ul
                v-if="latest.options.length"
                class="mt-1 list-inside list-disc"
            >
                <li
                    v-for="option in latest.options"
                    :key="option.id"
                >
                    {{ option.label }}. {{ option.body }}
                </li>
            </ul>
            <p
                v-if="latest.dev_note"
                class="mt-2 whitespace-pre-wrap"
            >
                <span class="font-semibold">開発者のメモ</span><br>{{ latest.dev_note }}
            </p>
            <div class="mt-3 flex flex-wrap gap-2">
                <BaseButton
                    variant="secondary"
                    :disabled="locked"
                    @click="useLatest"
                >
                    この下書きに切り替える（自分の入力は消える）
                </BaseButton>
                <BaseButton
                    variant="secondary"
                    :disabled="locked"
                    @click="overwriteLatest"
                >
                    自分の入力で上書きする
                </BaseButton>
            </div>
        </div>

        <div>
            <div class="flex flex-wrap items-center gap-2">
                <label
                    for="question-body"
                    class="text-sm font-semibold"
                >
                    お客様への質問
                </label>
                <StatusBadge
                    v-if="question"
                    kind="question"
                    value="draft"
                />
                <p
                    v-if="aiFilled && !latest"
                    class="flex items-center gap-1 text-sm text-green-800"
                    role="status"
                >
                    <UiIcon name="check" />
                    AI の案を入れました
                </p>
                <button
                    v-if="!question?.ai_stale"
                    type="button"
                    class="ml-auto rounded text-sm font-medium text-blue-700 hover:underline focus-visible:outline-2 focus-visible:outline-blue-600 disabled:cursor-not-allowed disabled:opacity-50"
                    :disabled="locked"
                    :aria-busy="generating || undefined"
                    @click="emit('regenerate', !!question || hasInput)"
                >
                    {{ aiLabel }}
                </button>
            </div>
            <textarea
                id="question-body"
                ref="bodyInput"
                v-model="form.body"
                rows="3"
                class="field-sizing-content min-h-20"
                :class="inputClass"
                :disabled="locked"
                :aria-invalid="fieldErrors.body ? 'true' : undefined"
            />
            <p
                v-if="fieldErrors.body"
                class="mt-1 text-sm text-red-700"
            >
                {{ fieldErrors.body[0] }}
            </p>
        </div>

        <!-- AI が付けた注意（ai_warnings）。送る前に目に入るように、開かずに読める形で出す -->
        <div
            v-if="question?.ai_warnings?.length"
            class="flex gap-2 rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900"
        >
            <UiIcon
                name="warning"
                class="mt-0.5"
            />
            <div>
                <p class="font-semibold">
                    AI からの注意
                </p>
                <ul class="mt-0.5 space-y-0.5">
                    <li
                        v-for="warning in question.ai_warnings"
                        :key="warning"
                    >
                        {{ warning }}
                    </li>
                </ul>
            </div>
        </div>

        <fieldset>
            <legend class="flex items-center gap-1.5 text-sm font-semibold">
                選択肢
                <span class="font-normal text-gray-500">任意</span>
                <InfoTip label="選択肢">
                    お客様は、選択肢のほかに自由に書くこともできます。「その他」は入れなくてかまいません。
                </InfoTip>
            </legend>
            <ol
                v-if="form.options.length"
                class="mt-1.5 space-y-2"
            >
                <li
                    v-for="(option, index) in form.options"
                    :key="option.key"
                    class="flex items-center gap-2"
                >
                    <label
                        :for="`option-${option.key}`"
                        class="w-4 shrink-0 text-sm font-medium text-gray-600"
                    >
                        {{ LABELS[index] }}
                    </label>
                    <input
                        :id="`option-${option.key}`"
                        v-model="option.body"
                        type="text"
                        class="block w-full rounded border-0 px-3 py-2 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600"
                        :disabled="locked"
                    >
                    <button
                        type="button"
                        class="inline-flex size-9 shrink-0 items-center justify-center rounded text-gray-500 hover:bg-gray-100 hover:text-gray-900 focus-visible:outline-2 focus-visible:outline-blue-600 disabled:cursor-not-allowed disabled:opacity-50"
                        :aria-label="`選択肢 ${LABELS[index]} を削除`"
                        :disabled="locked"
                        @click="removeOption(index)"
                    >
                        <UiIcon name="close" />
                    </button>
                </li>
            </ol>
            <p
                v-if="fieldErrors.options"
                class="mt-1 text-sm text-red-700"
            >
                {{ fieldErrors.options[0] }}
            </p>
            <button
                type="button"
                class="mt-1.5 inline-flex items-center gap-1 rounded py-1.5 text-sm font-medium text-blue-700 hover:underline focus-visible:outline-2 focus-visible:outline-blue-600 disabled:cursor-not-allowed disabled:opacity-50"
                :disabled="locked || form.options.length >= LABELS.length"
                @click="addOption"
            >
                <UiIcon name="plus" />
                選択肢を追加
            </button>
        </fieldset>

        <!-- 開発者のメモは、書く時だけ欄を出す -->
        <div v-if="noteOpened || form.dev_note">
            <label
                for="question-dev-note"
                class="flex items-center gap-1.5 text-sm font-semibold"
            >
                開発者のメモ
                <span class="font-normal text-gray-500">任意</span>
            </label>
            <textarea
                id="question-dev-note"
                ref="noteInput"
                v-model="form.dev_note"
                rows="2"
                :class="inputClass"
                :disabled="locked"
                @input="noteOpened = true"
            />
        </div>
        <button
            v-else
            type="button"
            class="inline-flex items-center gap-1 rounded text-sm font-medium text-blue-700 hover:underline focus-visible:outline-2 focus-visible:outline-blue-600 disabled:cursor-not-allowed disabled:opacity-50"
            :disabled="locked"
            @click="openNote"
        >
            <UiIcon name="plus" />
            開発者のメモを書く
        </button>

        <!-- AI の元の文は、直した後だけ見比べられるように出す（直していなければ、上の欄と同じ文なので出さない） -->
        <details
            v-if="aiBodyDiffers"
            class="text-sm"
        >
            <summary class="cursor-pointer text-gray-700">
                AI が最初に作った文
            </summary>
            <p class="mt-1.5 whitespace-pre-line rounded bg-gray-50 p-3 text-gray-800">
                {{ question.ai_body }}
            </p>
        </details>

        <!-- 長い下書きでも、ボタンがいつも見えるように、画面の下に貼り付ける。押した結果の文も、隠れないようにこの中に出す -->
        <div
            data-bottom-bar
            class="sticky bottom-0 -mx-4 -mb-4 flex flex-wrap items-center gap-2 rounded-b-md border-t border-gray-200 bg-white px-4 py-3 sm:-mx-5 sm:-mb-5 sm:px-5"
        >
            <p
                v-if="message"
                class="basis-full text-sm text-green-800"
                role="status"
            >
                {{ message }}
            </p>
            <p
                v-if="errorText"
                class="basis-full text-sm text-red-700"
                role="alert"
            >
                {{ errorText }}
            </p>
            <BaseButton
                :loading="sending"
                :disabled="locked"
                @click="send"
            >
                回答ページに追加
            </BaseButton>
            <BaseButton
                type="submit"
                variant="secondary"
                :loading="saving"
                :disabled="locked || !changed"
            >
                下書きを保存
            </BaseButton>
            <BaseButton
                v-if="!question"
                variant="secondary"
                :disabled="locked"
                @click="emit('cancel')"
            >
                キャンセル
            </BaseButton>
        </div>
    </form>
</template>

<script>
import { shallowReactive } from 'vue';

// 使えなくなった URL → その後の URL（鍵は ID ＋ URL。サーバで読めなくなった URL は "" なので、ID も入れる）。
// 部品の外に覚えておくので、タブを移っても、前に始まっていた読み込みの返事が後から届いても、使えない URL に戻らない
const renewed = shallowReactive(new Map());
// 作り直しの返事を待っているプロジェクトの ID。タブを移って戻っても、もう一度は押せないようにする
const renewing = shallowReactive(new Set());
</script>

<script setup>
// お客様用の回答ページの URL をコピーするボタンと、作り直すボタン（#232・API 仕様 5-3 の answer_url・5-8）。
// URL はプロジェクトに 1 つで、作り直すまで変わらない。作り直すと、前の URL は使えなくなる（見せてはいけない人に渡してしまったとき）。
// どのタブからでもコピーできるように、プロジェクトの名前の横に置く（ProjectHeader）。
// URL の文字は、ふだんは出さない。コピーできなかったときだけ、自分で選んでコピーできるように、欄に出す
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { me } from '../../api/auth';
import { api } from '../../api/client';
import { confirmDialog } from '../../composables/useConfirm';
import { useCopy } from '../../composables/useCopy';
import { closeNotice, showNotice } from '../../composables/useNotice';
import BaseButton from '../ui/BaseButton.vue';
import UiIcon from '../ui/UiIcon.vue';

const props = defineProps({
    projectId: { type: Number, required: true },
    projectName: { type: String, required: true },
    // サーバで読めなくなったときは ""（5-3）
    url: { type: String, required: true },
});

const inputEl = ref(null);
const { state, copy, reset } = useCopy();

const keyOf = (url) => `${props.projectId} ${url}`;
const current = computed(() => {
    let { url } = props;
    while (renewed.has(keyOf(url))) {
        url = renewed.get(keyOf(url));
    }
    return url;
});
const busy = computed(() => renewing.has(props.projectId));
const renewText = ref('');
const errorText = ref('');

// 別の URL に変わったら、前の「コピーしました」を消す
watch(current, reset);

// now は、サーバに聞いた今の URL。before がもう使えないことを覚える。now から先の記録は消す（輪になって、探し終わらなくなるのを防ぐ）
function learn(before, now) {
    renewed.delete(keyOf(now));
    renewed.set(keyOf(before), now);
}

async function readUrl(projectId) {
    const { data } = await api.get(`/api/projects/${projectId}`);
    return data.answer_url;
}

// 欄を押したら全部選ぶ。既定の動き（押した所にカーソルを置く）は止める（WebKit では、選んだ範囲が外れるため）
function selectAll() {
    inputEl.value?.focus();
    inputEl.value?.select();
}

// 開いたままの画面では、ほかのメンバーが作り直して、もう使えない URL のことがある。今の URL だと確かめられたら true
async function isLatest() {
    const before = current.value;
    try {
        const now = await readUrl(props.projectId);
        if (now === before) {
            return true;
        }
        learn(before, now);
        errorText.value = 'URL が新しくなっていました。もう一度コピーしてください。';
    } catch (e) {
        errorText.value = `今の URL か確認できませんでした。${e.message}`;
    }
    return false;
}

async function copyUrl() {
    renewText.value = '';
    errorText.value = '';
    // 確かめ終わるのを待ってからコピーすると、Safari では、押した直後でないとみなされて断られる。先にコピーし、確かめてから「コピーしました」を出す
    await copy(current.value, isLatest());
    if (state.value === 'failed') {
        // 選んだ状態にして、そのままキーでコピーできるようにする
        await nextTick();
        selectAll();
    }
}

let left = false;
onBeforeUnmount(() => {
    left = true;
});

async function renew() {
    if (busy.value) {
        return;
    }
    const { projectId, projectName } = props;
    const before = current.value;
    const userId = me.value?.id;
    renewText.value = '';
    errorText.value = '';
    const ok = await confirmDialog({
        title: '回答ページの URL を作り直しますか？',
        text: '今の URL は使えなくなります。お客様には、新しい URL を送ってください。',
        ok: '作り直す',
        danger: true,
    });
    if (!ok || left) {
        return;
    }
    const noticeKey = `answer-link-${projectId}`;
    closeNotice(noticeKey);
    renewing.add(projectId);
    try {
        // 見ていた URL を送る。その間にほかのメンバーが作り直していたら、サーバが断る（409）ので、できたばかりの URL を止めない
        const { data } = await api.post(`/api/projects/${projectId}/answer-link`, { answer_url: before });
        learn(before, data.answer_url);
        renewText.value = '作り直しました。';
    } catch (e) {
        // 返事だけが届かず、サーバでは作り直せていることもあるので、今の URL を聞く
        const now = await readUrl(projectId).catch(() => null);
        if (now !== null && now !== before) {
            learn(before, now);
            renewText.value = e.status === 409 ? 'ほかのメンバーが先に作り直しました。' : '作り直しました。';
            return;
        }
        errorText.value = `${now === null ? '作り直せたか確認できませんでした。' : '作り直せませんでした。'}${e.message}`;
        // 待つ間にほかの画面へ移っていたら、移った先で知らせる（前の URL がまだ使えるかもしれないことに気づけるように）
        if (left) {
            showNotice(noticeKey, {
                userId,
                title: projectName,
                text: `回答ページの URL を${errorText.value}`,
                to: { name: 'karis.index', params: { project: projectId } },
                link: 'プロジェクトを開く',
            });
        }
    } finally {
        renewing.delete(projectId);
    }
}
</script>

<template>
    <div class="md:flex md:flex-col md:items-end">
        <p
            v-if="!current"
            class="text-sm text-red-700"
        >
            お客様用の回答ページの URL を表示できません。作り直しが必要です。
        </p>
        <div class="flex flex-wrap items-center gap-1">
            <!-- 「コピーしました」に変わっても、幅が変わらないようにする。作り直している間は、使えなくなる URL をコピーさせない -->
            <BaseButton
                v-if="current"
                variant="secondary"
                class="min-w-61"
                :disabled="busy"
                @click="copyUrl"
            >
                <UiIcon :name="state === 'done' ? 'check' : 'copy'" />
                {{ state === 'done' ? 'コピーしました' : '回答ページの URL をコピー' }}
            </BaseButton>
            <!-- disabled にすると、確認の窓から戻った選択が外れるので、aria-disabled にして renew() で止める -->
            <button
                type="button"
                class="min-h-9 rounded px-2 text-sm text-gray-600 hover:text-gray-900 hover:underline focus-visible:outline-2 focus-visible:outline-blue-600 aria-disabled:cursor-not-allowed aria-disabled:opacity-50"
                aria-label="回答ページの URL を作り直す"
                :aria-disabled="busy || undefined"
                @click="renew"
            >
                作り直す
            </button>
        </div>
        <p
            v-if="errorText"
            class="mt-2 text-sm text-red-700"
            role="alert"
        >
            {{ errorText }}
        </p>
        <p
            v-if="renewText"
            class="mt-2 text-sm text-gray-700"
            aria-hidden="true"
        >
            {{ renewText }}
        </p>
        <div
            v-if="current && !busy && state === 'failed'"
            class="mt-2 md:w-72 lg:w-88"
        >
            <p
                class="text-sm text-red-700"
                role="alert"
            >
                コピーできませんでした。URL を選んでコピーしてください。
            </p>
            <input
                id="answer-link"
                ref="inputEl"
                :value="current"
                readonly
                aria-label="お客様用の回答ページの URL"
                class="mt-1.5 block w-full rounded border-0 bg-white px-3 py-2 font-mono text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600"
                @focus="$event.target.select()"
                @mousedown.prevent="selectAll"
            >
        </div>
        <span
            class="sr-only"
            role="status"
        >{{ state === 'done' ? 'コピーしました' : renewText }}</span>
    </div>
</template>

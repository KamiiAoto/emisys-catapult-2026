<script setup>
// 仮置き一覧（F3 #16・API 仕様 6-1）。困りごと①「どこが仮置きか」②「直し忘れ」を、プロジェクトごとに一覧で見る画面。
// - 絞り込み（状態・警告あり・番号か説明の文字）は、この画面の URL（?status=…&warning=1&q=…）にも残す。
//   読み直しても、仮置き詳細から戻っても、同じ条件で出る。API にも同じ名前で付ける
// - 状態は 1 つを選ぶ（「すべて」で外す）。?status=a,b の形の URL を開いたときは、両方を選んだ形で出す
// - 警告があるときに何をすればよいかは、仮置き詳細に出す（utils/kariAdvice.js）
// - 「次の番号の目安」：番号はアプリが発行しない。開発者か AI が、この番号でコードに目印を書く（2026-12-08 の決定）
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import ProjectHeader from '../components/projects/ProjectHeader.vue';
import BaseButton from '../components/ui/BaseButton.vue';
import InfoTip from '../components/ui/InfoTip.vue';
import StatusBadge from '../components/ui/StatusBadge.vue';
import UiIcon from '../components/ui/UiIcon.vue';
import { useApiGet } from '../composables/useApiGet';
import { useCopy } from '../composables/useCopy';
import { KARI_STATUS } from '../constants/status';

const route = useRoute();
const router = useRouter();

// この画面の URL にある条件
const selectedStatuses = computed(() => String(route.query.status ?? '')
    .split(',')
    .filter((status) => status in KARI_STATUS));
const warningOnly = computed(() => route.query.warning === '1');
const keyword = computed(() => String(route.query.q ?? '').trim());
const filtered = computed(() => selectedStatuses.value.length > 0 || warningOnly.value || keyword.value !== '');

// API に付ける条件（6-1）。status はカンマでつなぐ
const apiPath = computed(() => {
    const params = [];
    if (selectedStatuses.value.length) {
        params.push(`status=${selectedStatuses.value.join(',')}`);
    }
    if (warningOnly.value) {
        params.push('warning=1');
    }
    if (keyword.value) {
        params.push(`q=${encodeURIComponent(keyword.value)}`);
    }
    const base = `/api/projects/${route.params.project}/karis`;
    return params.length ? `${base}?${params.join('&')}` : base;
});

const { data, error, loading } = useApiGet(apiPath);
const karis = computed(() => data.value?.data ?? null);
const nextCode = computed(() => data.value?.meta?.next_code ?? '');

// プロジェクトの名前と、状態ごとの数（5-3）。読めなくても一覧は出す
const { data: projectData, error: projectError, reload: reloadProject } = useApiGet(() => `/api/projects/${route.params.project}`);
// 条件を変えて一覧を読み直すときは、ボタンの数も読み直す（開いている間に、回答や取込みで変わるため）
watch(apiPath, (path, before) => {
    if (path.split('?')[0] === before.split('?')[0]) {
        reloadProject();
    }
});
const project = computed(() => projectData.value?.data ?? null);

// 状態で絞り込むボタン。count は、絞り込む前の数
const filters = computed(() => {
    const counts = project.value?.kari_counts;
    return [
        { value: '', label: 'すべて', count: counts && Object.values(counts).reduce((sum, count) => sum + count, 0) },
        ...Object.entries(KARI_STATUS).map(([value, { label }]) => ({ value, label, count: counts && (counts[value] ?? 0) })),
    ];
});

function isSelected(status) {
    return status ? selectedStatuses.value.includes(status) : selectedStatuses.value.length === 0;
}

const errorText = computed(() => {
    if (!error.value) {
        return '';
    }
    if (error.value.status === 404) {
        return 'このプロジェクトは見つかりません。';
    }
    if (error.value.status === 403) {
        return 'このプロジェクトのメンバーだけが見られます。';
    }
    return `読み込めませんでした：${error.value.message}`;
});

// 条件を変える。空の条件は URL に出さない
function setQuery(changes) {
    const query = { ...route.query, ...changes };
    for (const key of Object.keys(query)) {
        if (!query[key]) {
            delete query[key];
        }
    }
    router.replace({ query });
}

// 文字の検索は、Enter で決める（1文字ごとには API を呼ばない）。空にしたら、すぐに戻す
const keywordInput = ref(keyword.value);
watch(keyword, (value) => {
    keywordInput.value = value;
});
watch(keywordInput, (value) => {
    if (!value && keyword.value) {
        setQuery({ q: '' });
    }
});

function search() {
    setQuery({ q: keywordInput.value.trim() });
}

// 先に URL の条件を全部外し、その後で欄を空にする。
// 欄を先に空にすると、上の見張りが「検索だけを外す」移動を始め、状態と警告の条件が残る
async function clearFilters() {
    await router.replace({ query: {} });
    keywordInput.value = '';
}

// 目印の書き始め（KARI(Q-011): ）をコピーする。コメントの記号（// や #）は言語で違うので付けない
const { state: copyState, copy } = useCopy();

// 行のどこを押しても、仮置きの詳細を開く（#196）。題名のリンクは、キーボードと「新しいタブで開く」のために残す。
// リンクを行全体に重ねる CSS にしないのは、ファイル名をドラッグで選べなくなるため
function openKari(kari, event) {
    // 行の中のリンクはリンクに任せる。文字を選んでいるときは開かない
    if (event.target.closest('a') || window.getSelection()?.toString()) {
        return;
    }
    const to = { name: 'karis.show', params: { kari: kari.id } };
    if (event.ctrlKey || event.metaKey) {
        window.open(router.resolve(to).href, '_blank', 'noopener');
        return;
    }
    router.push(to);
}
</script>

<template>
    <!-- 説明や名前に長い URL が入っても横にはみ出さず、日本語は文節で折る -->
    <section class="space-y-5 wrap-anywhere [word-break:auto-phrase]">
        <ProjectHeader
            :project-id="route.params.project"
            :project="project"
            :error-status="projectError?.status"
            current="karis"
        >
            <template #end>
                <p
                    v-if="nextCode"
                    class="mt-2 flex items-center gap-1.5 text-sm text-gray-600 sm:mt-0"
                >
                    次の番号の目安
                    <button
                        type="button"
                        class="inline-flex items-center gap-1 rounded px-1.5 py-1 font-mono text-gray-900 hover:bg-gray-200"
                        :aria-label="`KARI(${nextCode}) をコピー`"
                        @click="copy(`KARI(${nextCode}): `)"
                    >
                        {{ nextCode }}
                        <UiIcon :name="copyState === 'done' ? 'check' : 'copy'" />
                    </button>
                    <span
                        :class="copyState === 'failed' ? 'text-red-700' : 'sr-only'"
                        role="status"
                    >{{ { done: 'コピーしました', failed: 'コピーできませんでした' }[copyState] }}</span>
                    <InfoTip label="次の番号の目安">
                        仮に決めた所のすぐ上に <span class="whitespace-nowrap font-mono">// KARI({{ nextCode }}): 説明</span> と書いて、もう一度取り込んでください。ほかの人がまだ取り込んでいない目印と、番号が重なることがあります。
                    </InfoTip>
                </p>
            </template>
        </ProjectHeader>

        <p
            v-if="error && !karis"
            class="text-sm text-red-700"
            role="alert"
        >
            {{ errorText }}
        </p>

        <template v-else>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-3">
                <div class="flex flex-wrap gap-1.5">
                    <div
                        class="contents"
                        role="group"
                        aria-label="状態で絞り込む"
                    >
                        <button
                            v-for="filter in filters"
                            :key="filter.value"
                            type="button"
                            :aria-pressed="isSelected(filter.value)"
                            class="inline-flex items-center gap-1.5 rounded px-3 py-1.5 text-sm ring-1 ring-inset focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600"
                            :class="isSelected(filter.value) ? 'bg-primary text-white ring-primary' : 'bg-white text-gray-700 ring-gray-300 hover:bg-gray-100'"
                            @click="setQuery({ status: filter.value })"
                        >
                            {{ filter.label }}
                            <span
                                v-if="filter.count !== undefined"
                                class="text-xs tabular-nums opacity-70"
                            >{{ filter.count }}</span>
                        </button>
                    </div>
                    <button
                        v-if="warningOnly || (project ? project.warning_count : projectError)"
                        type="button"
                        :aria-pressed="warningOnly"
                        class="inline-flex items-center gap-1.5 rounded px-3 py-1.5 text-sm ring-1 ring-inset focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600 sm:ml-2.5"
                        :class="warningOnly ? 'bg-amber-800 text-white ring-amber-800' : 'bg-white text-amber-900 ring-amber-300 hover:bg-amber-50'"
                        @click="setQuery({ warning: warningOnly ? '' : '1' })"
                    >
                        <UiIcon name="warning" />
                        警告
                        <span class="text-xs tabular-nums opacity-80">{{ project?.warning_count }}</span>
                    </button>
                </div>
                <form
                    class="relative w-full sm:ml-auto sm:w-64"
                    role="search"
                    @submit.prevent="search"
                >
                    <UiIcon
                        name="search"
                        class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-500"
                    />
                    <input
                        v-model="keywordInput"
                        type="search"
                        aria-label="番号か説明で検索"
                        placeholder="番号・説明で検索"
                        class="block w-full rounded border-0 bg-white py-2 pl-9 pr-3 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600"
                    >
                </form>
            </div>

            <p
                v-if="loading && !karis"
                class="text-sm text-gray-600"
            >
                読み込んでいます…
            </p>
            <p
                v-else-if="error"
                class="text-sm text-red-700"
                role="alert"
            >
                {{ errorText }}
            </p>
            <template v-else-if="karis">
                <!-- 状態ごとの数はボタンに出ているので、件数を見せるのは、検索と警告で絞り込んだときだけ -->
                <p
                    class="text-sm text-gray-600"
                    :class="keyword || warningOnly ? '' : 'sr-only'"
                    aria-live="polite"
                >
                    {{ karis.length }} 件
                </p>

                <div
                    v-if="!karis.length"
                    class="card space-y-4 px-4 py-10 text-center text-sm"
                >
                    <!-- 「条件を外す」の返事を待つ間は、同じ場所に「コードを取り込む」を出さない（続けて押すと、別の画面へ移ってしまう） -->
                    <template v-if="filtered || loading">
                        <p>条件に合う仮置きはありません。</p>
                        <BaseButton
                            variant="secondary"
                            @click="clearFilters"
                        >
                            条件を外す
                        </BaseButton>
                    </template>
                    <template v-else>
                        <p>まだ仮置きがありません。</p>
                        <BaseButton :to="{ name: 'projects.show', params: { project: route.params.project } }">
                            コードを取り込む
                        </BaseButton>
                    </template>
                </div>
                <ul
                    v-else
                    class="card divide-y divide-gray-100 overflow-hidden"
                    :class="loading ? 'opacity-60' : ''"
                >
                    <li
                        v-for="kari in karis"
                        :key="kari.id"
                        class="grid cursor-pointer gap-x-4 gap-y-1.5 px-4 py-3 hover:bg-gray-50 sm:grid-cols-[8.5rem_minmax(0,1fr)_auto]"
                        @click="openKari(kari, $event)"
                    >
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 sm:contents">
                            <span class="sm:col-start-1 sm:row-start-1 sm:pt-0.5">
                                <StatusBadge
                                    kind="kari"
                                    :value="kari.status"
                                />
                            </span>
                            <span
                                v-if="kari.warnings.length"
                                class="flex flex-wrap gap-x-3 gap-y-1 sm:col-start-3 sm:row-start-1 sm:flex-col sm:items-end sm:pt-0.5"
                            >
                                <StatusBadge
                                    v-for="warning in kari.warnings"
                                    :key="warning"
                                    kind="warning"
                                    :value="warning"
                                />
                            </span>
                        </div>
                        <div class="min-w-0 text-pretty sm:col-start-2 sm:row-start-1">
                            <RouterLink
                                :to="{ name: 'karis.show', params: { kari: kari.id } }"
                                class="font-medium leading-snug hover:text-blue-700 hover:underline"
                            >
                                {{ kari.description || '（説明なし）' }}
                            </RouterLink>
                            <p class="mt-1 flex flex-wrap gap-x-3 break-all text-xs text-gray-600">
                                <span class="font-mono">{{ kari.code }}</span>
                                <span
                                    v-if="kari.source_type === 'candidate_adopted'"
                                    class="ml-1.5 inline-block whitespace-nowrap rounded border border-violet-300 bg-violet-50 px-1.5 py-0.5 text-[10px] font-semibold text-violet-900"
                                >
                                    候補採用
                                </span>
                                <span
                                    v-else
                                    class="ml-1.5 inline-block whitespace-nowrap rounded border border-slate-200 bg-slate-50 px-1.5 py-0.5 text-[10px] font-medium text-slate-600"
                                >
                                    目印付き
                                </span>
                                <span
                                    v-for="location in kari.locations.slice(0, 2)"
                                    :key="location.id"
                                    class="font-mono"
                                >{{ location.file_path }}:{{ location.line }}</span>
                                <span v-if="kari.locations.length > 2">ほか {{ kari.locations.length - 2 }} か所</span>
                                <span v-if="kari.latest_question?.status === 'draft'">質問の下書きあり</span>
                            </p>
                        </div>
                    </li>
                </ul>
            </template>
        </template>
    </section>
</template>

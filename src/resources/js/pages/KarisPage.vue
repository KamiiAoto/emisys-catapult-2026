<script setup>
// 仮置き一覧（F3 #16・API 仕様 6-1）。困りごと①「どこが仮置きか」②「直し忘れ」を、プロジェクトごとに一覧で見る画面。
// - 絞り込み（状態・警告あり・番号か説明の文字）は、この画面の URL（?status=…&warning=1&q=…）にも残す。
//   読み直しても、仮置き詳細から戻っても、同じ条件で出る。API にも同じ名前で付ける
// - 警告は、言葉のバッジと、状態と組み合わせた一言（utils/kariAdvice.js）で出す（色だけで伝えない）
// - 「次の番号の目安」：番号はアプリが発行しない。開発者か AI が、この番号でコードに目印を書く（2026-12-08 の決定）。
//   取っておく（予約する）わけではないので、目安だと分かる言葉で出す（#72 のレビュー）
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import BackLink from '../components/ui/BackLink.vue';
import BaseButton from '../components/ui/BaseButton.vue';
import DataTable from '../components/ui/DataTable.vue';
import StatusBadge from '../components/ui/StatusBadge.vue';
import { useApiGet } from '../composables/useApiGet';
import { KARI_STATUS, questionStatus } from '../constants/status';
import { formatDateTime } from '../utils/datetime';
import { kariAdvice } from '../utils/kariAdvice';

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
// 表の行。警告から決めた一言（advice）を添える
const rows = computed(() => (karis.value ?? []).map((kari) => ({ ...kari, advice: kariAdvice(kari) })));
const nextCode = computed(() => data.value?.meta?.next_code ?? '');

// 見出しに出すプロジェクトの名前（5-3）。読めなくても一覧は出す
const { data: projectData } = useApiGet(() => `/api/projects/${route.params.project}`);
const projectName = computed(() => projectData.value?.data?.name ?? '');

const errorText = computed(() => {
    if (!error.value) {
        return '';
    }
    if (error.value.status === 404) {
        return 'このプロジェクトは見つかりません。';
    }
    if (error.value.status === 403) {
        return 'このプロジェクトは見られません（メンバーではありません）。';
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

function toggleStatus(status) {
    const next = selectedStatuses.value.includes(status)
        ? selectedStatuses.value.filter((s) => s !== status)
        : [...selectedStatuses.value, status];
    // URL の並びは、状態の順（未質問 → 回答待ち → …）にそろえる
    setQuery({ status: Object.keys(KARI_STATUS).filter((s) => next.includes(s)).join(',') });
}

function toggleWarning(event) {
    setQuery({ warning: event.target.checked ? '1' : '' });
}

// 文字の検索は、Enter か「探す」で決める（1文字ごとには API を呼ばない）
const keywordInput = ref(keyword.value);
watch(keyword, (value) => {
    keywordInput.value = value;
});

function search() {
    setQuery({ q: keywordInput.value.trim() });
}

function clearFilters() {
    keywordInput.value = '';
    router.replace({ query: {} });
}

const columns = [
    { key: 'code', label: '番号' },
    { key: 'status', label: '状態' },
    { key: 'description', label: '説明と場所' },
    { key: 'warnings', label: '警告' },
    { key: 'latest_question', label: '質問' },
    { key: 'updated_at', label: '更新' },
];

const ADVICE_TEXT = {
    red: 'text-red-800',
    amber: 'text-amber-900',
    blue: 'text-blue-800',
};

const inputClass = 'block w-full rounded border-0 px-3 py-2 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600';

// 行のどこを押しても、仮置きの詳細を開く（#196）。番号のリンクは、キーボードと「新しいタブで開く」のために残す。
// リンクを行全体に重ねる CSS（tr を position: relative にする形）にしないのは、2026-04 より前の WebKit（Safari）では tr が基準にならず、
// 違う行の仮置きが開くため（https://bugs.webkit.org/show_bug.cgi?id=240961）と、ファイル名をドラッグで選べなくなるため
function openKari(row, event) {
    // 行の中のリンク（番号・質問の「見る」）はリンクに任せる。文字を選んでいるときは開かない
    if (event.target.closest('a') || window.getSelection()?.toString()) {
        return;
    }
    const to = { name: 'karis.show', params: { kari: row.id } };
    if (event.ctrlKey || event.metaKey) {
        window.open(router.resolve(to).href, '_blank', 'noopener');
        return;
    }
    router.push(to);
}
</script>

<template>
    <section class="space-y-6">
        <BackLink :to="{ name: 'projects.index' }">
            プロジェクト一覧
        </BackLink>

        <header>
            <h1 class="text-2xl font-semibold">
                仮置き一覧
            </h1>
            <p
                v-if="projectName"
                class="mt-1 text-sm text-gray-600"
            >
                {{ projectName }}
            </p>
        </header>

        <div
            v-if="nextCode"
            class="card p-4 text-sm"
        >
            <p>
                次の番号の目安：<span class="font-mono text-base font-semibold">{{ nextCode }}</span>
            </p>
            <p class="mt-1 text-gray-600">
                新しく仮に決めた所は、そのコードのすぐ上に
                <code class="rounded bg-gray-100 px-1">// KARI({{ nextCode }}): 説明</code>
                と書いて、取り込み直してください。
            </p>
            <p class="mt-1 text-gray-600">
                この番号は、取り込んだ番号の続きです。アプリが番号を取っておくわけではないので、ほかの人がまだ取り込んでいない目印で同じ番号を使っていると、取り込んだ後に「要確認（2 か所にある）」が付きます。
            </p>
        </div>

        <div class="card space-y-3 p-4">
            <fieldset>
                <legend class="text-sm font-medium">
                    状態で絞る（いくつでも選べます）
                </legend>
                <div class="mt-2 flex flex-wrap gap-x-5 gap-y-2">
                    <label
                        v-for="(item, value) in KARI_STATUS"
                        :key="value"
                        class="inline-flex items-center gap-2 text-sm"
                    >
                        <input
                            type="checkbox"
                            class="size-4"
                            :checked="selectedStatuses.includes(value)"
                            @change="toggleStatus(value)"
                        >
                        {{ item.label }}
                    </label>
                </div>
            </fieldset>
            <label class="inline-flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    class="size-4"
                    :checked="warningOnly"
                    @change="toggleWarning"
                >
                ⚠ 警告があるものだけ
            </label>
            <form
                class="flex flex-wrap items-end gap-2"
                role="search"
                @submit.prevent="search"
            >
                <div class="min-w-64 flex-1">
                    <label
                        for="kari-search"
                        class="block text-sm font-medium"
                    >
                        番号か説明で探す
                    </label>
                    <input
                        id="kari-search"
                        v-model="keywordInput"
                        type="search"
                        placeholder="例：Q-003、キャンセル"
                        :class="['mt-1', inputClass]"
                    >
                </div>
                <BaseButton
                    type="submit"
                    variant="secondary"
                >
                    探す
                </BaseButton>
                <BaseButton
                    v-if="filtered"
                    variant="secondary"
                    @click="clearFilters"
                >
                    条件を外す
                </BaseButton>
            </form>
        </div>

        <p
            v-if="loading && !karis"
            class="text-sm text-gray-500"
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
            <p
                class="text-sm text-gray-700"
                aria-live="polite"
            >
                {{ filtered ? '条件に合う仮置き' : '仮置き' }}：{{ karis.length }} 件
                <span
                    v-if="loading"
                    class="text-gray-500"
                >（読み込んでいます…）</span>
            </p>
            <DataTable
                :columns="columns"
                :rows="rows"
                row-class="cursor-pointer hover:bg-gray-50"
                :empty-text="filtered ? '条件に合う仮置きはありません。' : 'まだ仮置きがありません。コードに目印を書いて取り込むと、ここに出ます。'"
                @row-click="openKari"
            >
                <template #cell-code="{ row }">
                    <RouterLink
                        :to="{ name: 'karis.show', params: { kari: row.id } }"
                        class="whitespace-nowrap font-mono font-semibold text-blue-700 underline hover:text-blue-900"
                    >
                        {{ row.code }}
                    </RouterLink>
                    <span
                        v-if="row.source_type === 'candidate_adopted'"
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
                </template>
                <template #cell-status="{ row }">
                    <StatusBadge
                        kind="kari"
                        :value="row.status"
                    />
                </template>
                <template #cell-description="{ row }">
                    <p>{{ row.description || '（説明なし）' }}</p>
                    <ul class="mt-1 space-y-0.5 text-xs text-gray-600">
                        <!-- 初めて見つかった時に書式が違う・目印の下にコードが無いと、場所の記録が無いまま仮置きができる（docs/marker.md 6章） -->
                        <li v-if="!row.locations.length">
                            場所の記録はまだありません
                        </li>
                        <li
                            v-for="location in row.locations"
                            :key="location.id"
                            class="font-mono"
                        >
                            {{ location.file_path }}:{{ location.line }}
                            <span
                                v-if="!location.marker_present"
                                class="font-sans"
                            >（目印なし）</span>
                        </li>
                    </ul>
                </template>
                <template #cell-warnings="{ row }">
                    <div
                        v-if="row.warnings.length"
                        class="flex flex-col items-start gap-1"
                    >
                        <StatusBadge
                            v-for="warning in row.warnings"
                            :key="warning"
                            kind="warning"
                            :value="warning"
                        />
                        <p
                            v-if="row.advice"
                            class="text-xs"
                            :class="ADVICE_TEXT[row.advice.tone]"
                        >
                            ⚠ {{ row.advice.text }}
                        </p>
                    </div>
                    <span
                        v-else
                        class="text-gray-500"
                    >—</span>
                </template>
                <!-- 一覧の API（6-1）は、終わった質問に回答が来たかを返さない。取り下げると仮置きは「未質問」に戻るので、仮置きの状態で見分ける -->
                <template #cell-latest_question="{ row }">
                    <RouterLink
                        v-if="row.latest_question"
                        :to="{ name: 'questions.show', params: { question: row.latest_question.id } }"
                        class="inline-flex items-center gap-1 whitespace-nowrap text-blue-700 underline hover:text-blue-900"
                    >
                        <StatusBadge
                            kind="question"
                            :value="questionStatus(row.latest_question.status, row.status !== 'unasked')"
                        />
                        <span class="text-xs">見る</span>
                    </RouterLink>
                    <span
                        v-else
                        class="text-gray-500"
                    >まだ</span>
                </template>
                <template #cell-updated_at="{ row }">
                    <span class="whitespace-nowrap text-xs text-gray-600">{{ formatDateTime(row.updated_at) }}</span>
                </template>
            </DataTable>
        </template>
    </section>
</template>

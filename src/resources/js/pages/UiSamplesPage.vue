<script setup>
// 共通の部品（ボタン・状態バッジ・カード・タブ・確認の窓・ⓘ・アイコン・表）の見本。開発中だけ開ける（/ui）。
// 表の中身は、モックの例の JSON（仮置きの一覧）。
import { computed, ref } from 'vue';
import { useApiGet } from '../composables/useApiGet';
import { confirmDialog } from '../composables/useConfirm';
import { STATUS_KINDS } from '../constants/status';
import BaseButton from '../components/ui/BaseButton.vue';
import DataTable from '../components/ui/DataTable.vue';
import InfoTip from '../components/ui/InfoTip.vue';
import StatusBadge from '../components/ui/StatusBadge.vue';
import TabList from '../components/ui/TabList.vue';
import UiIcon from '../components/ui/UiIcon.vue';

const KIND_NAMES = {
    kari: '仮置きの状態（kind="kari"）',
    warning: '仮置きの警告（kind="warning"）',
    question: '質問の状態（kind="question"）',
    import: '取込みの状態（kind="import"）',
};

const { data, error, loading } = useApiGet('/api/projects/1/karis');
const karis = computed(() => data.value?.data ?? []);

const columns = [
    { key: 'code', label: '番号' },
    { key: 'description', label: '説明' },
    { key: 'status', label: '状態' },
    { key: 'warnings', label: '警告' },
];

const saving = ref(false);
function pretendSave() {
    saving.value = true;
    setTimeout(() => {
        saving.value = false;
    }, 1500);
}

const TABS = [{ key: 'question', label: '質問' }, { key: 'history', label: '履歴', count: 3 }, { key: 'graph', label: 'コード構造グラフ' }];
const tab = ref('question');

const reply = ref('');
async function ask(danger) {
    const ok = await confirmDialog({ title: 'この質問を取り下げますか？', text: 'お客様は回答できなくなります。', ok: '取り下げる', danger });
    reply.value = ok ? 'true（進めてよい）' : 'false（やめる）';
}

const ICONS = ['info', 'external', 'check', 'warning', 'close', 'plus', 'copy', 'back'];
</script>

<template>
    <div class="space-y-10 break-words">
        <h1 class="text-2xl font-semibold">
            共通の部品
        </h1>

        <section class="space-y-3">
            <h2 class="text-lg font-semibold">
                ボタン（components/ui/BaseButton.vue）
            </h2>
            <div class="flex flex-wrap items-center gap-3">
                <BaseButton>primary</BaseButton>
                <BaseButton variant="secondary">
                    secondary
                </BaseButton>
                <BaseButton variant="danger">
                    danger
                </BaseButton>
                <BaseButton disabled>
                    disabled
                </BaseButton>
                <BaseButton
                    :loading="saving"
                    @click="pretendSave"
                >
                    押すと 1.5 秒 loading
                </BaseButton>
                <BaseButton
                    variant="secondary"
                    to="/projects"
                >
                    to（画面の移動）
                </BaseButton>
                <div class="rounded bg-primary p-2">
                    <BaseButton variant="inverse">
                        inverse
                    </BaseButton>
                </div>
            </div>
        </section>

        <section class="space-y-3">
            <h2 class="text-lg font-semibold">
                状態バッジ（components/ui/StatusBadge.vue）
            </h2>
            <div
                v-for="(items, kind) in STATUS_KINDS"
                :key="kind"
                class="space-y-1"
            >
                <p class="text-sm text-gray-600">
                    {{ KIND_NAMES[kind] }}
                </p>
                <div class="flex flex-wrap gap-2">
                    <StatusBadge
                        v-for="(item, value) in items"
                        :key="value"
                        :kind="kind"
                        :value="value"
                    />
                </div>
            </div>
        </section>

        <section class="space-y-3">
            <h2 class="text-lg font-semibold">
                カード（class="card"。中身は resources/css/app.css）
            </h2>
            <div class="card p-4 text-sm">
                白い面・薄い枠・薄い影。余白は使う所で足す（例：<code class="rounded bg-gray-100 px-1">class="card p-4"</code>）
            </div>
        </section>

        <section class="space-y-3">
            <h2 class="text-lg font-semibold">
                タブ（components/ui/TabList.vue）
            </h2>
            <div>
                <TabList
                    v-model="tab"
                    name="sample"
                    label="タブの見本"
                    :tabs="TABS"
                />
                <div
                    v-for="item in TABS"
                    v-show="item.key === tab"
                    :id="`sample-panel-${item.key}`"
                    :key="item.key"
                    role="tabpanel"
                    :aria-labelledby="`sample-tab-${item.key}`"
                    class="card rounded-t-none p-4 text-sm"
                >
                    「{{ item.label }}」の中身（使う側で書く）
                </div>
            </div>
        </section>

        <section class="space-y-3">
            <h2 class="text-lg font-semibold">
                確認の窓（composables/useConfirm.js の confirmDialog）
            </h2>
            <div class="flex flex-wrap items-center gap-3">
                <BaseButton
                    variant="secondary"
                    @click="ask(false)"
                >
                    ふつう
                </BaseButton>
                <BaseButton
                    variant="secondary"
                    @click="ask(true)"
                >
                    danger: true
                </BaseButton>
                <p
                    v-if="reply"
                    class="text-sm text-gray-700"
                    role="status"
                >
                    返事＝{{ reply }}
                </p>
            </div>
        </section>

        <section class="space-y-3">
            <h2 class="text-lg font-semibold">
                ⓘ の説明（components/ui/InfoTip.vue）
            </h2>
            <p class="flex items-center gap-1.5 text-sm">
                押すと、短い説明が出る
                <InfoTip label="見本">
                    毎回読む必要は無いが、知りたい人がいる説明を入れる。読まないと困る物は、画面にそのまま書く。
                </InfoTip>
            </p>
        </section>

        <section class="space-y-3">
            <h2 class="text-lg font-semibold">
                アイコン（components/ui/UiIcon.vue）
            </h2>
            <ul class="flex flex-wrap gap-x-5 gap-y-2 text-sm">
                <li
                    v-for="name in ICONS"
                    :key="name"
                    class="inline-flex items-center gap-1.5"
                >
                    <UiIcon :name="name" />
                    {{ name }}
                </li>
            </ul>
        </section>

        <section class="space-y-3">
            <h2 class="text-lg font-semibold">
                表（components/ui/DataTable.vue）
            </h2>
            <p class="text-sm text-gray-600">
                中身＝<code class="rounded bg-gray-100 px-1">GET /api/projects/1/karis</code>（モックなら karis/index.json）
            </p>
            <p
                v-if="loading"
                class="text-sm text-gray-500"
            >
                読み込んでいます…
            </p>
            <p
                v-else-if="error"
                class="text-sm text-red-700"
                role="alert"
            >
                読み込めませんでした：{{ error.message }}
            </p>
            <DataTable
                v-else
                :columns="columns"
                :rows="karis"
            >
                <template #cell-code="{ row }">
                    <RouterLink
                        :to="`/karis/${row.id}`"
                        class="whitespace-nowrap font-mono text-blue-700 underline"
                    >
                        {{ row.code }}
                    </RouterLink>
                </template>
                <template #cell-status="{ row }">
                    <StatusBadge
                        kind="kari"
                        :value="row.status"
                    />
                </template>
                <template #cell-warnings="{ row }">
                    <div class="flex flex-wrap gap-1">
                        <StatusBadge
                            v-for="warning in row.warnings"
                            :key="warning"
                            kind="warning"
                            :value="warning"
                        />
                    </div>
                </template>
            </DataTable>

            <p class="text-sm text-gray-600">
                行が無いとき
            </p>
            <DataTable
                :columns="columns"
                :rows="[]"
                empty-text="仮置きはまだありません"
            />
        </section>
    </div>
</template>

<script setup>
// 取込み1回分の結果（API 仕様 5-7）。途中・終わった・失敗した、のどれでも出せる。
// 読み取りの警告（書式に合わない目印など）は、ファイルと行と一緒に出す。多いときは、はじめの数件だけ出して、残りはボタンで出す。
import { computed, ref, watch } from 'vue';
import { IMPORT_WARNING_LIMIT } from '../../constants/import';
import { formatDateTime } from '../../utils/datetime';
import StatusBadge from '../ui/StatusBadge.vue';

const props = defineProps({
    item: { type: Object, required: true },
});

const sourceLabel = computed(() => (props.item.source_type === 'zip' ? 'zip' : 'GitHub'));
const shortSha = computed(() => props.item.commit_sha.slice(0, 7));

const showAll = ref(false);
const shownWarnings = computed(() => (showAll.value ? props.item.warnings : props.item.warnings.slice(0, IMPORT_WARNING_LIMIT)));
const hiddenCount = computed(() => props.item.warnings.length - IMPORT_WARNING_LIMIT);
// 次の取込みの結果に変わったら、はじめの数件に戻す
watch(() => props.item.id, () => {
    showAll.value = false;
});
</script>

<template>
    <div class="space-y-3 rounded border border-gray-200 p-4 text-sm">
        <p class="flex flex-wrap items-center gap-2">
            <span class="font-semibold">最新の取込み</span>
            <StatusBadge
                kind="import"
                :value="item.status"
            />
            <span class="text-gray-600">{{ formatDateTime(item.created_at) }}（{{ item.imported_by?.name }}）</span>
        </p>
        <p class="break-all text-gray-700">
            {{ sourceLabel }}：{{ item.source }}
            <span
                v-if="shortSha"
                class="ml-1 font-mono text-xs text-gray-500"
                title="取り込んだコミット"
            >
                {{ shortSha }}
            </span>
        </p>

        <p
            v-if="item.status === 'processing'"
            class="text-gray-600"
        >
            取り込んでいます…
        </p>
        <p
            v-else-if="item.status === 'failed'"
            class="rounded bg-red-50 px-3 py-2 text-red-800"
            role="alert"
        >
            取り込めませんでした：{{ item.error_message || '理由は返ってきませんでした' }}
        </p>
        <p v-else>
            目印を {{ item.marker_count }} 個 読み取りました（そのうち、新しい仮置き {{ item.new_kari_count }} 個）。
        </p>

        <div
            v-if="item.warnings.length"
            class="rounded bg-amber-50 px-3 py-2"
        >
            <p class="font-medium text-amber-900">
                ⚠ 目印の読み取りで、確かめてほしい所が {{ item.warnings.length }} 件あります。
            </p>
            <ul class="mt-2 space-y-1">
                <li
                    v-for="warning in shownWarnings"
                    :key="`${warning.type}:${warning.file}:${warning.line}`"
                    class="flex flex-wrap items-center gap-2"
                >
                    <StatusBadge
                        kind="warning"
                        :value="warning.type"
                    />
                    <span class="font-mono text-xs">{{ warning.file }}:{{ warning.line }}</span>
                    <span
                        v-if="warning.code"
                        class="font-mono text-xs text-gray-600"
                    >
                        {{ warning.code }}
                    </span>
                </li>
            </ul>
            <button
                v-if="hiddenCount > 0"
                type="button"
                class="mt-2 text-sm text-blue-700 underline hover:text-blue-900"
                :aria-expanded="showAll"
                @click="showAll = !showAll"
            >
                {{ showAll ? `はじめの ${IMPORT_WARNING_LIMIT} 件だけにする` : `残りの ${hiddenCount} 件も見る` }}
            </button>
        </div>
    </div>
</template>

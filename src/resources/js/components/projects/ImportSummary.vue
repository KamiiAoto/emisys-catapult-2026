<script setup>
// いちばん新しい取込みの結果（API 仕様 5-7）。途中・終わった・失敗した、のどれでも出せる。
// 「新しい仮置き」の数を押すと、未質問の仮置きの一覧へ移る（新しい物だけに絞る条件は無いので、前からの未質問も出る）
// 読み取りの警告（書式に合わない目印など）は、ファイルと行と一緒に出す。多いときは、はじめの数件だけ出して、残りはボタンで出す。
import { computed, ref, watch } from 'vue';
import { IMPORT_WARNING_LIMIT } from '../../constants/import';
import { formatDateTime } from '../../utils/datetime';
import { githubLineUrl } from '../../utils/githubUrl';
import StatusBadge from '../ui/StatusBadge.vue';
import UiIcon from '../ui/UiIcon.vue';

const props = defineProps({
    item: { type: Object, required: true },
    // 終わるまで結果を見ている間か。結果を読めずに見るのをやめたら、回る印も止める
    tracking: { type: Boolean, default: false },
});

const showAll = ref(false);
// url＝取り込んだ時のコードの、その行を GitHub で開く URL（GitHub 以外は空文字）
const shownWarnings = computed(() => (showAll.value ? props.item.warnings : props.item.warnings.slice(0, IMPORT_WARNING_LIMIT))
    .map((warning) => ({ ...warning, url: githubLineUrl(props.item, warning.file, warning.line) })));
const hiddenCount = computed(() => props.item.warnings.length - IMPORT_WARNING_LIMIT);
// 次の取込みの結果に変わったら、はじめの数件に戻す
watch(() => props.item.id, () => {
    showAll.value = false;
});
</script>

<template>
    <div class="space-y-3 text-sm">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            <StatusBadge
                kind="import"
                :value="item.status"
            />
            <span
                v-if="item.status === 'processing' && tracking"
                class="size-4 animate-spin rounded-full border-2 border-blue-600 border-t-transparent"
                aria-hidden="true"
            />
            <span class="text-gray-600">{{ formatDateTime(item.created_at) }}・{{ item.imported_by?.name }}</span>
            <span v-if="item.status === 'succeeded'">
                目印 {{ item.marker_count }} 個<template v-if="item.new_kari_count">（<RouterLink
                    :to="{ name: 'karis.index', params: { project: item.project_id }, query: { status: 'unasked' } }"
                    class="text-blue-700 hover:underline"
                >新しい仮置き {{ item.new_kari_count }} 個</RouterLink>）</template>
            </span>
            <!-- コードを直して取り込み直すと、自動で「修正済み」になる。いくつなったかを、その場で見せる -->
            <span
                v-if="item.fixed_kari_count"
                class="inline-flex items-center gap-1"
            >
                <UiIcon
                    name="check"
                    class="text-green-700"
                />
                <RouterLink
                    :to="{ name: 'karis.index', params: { project: item.project_id }, query: { status: 'fixed' } }"
                    class="text-blue-700 hover:underline"
                >修正済みになった仮置き {{ item.fixed_kari_count }} 個</RouterLink>
            </span>
        </div>

        <p
            v-if="item.status === 'failed'"
            class="text-red-800"
            role="alert"
        >
            {{ item.error_message || '取り込めませんでした。もう一度お試しください。' }}
        </p>

        <div v-if="item.warnings.length">
            <h3 class="font-semibold">
                確認が必要な目印 {{ item.warnings.length }} 件
            </h3>
            <ul class="mt-1.5 space-y-1.5">
                <li
                    v-for="warning in shownWarnings"
                    :key="`${warning.type}:${warning.file}:${warning.line}`"
                    class="flex flex-wrap items-center gap-x-3 gap-y-0.5"
                >
                    <StatusBadge
                        kind="warning"
                        :value="warning.type"
                    />
                    <!-- どの番号の目印か（番号が読めた警告にだけ付く） -->
                    <span
                        v-if="warning.code"
                        class="font-mono text-xs"
                    >{{ warning.code }}</span>
                    <a
                        v-if="warning.url"
                        :href="warning.url"
                        target="_blank"
                        rel="noopener"
                        class="inline-flex items-center gap-1 break-all font-mono text-xs text-blue-700 hover:underline"
                    >
                        {{ warning.file }}:{{ warning.line }}
                        <UiIcon
                            name="external"
                            class="size-3.5"
                        />
                    </a>
                    <span
                        v-else
                        class="break-all font-mono text-xs text-gray-600"
                    >{{ warning.file }}:{{ warning.line }}</span>
                </li>
            </ul>
            <button
                v-if="hiddenCount > 0"
                type="button"
                class="mt-2 text-blue-700 hover:underline"
                :aria-expanded="showAll"
                @click="showAll = !showAll"
            >
                {{ showAll ? '折りたたむ' : `残りの ${hiddenCount} 件を表示` }}
            </button>
        </div>
    </div>
</template>

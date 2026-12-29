<script>
import { shallowRef, watch } from 'vue';
import { me } from '../../api/auth';

// 最後に読んだプロジェクト。タブを移って別の画面になっても、名前と数がいったん消えないように、部品の外に覚えておく
const last = shallowRef(null);
// ログアウトしたら忘れる（次にログインした人に、前の人が見ていた名前と URL を出さない）
watch(me, () => {
    last.value = null;
}, { flush: 'sync' });
</script>

<script setup>
// プロジェクトの中の画面（仮置き一覧・取り込み・メンバー・構造マップ）の上に出す、名前とタブ。
// お客様用の回答ページの URL も、どのタブからでもコピー・作り直しできるように、ここに出す
// タブは、どれも URL のあるリンク：仮置き＝/projects/1/karis・取り込み＝/projects/1・メンバー＝/projects/1?tab=members・構造マップ＝/projects/1/structure-map
// 取り込み中（importing）は、「取り込み」のタブの日付の代わりに、回る印を出す。渡すのは取り込みの結果を見張っている画面（ProjectPage）だけ。
// 仮置き一覧は見張っていないので渡さない（渡すと、終わった後も回り続ける）
// 例：<ProjectHeader :project-id="route.params.project" :project="project" current="karis" />
import { computed } from 'vue';
import { IMPORT_STALE_DAYS } from '../../constants/import';
import { formatMonthDay, isOlderThanDays } from '../../utils/datetime';
import BackLink from '../ui/BackLink.vue';
import UiIcon from '../ui/UiIcon.vue';
import AnswerLink from './AnswerLink.vue';

const props = defineProps({
    projectId: { type: [String, Number], required: true },
    // プロジェクトの詳細（API 仕様 5-3）。読んでいる間・読めなかったときは null
    project: { type: Object, default: null },
    current: {
        type: String,
        required: true,
        validator: (v) => ['karis', 'import', 'members', 'map'].includes(v),
    },
    importing: { type: Boolean, default: false },
    // プロジェクトを読めなかったときの HTTP の番号（読めていれば 0）
    errorStatus: { type: Number, default: 0 },
});

// メンバーでない（403）・消された（404）ときは、覚えている名前と URL も出さない。
// 通信の失敗（500 など）のときは、見てよい人なので、名前を残す
const denied = computed(() => [401, 403, 404].includes(props.errorStatus));
// 断られたときに画面が持っていた、前の読み込みの結果。読み直しが始まると断られた印は消えるが、これは残っているので、出さない
const refused = shallowRef(null);
const readable = computed(() => (denied.value || props.project === refused.value ? null : props.project));
watch([() => props.project, denied], () => {
    if (denied.value) {
        last.value = null;
        refused.value = props.project;
    } else if (readable.value) {
        last.value = readable.value;
    }
}, { immediate: true });
const shown = computed(() => {
    if (denied.value) {
        return null;
    }
    return readable.value ?? (last.value?.id === Number(props.projectId) ? last.value : null);
});

const stale = computed(() => isOlderThanDays(shown.value?.last_imported_at, IMPORT_STALE_DAYS));
const tabs = computed(() => {
    const params = { project: props.projectId };
    const counts = Object.values(shown.value?.kari_counts ?? {});
    return [
        { key: 'karis', label: '仮置き', note: counts.reduce((sum, count) => sum + count, 0) || '', to: { name: 'karis.index', params } },
        { key: 'import', label: '取り込み', note: shown.value?.last_imported_at ? formatMonthDay(shown.value.last_imported_at) : '', to: { name: 'projects.show', params } },
        { key: 'members', label: 'メンバー', note: shown.value?.member_count ?? '', to: { name: 'projects.show', params, query: { tab: 'members' } } },
        { key: 'map', label: '構造マップ', note: '', to: { name: 'projects.structure-map', params } },
    ];
});
</script>

<template>
    <div>
        <BackLink :to="{ name: 'projects.index' }">
            プロジェクト一覧
        </BackLink>
        <!-- 読んでいる間は、出る物の高さ（スマホの幅は、説明が 2 行のとき）を空けておき、読めた後でタブが動かないようにする -->
        <div
            class="mt-4 md:flex md:justify-between md:gap-8"
            :class="{ 'min-h-34.5 md:min-h-14.5': !shown }"
        >
            <template v-if="shown">
                <div class="min-w-0">
                    <h1 class="text-xl font-semibold leading-snug">
                        {{ shown.name }}
                    </h1>
                    <p
                        v-if="shown.description"
                        class="mt-1 text-sm text-gray-600"
                    >
                        {{ shown.description }}
                    </p>
                </div>
                <AnswerLink
                    :key="shown.id"
                    :project-id="shown.id"
                    :project-name="shown.name"
                    :url="shown.answer_url"
                    class="mt-4 md:mt-0 md:max-w-88 md:shrink-0"
                />
            </template>
        </div>
        <div class="mt-3 border-gray-200 sm:flex sm:items-center sm:justify-between sm:gap-6 sm:border-b">
            <nav
                class="flex overflow-x-auto overflow-y-hidden border-b border-gray-200 sm:-mb-px sm:border-b-0"
                aria-label="プロジェクトの中"
            >
                <RouterLink
                    v-for="tab in tabs"
                    :key="tab.key"
                    :to="tab.to"
                    :aria-current="tab.key === current ? 'page' : undefined"
                    class="flex min-h-11 shrink-0 items-center gap-1 whitespace-nowrap border-b-2 px-2 text-sm font-medium first:pl-0 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-blue-600 sm:gap-1.5 sm:px-3"
                    :class="tab.key === current ? 'border-primary text-gray-900' : 'border-transparent text-gray-500 hover:text-gray-900'"
                >
                    {{ tab.label }}
                    <span
                        v-if="tab.key === 'import' && importing"
                        class="inline-flex px-1.5"
                    >
                        <span
                            class="size-3.5 animate-spin rounded-full border-2 border-blue-600 border-t-transparent"
                            aria-hidden="true"
                        />
                        <span class="sr-only">取り込み中</span>
                    </span>
                    <span
                        v-else-if="tab.note !== ''"
                        class="inline-flex items-center gap-0.5 rounded-full px-1.5 text-xs tabular-nums"
                        :class="tab.key === 'import' && stale ? 'bg-amber-100 text-amber-900' : 'bg-gray-100 text-gray-600'"
                    >
                        {{ tab.note }}
                        <template v-if="tab.key === 'import' && stale">
                            <UiIcon
                                name="warning"
                                class="size-3"
                            />
                            <span class="sr-only">{{ IMPORT_STALE_DAYS }} 日以上前</span>
                        </template>
                    </span>
                </RouterLink>
            </nav>
            <slot name="end" />
        </div>
    </div>
</template>

<script setup>
// プロジェクトの一覧と、新しいプロジェクトを作る画面（F2 #15・API 仕様 5-1・5-2）。仮置きの入口。
// - カードを押すと、そのプロジェクトの仮置き一覧（F3）へ移る。まだ取り込んでいなければ、取込みの画面へ移る
// - 状態の数・警告を押すと、その条件で絞り込んだ仮置き一覧へ移る
// - コードの取込みとメンバーの追加は、プロジェクトの詳細（ProjectPage.vue）でする
// - 作ったら、すぐにコードを取り込めるように、作ったプロジェクトの詳細へ移る
import { computed, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { api } from '../api/client';
import BaseButton from '../components/ui/BaseButton.vue';
import UiIcon from '../components/ui/UiIcon.vue';
import { useApiGet } from '../composables/useApiGet';
import { IMPORT_STALE_DAYS } from '../constants/import';
import { KARI_STATUS } from '../constants/status';
import { formatMonthDay, isOlderThanDays } from '../utils/datetime';

const router = useRouter();
const { data, error, loading, reload } = useApiGet('/api/projects');
const projects = computed(() => data.value?.data ?? null);

// 取り込んだプロジェクトは仮置き一覧へ、まだのプロジェクトは取込みのできる詳細へ
function mainLink(project) {
    return project.last_imported_at
        ? { name: 'karis.index', params: { project: project.id } }
        : { name: 'projects.show', params: { project: project.id } };
}

// 状態ごとの割合の帯と、数の前の丸の色（色の名前は constants/status.js の tone）
const BAR = {
    gray: 'bg-gray-400',
    blue: 'bg-blue-500',
    amber: 'bg-amber-400',
    green: 'bg-green-500',
};

// 新しいプロジェクトを作る（5-2）
const showForm = ref(false);
const form = reactive({ name: '', description: '', repository_url: '' });
const fieldErrors = ref({});
const createError = ref('');
// 作れたのに、次の画面を開けなかったときに知らせる、作ったプロジェクト（{ name, href }）
const created = ref(null);
const creating = ref(false);

function openForm() {
    created.value = null;
    showForm.value = true;
}

function closeForm() {
    showForm.value = false;
    form.name = '';
    form.description = '';
    form.repository_url = '';
    fieldErrors.value = {};
    createError.value = '';
}

async function createProject() {
    fieldErrors.value = {};
    createError.value = '';
    const name = form.name.trim();
    if (!name) {
        fieldErrors.value = { name: ['名前を入力してください。'] };
        return;
    }
    // 説明と URL は、空なら送らない（省くと "" になる＝5-2）
    const body = { name };
    if (form.description.trim()) {
        body.description = form.description.trim();
    }
    if (form.repository_url.trim()) {
        body.repository_url = form.repository_url.trim();
    }
    creating.value = true;
    try {
        const res = await api.post('/api/projects', body);
        const to = { name: 'projects.show', params: { project: res.data.id } };
        // 移り終わるまで待つ。待たないと、その間に「作成」をもう一度押せて、同じ物が 2 つできる。
        // 移れなかったことは、次の画面を読み込めないと例外で、途中でほかのリンクを押すと戻り値で分かる
        const failed = await router.push(to).catch((e) => e);
        if (failed) {
            // 作れているので、「作成できませんでした」とは出さない。欄を閉じて、もう一度作られないようにする
            closeForm();
            created.value = { name: res.data.name, href: router.resolve(to).href };
            reload();
        }
    } catch (e) {
        if (e.status === 422 && e.body?.errors) {
            fieldErrors.value = e.body.errors;
        } else {
            createError.value = `作成できませんでした：${e.message}`;
        }
    } finally {
        creating.value = false;
    }
}

const inputClass = 'mt-1.5 block w-full rounded border-0 px-3 py-2 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600';
</script>


<template>
    <!-- 説明や名前に長い URL が入っても横にはみ出さず、日本語は文節で折る -->
    <section class="space-y-5 wrap-anywhere [word-break:auto-phrase]">
        <header class="flex flex-wrap items-center justify-between gap-x-2 gap-y-3">
            <h1 class="text-xl font-semibold">
                プロジェクト
            </h1>
            <BaseButton
                v-if="!showForm"
                class="max-sm:px-3"
                @click="openForm"
            >
                <UiIcon name="plus" />
                新しいプロジェクト
            </BaseButton>
        </header>

        <form
            v-if="showForm"
            class="card max-w-2xl space-y-4 p-4 sm:p-5"
            aria-labelledby="new-project"
            novalidate
            @submit.prevent="createProject"
        >
            <h2
                id="new-project"
                class="font-semibold"
            >
                新しいプロジェクト
            </h2>
            <div>
                <label
                    for="project-name"
                    class="text-sm font-semibold"
                >名前</label>
                <input
                    id="project-name"
                    v-model="form.name"
                    type="text"
                    :class="inputClass"
                    :aria-invalid="fieldErrors.name ? 'true' : undefined"
                >
                <p
                    v-if="fieldErrors.name"
                    class="mt-1 text-sm text-red-700"
                >
                    {{ fieldErrors.name[0] }}
                </p>
            </div>
            <div>
                <label
                    for="project-description"
                    class="text-sm font-semibold"
                >説明 <span class="font-normal text-gray-600">任意</span></label>
                <textarea
                    id="project-description"
                    v-model="form.description"
                    rows="2"
                    :class="inputClass"
                    :aria-invalid="fieldErrors.description ? 'true' : undefined"
                />
                <p
                    v-if="fieldErrors.description"
                    class="mt-1 text-sm text-red-700"
                >
                    {{ fieldErrors.description[0] }}
                </p>
            </div>
            <div>
                <label
                    for="project-repository"
                    class="text-sm font-semibold"
                >GitHub のリポジトリの URL <span class="font-normal text-gray-600">任意</span></label>
                <input
                    id="project-repository"
                    v-model="form.repository_url"
                    type="url"
                    placeholder="https://github.com/example/reservation-app"
                    :class="inputClass"
                    :aria-invalid="fieldErrors.repository_url ? 'true' : undefined"
                >
                <p
                    v-if="fieldErrors.repository_url"
                    class="mt-1 text-sm text-red-700"
                >
                    {{ fieldErrors.repository_url[0] }}
                </p>
            </div>
            <p
                v-if="createError"
                class="text-sm text-red-700"
                role="alert"
            >
                {{ createError }}
            </p>
            <div class="flex gap-3">
                <BaseButton
                    type="submit"
                    :loading="creating"
                >
                    作成
                </BaseButton>
                <BaseButton
                    variant="secondary"
                    @click="closeForm"
                >
                    キャンセル
                </BaseButton>
            </div>
        </form>

        <p
            v-if="created"
            class="text-sm text-gray-700"
            role="status"
        >
            「{{ created.name }}」を作成しました。
            <!-- 読み込めなかった画面は、ページを読み直すまで開けないことがあるので、RouterLink にしない -->
            <a
                :href="created.href"
                class="text-blue-700 underline"
            >開く</a>
        </p>

        <p
            v-if="loading && !projects"
            class="text-sm text-gray-600"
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
        <p
            v-else-if="projects && projects.length === 0"
            class="card px-4 py-10 text-center text-sm"
        >
            まだプロジェクトがありません。
        </p>
        <ul
            v-else-if="projects"
            class="grid gap-4 md:grid-cols-2"
        >
            <!-- カードのどこを押しても開く（題名のリンクをカード全体に広げている）。数のリンクは、その上に重ねる -->
            <li
                v-for="project in projects"
                :key="project.id"
                class="card relative flex flex-col gap-4 p-4 hover:ring-gray-300 sm:p-5"
            >
                <div>
                    <h2 class="font-semibold leading-snug">
                        <RouterLink
                            :to="mainLink(project)"
                            class="after:absolute after:inset-0 after:rounded-md focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-blue-600"
                        >
                            {{ project.name }}
                        </RouterLink>
                    </h2>
                    <p
                        v-if="project.description"
                        class="mt-1 text-sm text-gray-600"
                    >
                        {{ project.description }}
                    </p>
                    <p
                        v-if="!project.last_imported_at"
                        class="mt-2 text-sm font-medium text-blue-700"
                    >
                        コードを取り込む
                    </p>
                </div>

                <template v-if="project.last_imported_at">
                    <div>
                        <div
                            class="flex h-2 gap-0.5 overflow-hidden rounded-full bg-gray-100"
                            aria-hidden="true"
                        >
                            <span
                                v-for="(item, status) in KARI_STATUS"
                                v-show="project.kari_counts[status]"
                                :key="status"
                                :class="BAR[item.tone]"
                                :style="{ flexGrow: project.kari_counts[status] }"
                            />
                        </div>
                        <ul class="mt-2.5 flex flex-wrap gap-x-4 gap-y-1 text-sm">
                            <li
                                v-for="(item, status) in KARI_STATUS"
                                :key="status"
                            >
                                <RouterLink
                                    :to="{ name: 'karis.index', params: { project: project.id }, query: { status } }"
                                    class="relative z-10 inline-flex items-center gap-1.5 hover:underline"
                                    :class="{ 'text-gray-500': !project.kari_counts[status], '-my-0.5 rounded bg-amber-100 px-1.5 py-0.5': status === 'answered' && project.kari_counts[status] }"
                                >
                                    <span
                                        class="size-2 rounded-full"
                                        :class="BAR[item.tone]"
                                        aria-hidden="true"
                                    />
                                    {{ item.label }}
                                    <span class="font-semibold tabular-nums">{{ project.kari_counts[status] ?? 0 }}</span>
                                </RouterLink>
                            </li>
                        </ul>
                    </div>
                    <p class="mt-auto flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-gray-600">
                        <RouterLink
                            v-if="project.warning_count"
                            :to="{ name: 'karis.index', params: { project: project.id }, query: { warning: '1' } }"
                            class="relative z-10 inline-flex items-center gap-1 font-medium text-amber-900 hover:underline"
                        >
                            <UiIcon name="warning" />
                            警告 {{ project.warning_count }}
                        </RouterLink>
                        <span>取り込み {{ formatMonthDay(project.last_imported_at) }}<span
                            v-if="isOlderThanDays(project.last_imported_at, IMPORT_STALE_DAYS)"
                            class="font-medium text-amber-900"
                        >（{{ IMPORT_STALE_DAYS }} 日以上前）</span></span>
                        <span>メンバー {{ project.member_count }}</span>
                    </p>
                </template>
            </li>
        </ul>
    </section>
</template>

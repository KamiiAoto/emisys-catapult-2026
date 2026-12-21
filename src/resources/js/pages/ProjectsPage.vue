<script setup>
// プロジェクトの一覧と、新しいプロジェクトを作る画面（F2 #15・API 仕様 5-1・5-2）。仮置きの入口。
// - カードの名前を押すと、そのプロジェクトの仮置き一覧（F3）へ移る。まだ取り込んでいなければ、プロジェクトの詳細へ移る
// - コードの取込みとメンバーの追加は、プロジェクトの詳細（ProjectPage.vue）でする
// - 作ったら、すぐにコードを取り込めるように、作ったプロジェクトの詳細へ移る
import { computed, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { api } from '../api/client';
import BaseButton from '../components/ui/BaseButton.vue';
import StatusBadge from '../components/ui/StatusBadge.vue';
import { useApiGet } from '../composables/useApiGet';
import { IMPORT_STALE_DAYS } from '../constants/import';
import { KARI_STATUS } from '../constants/status';
import { formatDateTime, isOlderThanDays } from '../utils/datetime';

const router = useRouter();
const { data, error, loading } = useApiGet('/api/projects');
const projects = computed(() => data.value?.data ?? null);

// 取り込んだプロジェクトは仮置き一覧へ、まだのプロジェクトは取込みのできる詳細へ
function mainLink(project) {
    return project.last_imported_at
        ? { name: 'karis.index', params: { project: project.id } }
        : { name: 'projects.show', params: { project: project.id } };
}

// 新しいプロジェクトを作る（5-2）
const showForm = ref(false);
const form = reactive({ name: '', description: '', repository_url: '' });
const fieldErrors = ref({});
const createError = ref('');
const creating = ref(false);

function openForm() {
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
        fieldErrors.value = { name: ['名前を入れてください。'] };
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
        router.push({ name: 'projects.show', params: { project: res.data.id } });
    } catch (e) {
        if (e.status === 422 && e.body?.errors) {
            fieldErrors.value = e.body.errors;
        } else {
            createError.value = `作れませんでした：${e.message}`;
        }
    } finally {
        creating.value = false;
    }
}

const inputClass = 'mt-1 block w-full rounded border-0 px-3 py-2 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600';
</script>

<template>
    <section class="space-y-6">
        <header class="flex flex-wrap items-center gap-3">
            <h1 class="text-2xl font-semibold">
                プロジェクト
            </h1>
            <BaseButton
                v-if="!showForm"
                class="ml-auto"
                @click="openForm"
            >
                プロジェクトを追加
            </BaseButton>
        </header>

        <form
            v-if="showForm"
            class="space-y-4 rounded bg-white p-4 ring-1 ring-gray-200"
            novalidate
            @submit.prevent="createProject"
        >
            <h2 class="text-base font-semibold">
                新しいプロジェクト
            </h2>
            <div>
                <label
                    for="project-name"
                    class="block text-sm font-medium"
                >
                    名前（必ず入れる）
                </label>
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
                    class="block text-sm font-medium"
                >
                    説明（なくてもよい）
                </label>
                <textarea
                    id="project-description"
                    v-model="form.description"
                    rows="2"
                    :class="inputClass"
                    :aria-invalid="fieldErrors.description ? 'true' : undefined"
                />
                <p class="mt-1 text-xs text-gray-500">
                    一覧のカードに出ます。
                </p>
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
                    class="block text-sm font-medium"
                >
                    GitHub のリポジトリの URL（なくてもよい）
                </label>
                <input
                    id="project-repository"
                    v-model="form.repository_url"
                    type="url"
                    placeholder="https://github.com/example/reservation-app"
                    :class="inputClass"
                    :aria-invalid="fieldErrors.repository_url ? 'true' : undefined"
                >
                <p class="mt-1 text-xs text-gray-500">
                    コードを取り込むときにも入れられます。
                </p>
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
                    作る
                </BaseButton>
                <BaseButton
                    variant="secondary"
                    @click="closeForm"
                >
                    やめる
                </BaseButton>
            </div>
        </form>

        <p
            v-if="loading && !projects"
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
        <p
            v-else-if="projects && projects.length === 0"
            class="rounded bg-white p-6 text-center text-sm text-gray-600 ring-1 ring-gray-200"
        >
            まだプロジェクトがありません。「プロジェクトを追加」から作ってください。
        </p>
        <ul
            v-else-if="projects"
            class="grid gap-4 md:grid-cols-2"
        >
            <li
                v-for="project in projects"
                :key="project.id"
                class="flex flex-col gap-3 rounded bg-white p-4 ring-1 ring-gray-200"
            >
                <div>
                    <h2 class="text-lg font-semibold">
                        <RouterLink
                            :to="mainLink(project)"
                            class="text-blue-700 underline hover:text-blue-900"
                        >
                            {{ project.name }}
                        </RouterLink>
                    </h2>
                    <p class="mt-1 text-sm text-gray-700">
                        {{ project.description || '（説明はありません）' }}
                    </p>
                </div>

                <template v-if="project.last_imported_at">
                    <ul
                        class="flex flex-wrap gap-x-3 gap-y-1 text-sm"
                        aria-label="状態ごとの仮置きの数"
                    >
                        <li
                            v-for="(item, status) in KARI_STATUS"
                            :key="status"
                            class="flex items-center gap-1"
                        >
                            <StatusBadge
                                kind="kari"
                                :value="status"
                            />
                            <span class="font-semibold">{{ project.kari_counts[status] ?? 0 }}</span>
                        </li>
                    </ul>
                    <p
                        v-if="project.warning_count"
                        class="text-sm text-amber-900"
                    >
                        ⚠ 警告のある仮置き：{{ project.warning_count }} 件
                    </p>
                </template>

                <dl class="grid grid-cols-[7rem_1fr] gap-y-1 text-sm">
                    <dt class="text-gray-500">
                        最後の取込み
                    </dt>
                    <dd>
                        <template v-if="project.last_imported_at">
                            {{ formatDateTime(project.last_imported_at) }}
                            <span
                                v-if="isOlderThanDays(project.last_imported_at, IMPORT_STALE_DAYS)"
                                class="ml-1 whitespace-nowrap rounded bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-900"
                            >
                                {{ IMPORT_STALE_DAYS }} 日以上前
                            </span>
                        </template>
                        <template v-else>
                            まだ取り込んでいません
                        </template>
                    </dd>
                    <dt class="text-gray-500">
                        メンバー
                    </dt>
                    <dd>{{ project.member_count }} 人</dd>
                </dl>

                <div class="mt-auto flex flex-wrap gap-3">
                    <BaseButton
                        v-if="project.last_imported_at"
                        :to="{ name: 'karis.index', params: { project: project.id } }"
                    >
                        仮置きを見る
                    </BaseButton>
                    <BaseButton
                        :variant="project.last_imported_at ? 'secondary' : 'primary'"
                        :to="{ name: 'projects.show', params: { project: project.id } }"
                    >
                        {{ project.last_imported_at ? '取込み・メンバー' : 'コードを取り込む' }}
                    </BaseButton>
                </div>
            </li>
        </ul>
    </section>
</template>

<script setup>
// プロジェクトの詳細（F2 #15・API 仕様 5-3〜5-7）。コードの取込みと、メンバーの追加をする画面。
// - 取込み（5-5）は時間がかかるので、すぐに「取込み中」が返る。終わるまで 2 秒ごとに結果（5-7）を見る（3 回続けて読めなければ知らせる）
// - 開いたときに取込みの途中のものがあれば（ほかの人が押した、など）、それも終わるまで見る。押して 409 が返ったときも、履歴を読み直して見る
// - 結果は、取込みの履歴（5-6）の同じ行に入れ替えて出す。終わったら、プロジェクト（仮置きの数・最後の取込み）を読み直す
// - 仮置きの一覧（F3）へは、上のボタンから移る
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { api } from '../api/client';
import AnswerLink from '../components/projects/AnswerLink.vue';
import ImportSummary from '../components/projects/ImportSummary.vue';
import MemberPanel from '../components/projects/MemberPanel.vue';
import BackLink from '../components/ui/BackLink.vue';
import BaseButton from '../components/ui/BaseButton.vue';
import DataTable from '../components/ui/DataTable.vue';
import StatusBadge from '../components/ui/StatusBadge.vue';
import { useApiGet } from '../composables/useApiGet';
import { isImportStarting, withImportStarting } from '../composables/useImportStarting';
import { IMPORT_POLL_MAX_FAILURES, IMPORT_POLL_MS, IMPORT_STALE_DAYS } from '../constants/import';
import { formatDateTime, isOlderThanDays } from '../utils/datetime';

const route = useRoute();
const projectPath = computed(() => `/api/projects/${route.params.project}`);

// 別のプロジェクトへ移ると、新しいプロジェクトが返るまで data は null（useApiGet）。
// 取込み・メンバー追加の送り先は、URL でなく画面に出ているプロジェクト（project.id）から作る
const { data, error, loading, reload } = useApiGet(projectPath);
const project = computed(() => data.value?.data ?? null);

// この画面を離れたか（一覧など、別の画面へ移った）。離れた後も data は前のプロジェクトのまま残るので、
// これを見ないと、離れた後に届いた返事から結果を見る処理を始めてしまう（PR #89 のレビュー）
let unmounted = false;

// 送った後に返事を受けたとき、まだ同じプロジェクトを出しているか（別のプロジェクトへ移っていたり、この画面を離れていたりしたら、返事を画面に入れない）
function isShowing(projectId) {
    return !unmounted && project.value?.id === projectId;
}

const errorText = computed(() => {
    if (!error.value) {
        return '';
    }
    if (error.value.status === 404) {
        return 'このプロジェクトは見つかりません。';
    }
    if (error.value.status === 403) {
        return 'このプロジェクトは見られません（このプロジェクトのメンバーではありません）。';
    }
    return `読み込めませんでした：${error.value.message}`;
});

// 取込みの履歴（5-6）。新しい順
const { data: importsData, error: importsError, reload: reloadImports } = useApiGet(() => `${projectPath.value}/imports`);
const imports = computed(() => importsData.value?.data ?? []);
const latestImport = computed(() => imports.value[0] ?? null);

const importColumns = [
    { key: 'created_at', label: '日時' },
    { key: 'status', label: '状態' },
    { key: 'marker_count', label: '目印' },
    { key: 'new_kari_count', label: '新しい仮置き' },
    { key: 'warnings', label: '警告' },
    { key: 'imported_by', label: '取り込んだ人' },
    { key: 'error_message', label: '失敗した理由' },
];

// 履歴の同じ ID の行を入れ替える。無ければ先頭に足す
function putImport(item) {
    const list = importsData.value?.data;
    if (!list) {
        return;
    }
    const index = list.findIndex((row) => row.id === item.id);
    if (index === -1) {
        list.unshift(item);
    } else {
        list.splice(index, 1, item);
    }
}

// 取込みが終わるまで、2 秒ごとに結果（5-7）を見る
const trackingId = ref(null);
// 自分が押した取込みの失敗の文（「取り込めませんでした」など）。次に押すか、別のプロジェクトを開くまで残す
const importError = ref('');
// 取込みの状態の知らせ（409 のときの文と、結果を読めなかったときの文）。見ていた取込みが終わったら消す。
// importError と分けるのは、取込みが終わったときに、自分の POST の失敗の文まで消さないため（PR #89 のレビューの任意 3）
const trackingNotice = ref('');
let timer = null;
// 結果を読むのに続けて失敗した回数（読めたら 0 に戻す）
let failures = 0;
// 見始めた回ごとの番号。やめる・見直すたびに 1 つ増やし、前の回の返事やタイマーは何もしない
// （A → B → A と戻ったとき、前の回の返事が届いて見る処理が 2 重に走らないように＝PR #89 のレビュー）
let round = 0;

function stopTracking() {
    round += 1;
    clearTimeout(timer);
    timer = null;
    trackingId.value = null;
}

function track(id) {
    stopTracking();
    failures = 0;
    trackingId.value = id;
    const mine = round;
    timer = setTimeout(() => poll(mine), IMPORT_POLL_MS);
}

async function poll(mine) {
    if (mine !== round) {
        return;
    }
    const id = trackingId.value;
    try {
        const res = await api.get(`/api/imports/${id}`);
        if (mine !== round) {
            return;
        }
        failures = 0;
        putImport(res.data);
        if (res.data.status === 'processing') {
            timer = setTimeout(() => poll(mine), IMPORT_POLL_MS);
            return;
        }
        stopTracking();
        // 終わったので、「途中でした」などの知らせは消す
        trackingNotice.value = '';
        // 仮置きの数・最後の取込みの日時が変わる
        reload();
    } catch (e) {
        if (mine !== round) {
            return;
        }
        // 1 回の失敗ではやめない。2 秒ごとのまま見直し、その間は「取り込んでいます」を出したままにする
        failures += 1;
        if (failures < IMPORT_POLL_MAX_FAILURES) {
            timer = setTimeout(() => poll(mine), IMPORT_POLL_MS);
            return;
        }
        stopTracking();
        trackingNotice.value = `取込みの結果を読めませんでした：${e.message}（画面を読み直してください）`;
    }
}

// 履歴を読んだときに、途中の取込みがあれば、それを見る
watch(importsData, (value) => {
    const first = value?.data?.[0];
    if (first?.status === 'processing' && trackingId.value !== first.id) {
        track(first.id);
    }
});

// 取り込む（5-5）
const repoUrl = ref('');
const urlError = ref('');
// 「取り込む」を押して、返事を待っている間（印は画面の外に、プロジェクトごとに持つ＝useImportStarting）
const starting = computed(() => !!project.value && isImportStarting(project.value.id));

// 別のプロジェクトを開いたら、入力欄をそのプロジェクトの URL に戻す
watch(() => project.value?.id, () => {
    repoUrl.value = project.value?.repository_url ?? '';
    urlError.value = '';
    importError.value = '';
    trackingNotice.value = '';
}, { immediate: true });
// 同じプロジェクトの URL が変わったら（ほかの人が URL を変えて取り込み、読み直した、など）、入力欄に触っていないときだけ新しい URL に合わせる。
// 合わせないと、触っていない欄が古い URL のまま「変えた」と見なされ、次に押したときに古い URL を送ってしまう（PR #89 のレビュー）
watch(() => project.value?.repository_url, (now, before) => {
    if (project.value && repoUrl.value.trim() === (before ?? '')) {
        repoUrl.value = now ?? '';
    }
});
// 別のプロジェクトへ移った回数。A → B → A と戻っても増えたままなので、押した後に移ったかが分かる（PR #89 のレビュー）
let visits = 0;
// 別のプロジェクトへ移ったら、前のプロジェクトの取込みを見るのはやめる（戻ったら、履歴を読んだときに途中の物をまた見る）
watch(() => route.params.project, () => {
    visits += 1;
    stopTracking();
});
onBeforeUnmount(() => {
    unmounted = true;
    stopTracking();
});

const urlChanged = computed(() => !!project.value && repoUrl.value.trim() !== project.value.repository_url);

async function startImport() {
    urlError.value = '';
    importError.value = '';
    trackingNotice.value = '';
    const url = repoUrl.value.trim();
    if (!url) {
        urlError.value = 'GitHub のリポジトリの URL を入れてください。';
        return;
    }
    // URL を変えたときだけ送る（送ると、プロジェクトの URL もその値に変わる＝5-5）
    const body = urlChanged.value ? { repository_url: url } : {};
    const projectId = project.value.id;
    const visit = visits;
    await withImportStarting(projectId, async () => {
        try {
            const res = await api.post(`/api/projects/${projectId}/imports`, body);
            if (!isShowing(projectId)) {
                return;
            }
            putImport(res.data);
            track(res.data.id);
            if (body.repository_url) {
                reload();
            }
        } catch (e) {
            if (!isShowing(projectId)) {
                return;
            }
            if (e.status === 422) {
                urlError.value = e.body?.errors?.repository_url?.[0] ?? e.message;
            } else if (e.status === 409) {
                await followRunningImport(projectId, visit);
            } else {
                importError.value = `取り込めませんでした：${e.message}`;
            }
        }
    });
}

// 409＝このプロジェクトの取込みがもう途中（ほかの人が押した、など）。
// 履歴（5-6）を読み直すと、途中の取込みが先頭に来るので、その結果を見る（上の watch が見始める）（PR #71 のレビュー）
// 文は、読み直した履歴が画面に入ったときだけ決める（PR #89 のレビュー）
// 押した後に別のプロジェクトへ移って戻っていたら、履歴によらない文だけを出す。戻った画面は自分で履歴を読み、
// 途中の物があれば「取り込んでいます」を出すので、読み直さない。読み直しの途中で移ったときも、その結果は捨てられているので使わない
// （「もう終わっていました」と「取り込んでいます」が並ぶ・捨てられた読み直しの後に文が出る、を防ぐ＝PR #89 のレビュー）
async function followRunningImport(projectId, visit) {
    if (visit === visits) {
        await reloadImports();
    }
    if (!isShowing(projectId)) {
        return;
    }
    if (visit !== visits) {
        trackingNotice.value = 'ほかの取込みが途中だったので、押した取込みは始まりませんでした（ほかの人が押した、など）。履歴で今の状態を確かめてから、取り込むときはもう一度押してください。';
        return;
    }
    if (importsError.value) {
        // 読み直しに失敗した。画面に残っている前の履歴からは、終わったかどうかを決めない
        trackingNotice.value = '今、このプロジェクトを取り込んでいる途中でした（ほかの人が押した、など）。履歴を読めなかったので、少し待ってから画面を読み直してください。';
        return;
    }
    if (!importsData.value) {
        // 読み直しの結果は、別のプロジェクトへ移って戻ったので捨てられた。戻った画面が履歴を読んだときに、途中の物を見る
        return;
    }
    if (imports.value[0]?.status === 'processing') {
        trackingNotice.value = '今、このプロジェクトを取り込んでいる途中でした（ほかの人が押した、など）。その取込みが終わるまで、結果を確かめます。';
        return;
    }
    trackingNotice.value = 'ほかの取込みが途中でしたが、もう終わっていました。取り込むときは、もう一度押してください。';
    // 終わった取込みで、最後の取込みの日時・仮置きの数・URL が変わっている。読み直さないと「まだ取り込んでいません」が残る（PR #89 のレビューの任意 4）
    reload();
}

// メンバーを足したら、一覧に入れる（もういる人は足さない）。足したプロジェクトを今も出しているときだけ
function addMemberToList(member, projectId) {
    const current = project.value;
    if (!isShowing(projectId) || current.members.some((m) => m.id === member.id)) {
        return;
    }
    current.members.push(member);
    current.member_count += 1;
    // 読み直しの途中（取込みの後など）なら、もう一度読み直す。途中の読み直しをサーバが人を足す前に処理していると、
    // その返事が後から届いたときに、足した人が一覧から消える（#172）。useApiGet は、いちばん後に始めた読み込みの返事だけを
    // 使うので、途中だった読み直しの返事は捨てられ、足した後のサーバの値が入る。途中でないときは読み直さない（GET を増やさない）
    if (loading.value) {
        reload();
    }
}

const inputClass = 'mt-1 block w-full rounded border-0 px-3 py-2 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600';
</script>

<template>
    <section class="space-y-6">
        <p
            v-if="loading && !project"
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

        <template v-else-if="project">
            <BackLink :to="{ name: 'projects.index' }">
                プロジェクト一覧
            </BackLink>

            <header class="space-y-1">
                <div class="flex flex-wrap items-center gap-3">
                    <h1 class="text-2xl font-semibold">
                        {{ project.name }}
                    </h1>
                    <div class="ml-auto flex flex-wrap gap-2">
                        <BaseButton
                            variant="secondary"
                            :to="{ name: 'projects.structure-map', params: { project: project.id } }"
                        >
                            構造マップを見る
                        </BaseButton>
                        <BaseButton
                            v-if="project.last_imported_at"
                            :to="{ name: 'karis.index', params: { project: project.id } }"
                        >
                            仮置きを見る
                        </BaseButton>
                    </div>
                </div>
                <p class="text-sm text-gray-700">
                    {{ project.description || '（説明はありません）' }}
                </p>
            </header>

            <AnswerLink
                :key="project.id"
                :url="project.answer_url"
            />

            <div class="card space-y-4 p-4">
                <div>
                    <h2 class="text-base font-semibold">
                        コードの取込み
                    </h2>
                    <p class="mt-1 text-sm text-gray-700">
                        GitHub のリポジトリを読み、目印（<code class="rounded bg-gray-100 px-1">KARI(Q-001)</code> など）を探して仮置きにします。
                        コードを直したら、もう一度取り込むと仮置きに反映されます。
                    </p>
                </div>

                <p class="text-sm">
                    <span class="text-gray-500">最後の取込み：</span>
                    <template v-if="project.last_imported_at">
                        {{ formatDateTime(project.last_imported_at) }}
                        <span
                            v-if="isOlderThanDays(project.last_imported_at, IMPORT_STALE_DAYS)"
                            class="ml-1 inline-block rounded bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-900"
                        >
                            {{ IMPORT_STALE_DAYS }} 日以上前です。もう一度取り込むと、今のコードに合わせられます
                        </span>
                    </template>
                    <template v-else>
                        まだ取り込んでいません
                    </template>
                </p>
                <p
                    v-if="project.warning_count"
                    class="text-sm text-amber-900"
                >
                    ⚠ 警告のある仮置き：{{ project.warning_count }} 件（仮置きの一覧で確かめてください）
                </p>

                <form
                    class="flex flex-wrap items-end gap-3"
                    novalidate
                    @submit.prevent="startImport"
                >
                    <div class="min-w-64 flex-1">
                        <label
                            for="import-url"
                            class="block text-sm font-medium"
                        >
                            GitHub のリポジトリの URL
                        </label>
                        <input
                            id="import-url"
                            v-model="repoUrl"
                            type="url"
                            placeholder="https://github.com/example/reservation-app"
                            :class="inputClass"
                            :aria-invalid="urlError ? 'true' : undefined"
                        >
                    </div>
                    <BaseButton
                        type="submit"
                        :loading="starting"
                        :disabled="trackingId !== null"
                    >
                        {{ project.last_imported_at ? 'もう一度取り込む' : '取り込む' }}
                    </BaseButton>
                </form>
                <p
                    v-if="urlChanged && repoUrl.trim()"
                    class="text-xs text-gray-500"
                >
                    取り込むと、このプロジェクトの URL もこの値に変わります。
                </p>
                <p
                    v-if="urlError"
                    class="text-sm text-red-700"
                    role="alert"
                >
                    {{ urlError }}
                </p>
                <p
                    v-if="trackingId !== null"
                    class="text-sm text-gray-600"
                    role="status"
                >
                    取り込んでいます。終わるまで、2 秒ごとに結果を確かめています…
                </p>
                <p
                    v-if="importError"
                    class="text-sm text-red-700"
                    role="alert"
                >
                    {{ importError }}
                </p>
                <p
                    v-if="trackingNotice"
                    class="text-sm text-red-700"
                    role="alert"
                >
                    {{ trackingNotice }}
                </p>

                <ImportSummary
                    v-if="latestImport"
                    :item="latestImport"
                />
            </div>

            <div class="space-y-2">
                <h2 class="text-base font-semibold">
                    取込みの履歴
                </h2>
                <p
                    v-if="importsError"
                    class="text-sm text-red-700"
                    role="alert"
                >
                    履歴を読み込めませんでした：{{ importsError.message }}
                </p>
                <DataTable
                    v-else
                    :columns="importColumns"
                    :rows="imports"
                    empty-text="まだ取り込んでいません"
                >
                    <template #cell-created_at="{ value }">
                        <span class="whitespace-nowrap">{{ formatDateTime(value) }}</span>
                    </template>
                    <template #cell-status="{ value }">
                        <StatusBadge
                            kind="import"
                            :value="value"
                        />
                    </template>
                    <!-- 途中・失敗の回は API が 0 を返す（5-7）。「0」だと「目印が無かった」と読めるので「—」にする（PR #71 のレビュー） -->
                    <template #cell-marker_count="{ row, value }">
                        {{ row.status === 'succeeded' ? value : '—' }}
                    </template>
                    <template #cell-new_kari_count="{ row, value }">
                        {{ row.status === 'succeeded' ? value : '—' }}
                    </template>
                    <!-- 警告も、途中・失敗の回は [] が返る（5-7）。「なし」だと「警告が無かった」と読めるので「—」にする（PR #89 のレビュー） -->
                    <template #cell-warnings="{ row, value }">
                        <template v-if="row.status !== 'succeeded'">
                            —
                        </template>
                        <span
                            v-else
                            class="whitespace-nowrap"
                        >{{ value.length ? `⚠ ${value.length} 件` : 'なし' }}</span>
                    </template>
                    <template #cell-imported_by="{ value }">
                        {{ value?.name }}
                    </template>
                    <template #cell-error_message="{ value }">
                        <span class="text-red-800">{{ value }}</span>
                    </template>
                </DataTable>
            </div>

            <MemberPanel
                :key="project.id"
                :project-id="project.id"
                :members="project.members"
                @added="addMemberToList"
            />
        </template>
    </section>
</template>

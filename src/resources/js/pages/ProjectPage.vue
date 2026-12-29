<script setup>
// プロジェクトの詳細（F2 #15・API 仕様 5-3〜5-7）。コードの取込みと、メンバーの追加をする画面。
// - 2 つのタブは URL の ?tab= で出し分ける（無し＝取込み・members＝メンバー）。仮置きの一覧（F3）も、同じ並びのタブから移る（ProjectHeader）
// - 取込み（5-5）は時間がかかるので、すぐに「取込み中」が返る。終わるまで 2 秒ごとに結果（5-7）を見る（3 回続けて読めなければ知らせる）
// - 開いたときに取込みの途中のものがあれば（ほかの人が押した、など）、それも終わるまで見る。押して 409 が返ったときも、履歴を読み直して見る
// - 結果は、取込みの履歴（5-6）の同じ行に入れ替えて出す。終わったら、プロジェクト（仮置きの数・最後の取込み）を読み直す
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { api } from '../api/client';
import ImportSummary from '../components/projects/ImportSummary.vue';
import MemberPanel from '../components/projects/MemberPanel.vue';
import ProjectHeader from '../components/projects/ProjectHeader.vue';
import BaseButton from '../components/ui/BaseButton.vue';
import InfoTip from '../components/ui/InfoTip.vue';
import StatusBadge from '../components/ui/StatusBadge.vue';
import UiIcon from '../components/ui/UiIcon.vue';
import { useApiGet } from '../composables/useApiGet';
import { isImportStarting, withImportStarting } from '../composables/useImportStarting';
import { IMPORT_POLL_MAX_FAILURES, IMPORT_POLL_MS } from '../constants/import';
import { formatDateTime } from '../utils/datetime';

const route = useRoute();
const tab = computed(() => (route.query.tab === 'members' ? 'members' : 'import'));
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
        return 'このプロジェクトのメンバーだけが見られます。';
    }
    return `読み込めませんでした：${error.value.message}`;
});

// 取込みの履歴（5-6）。新しい順
const { data: importsData, error: importsError, reload: reloadImports } = useApiGet(() => `${projectPath.value}/imports`);
const imports = computed(() => importsData.value?.data ?? []);
const latestImport = computed(() => imports.value[0] ?? null);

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
        // 終わったので、「別の取り込みの途中です」などの知らせは消す
        trackingNotice.value = '';
        // 仮置きの数・最後の取込みの日時が変わる
        reload();
        // 開いたときに履歴を読めていなければ、結果を入れる所が無い（putImport）ので、ここで読む
        if (!importsData.value) {
            reloadImports();
        }
    } catch {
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
        trackingNotice.value = '取り込みの結果を読み込めませんでした。ページを再読み込みしてください。';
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
// 今のプロジェクトを開いてから、この画面で「取り込む」を押したか。返事は startImport が受けるので、下の見張りでは何もしない
let pressedHere = false;
// 下の見張りで、履歴を読み直しているプロジェクト。読み直すまでは、取込みの途中として扱う（もう一度押せないように）
const followingId = ref(null);
// 押してから返事が来るまでの間に、ほかの画面へ移って戻ると、返事は前の画面に届き、この画面は取込みが始まったことを知らない。
// 待っていた返事が来たら、履歴を読み直して、途中の物があれば見る。もう終わっていることもあるので、件数や URL も読み直す
watch(() => {
    const id = Number(route.params.project);
    return [id, isImportStarting(id)];
}, async ([id, now], [beforeId, before]) => {
    if (id !== beforeId || !before || now || pressedHere || trackingId.value !== null) {
        return;
    }
    followingId.value = id;
    await reloadImports();
    if (followingId.value === id && !unmounted) {
        await reload();
    }
    if (followingId.value === id) {
        followingId.value = null;
    }
});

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
    pressedHere = false;
    followingId.value = null;
    stopTracking();
});
onBeforeUnmount(() => {
    unmounted = true;
    stopTracking();
});

// 取込みの返事を待っているか、途中の取込みを見ているか
const importing = computed(() => starting.value || followingId.value !== null || trackingId.value !== null);
const urlChanged = computed(() => !!project.value && repoUrl.value.trim() !== project.value.repository_url);

async function startImport() {
    urlError.value = '';
    importError.value = '';
    trackingNotice.value = '';
    const url = repoUrl.value.trim();
    if (!url) {
        urlError.value = 'GitHub のリポジトリの URL を入力してください。';
        return;
    }
    // URL を変えたときだけ送る（送ると、プロジェクトの URL もその値に変わる＝5-5）
    const body = urlChanged.value ? { repository_url: url } : {};
    const projectId = project.value.id;
    const visit = visits;
    pressedHere = true;
    await withImportStarting(projectId, async () => {
        try {
            const res = await api.post(`/api/projects/${projectId}/imports`, body);
            if (!isShowing(projectId)) {
                return;
            }
            pressedHere = true;
            putImport(res.data);
            track(res.data.id);
            if (body.repository_url) {
                reload();
            }
        } catch (e) {
            if (!isShowing(projectId)) {
                return;
            }
            // 別のプロジェクトへ移って戻っていても、返事はここで受けた
            pressedHere = true;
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
// （「ちょうど終わりました」と「取り込んでいます」が並ぶ・捨てられた読み直しの後に文が出る、を防ぐ＝PR #89 のレビュー）
async function followRunningImport(projectId, visit) {
    if (visit === visits) {
        await reloadImports();
    }
    if (!isShowing(projectId)) {
        return;
    }
    if (visit !== visits) {
        trackingNotice.value = '別の取り込みの途中だったため、始められませんでした。必要なら、もう一度取り込んでください。';
        return;
    }
    if (importsError.value) {
        // 読み直しに失敗した。画面に残っている前の履歴からは、終わったかどうかを決めない
        trackingNotice.value = '別の取り込みの途中です。少し待ってから、ページを再読み込みしてください。';
        return;
    }
    if (!importsData.value) {
        // 読み直しの結果は、別のプロジェクトへ移って戻ったので捨てられた。戻った画面が履歴を読んだときに、途中の物を見る
        return;
    }
    if (imports.value[0]?.status === 'processing') {
        trackingNotice.value = '別の取り込みの途中です。終わると、結果が表示されます。';
        return;
    }
    trackingNotice.value = '別の取り込みが、ちょうど終わりました。必要なら、もう一度取り込んでください。';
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

const inputClass = 'mt-1.5 block w-full rounded border-0 px-3 py-2 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600';
</script>


<template>
    <!-- 説明や名前に長い URL が入っても横にはみ出さず、日本語は文節で折る -->
    <section class="space-y-5 wrap-anywhere [word-break:auto-phrase]">
        <ProjectHeader
            :project-id="route.params.project"
            :project="project"
            :current="tab"
            :importing="importing"
            :error-status="error?.status"
        />

        <p
            v-if="loading && !project"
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

        <template v-else-if="project">
            <div
                v-show="tab === 'import'"
                class="space-y-6"
            >
                <div class="card space-y-4 p-4 sm:p-5">
                    <form
                        class="flex flex-wrap items-end gap-3"
                        novalidate
                        @submit.prevent="startImport"
                    >
                        <div class="min-w-60 flex-1">
                            <div class="flex items-center gap-1.5">
                                <label
                                    for="import-url"
                                    class="text-sm font-semibold"
                                >
                                    GitHub のリポジトリの URL
                                </label>
                                <InfoTip label="コードの取り込み">
                                    コードの中の目印を探して、仮置きの一覧にします。コードを直した後は、もう一度取り込むと反映されます。
                                </InfoTip>
                            </div>
                            <input
                                id="import-url"
                                v-model="repoUrl"
                                type="url"
                                placeholder="https://github.com/example/reservation-app"
                                :class="[inputClass, { 'bg-gray-100 text-gray-600': importing }]"
                                :readonly="importing"
                                :aria-invalid="urlError ? 'true' : undefined"
                            >
                        </div>
                        <BaseButton
                            type="submit"
                            :loading="starting"
                            :disabled="importing"
                        >
                            {{ project.last_imported_at ? 'もう一度取り込む' : '取り込む' }}
                        </BaseButton>
                    </form>
                    <p
                        v-if="urlError"
                        class="text-sm text-red-700"
                        role="alert"
                    >
                        {{ urlError }}
                    </p>
                    <p
                        v-if="urlChanged && repoUrl.trim() && project.repository_url"
                        class="text-sm text-gray-600"
                    >
                        プロジェクトに登録した URL も、この URL に変わります。
                    </p>
                    <!-- まだ一度も取り込んでいないときだけ、先にコードへ目印を書くことを伝える -->
                    <p
                        v-if="!project.last_imported_at"
                        class="text-sm text-gray-700"
                    >
                        取り込む前に、仮に決めた所のすぐ上に、目印を書いてください。
                        <code class="mt-1.5 block w-fit rounded bg-gray-100 px-2 py-1 font-mono text-xs">// KARI(Q-001): 何が分からなくて、どう仮に決めたか</code>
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
                    <!-- ふだんは下の結果に「取り込み中」が出るので、読み上げにだけ伝える。履歴を読めなかったときは、目にも見せる -->
                    <p
                        :class="trackingId !== null && latestImport?.status !== 'processing' ? 'text-sm text-gray-600' : 'sr-only'"
                        role="status"
                    >
                        {{ trackingId === null ? '' : '取り込んでいます' }}
                    </p>

                    <ImportSummary
                        v-if="latestImport"
                        :tracking="trackingId === latestImport.id"
                        class="border-t border-gray-100 pt-4"
                        :item="latestImport"
                    />
                    <BaseButton
                        v-if="project.last_imported_at"
                        variant="secondary"
                        :to="{ name: 'projects.structure-map', params: { project: project.id } }"
                    >
                        構造マップを見る
                    </BaseButton>
                </div>

                <p
                    v-if="importsError"
                    class="text-sm text-red-700"
                    role="alert"
                >
                    前の取り込みを読み込めませんでした：{{ importsError.message }}
                </p>
                <section
                    v-else-if="imports.length > 1"
                    aria-labelledby="past-imports"
                >
                    <h2
                        id="past-imports"
                        class="text-sm font-semibold"
                    >
                        前の取り込み
                    </h2>
                    <ul class="card mt-2 divide-y divide-gray-100 text-sm">
                        <li
                            v-for="item in imports.slice(1)"
                            :key="item.id"
                            class="flex flex-wrap items-baseline gap-x-4 gap-y-1 px-4 py-2.5"
                        >
                            <span class="w-24 shrink-0">
                                <StatusBadge
                                    kind="import"
                                    :value="item.status"
                                />
                            </span>
                            <span class="text-gray-600">{{ formatDateTime(item.created_at) }}・{{ item.imported_by?.name }}</span>
                            <span
                                v-if="item.status === 'succeeded'"
                                class="flex flex-wrap items-center gap-x-3"
                            >
                                <span>目印 {{ item.marker_count }} 個<template v-if="item.new_kari_count">（新しい仮置き {{ item.new_kari_count }} 個）</template></span>
                                <span
                                    v-if="item.warnings.length"
                                    class="inline-flex items-center gap-1 text-amber-900"
                                ><UiIcon name="warning" />{{ item.warnings.length }} 件</span>
                            </span>
                            <span
                                v-else-if="item.error_message"
                                class="text-red-800"
                            >{{ item.error_message }}</span>
                        </li>
                    </ul>
                </section>
            </div>

            <MemberPanel
                v-show="tab === 'members'"
                :key="project.id"
                :project-id="project.id"
                :members="project.members"
                @added="addMemberToList"
            />
        </template>
    </section>
</template>

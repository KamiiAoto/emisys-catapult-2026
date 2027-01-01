<script setup>
// 仮置き詳細（F4 #17）に、コード構造グラフ（G5 #39・API 仕様 6-5）を出す。描くのは担当D の部品（components/graph/KariGraph.vue）。
// - グラフは、仮置きの場所（6-2 の locations）のうち、選んでいる 1 か所の分を取る（location_id が必須・最初は 1 か所目）。場所が 2 か所以上なら、どの場所のグラフかを選ぶ（親が URL の ?location_id= に入れる）
// - 場所の記録が無い仮置きは、location_id が無いので API を呼ばない
// - 取れなかった（403・404・422・503 など）は KariGraph の error に、グラフの生成の失敗・解析中は data.status で出す（6-5 の error_message）
// - グラフのどこに当たるかが分かった場所は、構造マップ（G5 #39）の同じ場所を開ける
// - グラフは仮置きの理由・状態を変えても変わらないので、仮置きを読み直しても取り直さない。解析中のときなどは「読み直す」で取り直す
import { computed } from 'vue';
import { useApiGet } from '../../composables/useApiGet';
import KariGraph from '../graph/KariGraph.vue';
import BaseButton from '../ui/BaseButton.vue';

const props = defineProps({
    kariId: { type: String, required: true },
    projectId: { type: Number, required: true },
    // 6-2 の locations（id・file_path・line）
    locations: { type: Array, default: () => [] },
});

// 選んだ場所の id。まだ選んでいない・この仮置きの場所に無い（取り込み直して変わった）ときは、最初の場所のグラフを出す（場所が無ければ呼ばない）
const chosenId = defineModel('chosenId', { type: Number, default: null });
const locationId = computed({
    get: () => (props.locations.find((location) => location.id === chosenId.value) ?? props.locations[0])?.id ?? null,
    set: (id) => {
        chosenId.value = id;
    },
});

const { data, error, loading, reload } = useApiGet(() => (locationId.value
    ? `/api/karis/${props.kariId}/graph?location_id=${locationId.value}`
    : ''));
const graph = computed(() => data.value?.data ?? null);
// 「再読み込み」を出すのは、グラフが出ていないとき（解析中・失敗・取れなかった）だけ
const canReload = computed(() => !!error.value || (!!graph.value && !(graph.value.status === 'succeeded' && graph.value.link)));

// 構造マップの同じ場所へのリンク。マップに出ない場所（PHP でない・対象外・グラフがまだ無いなど）では出さない。
// 仮置きの場所は、最新の取込みの物とは限らない（コードから消えた仮置き）ので、グラフと同じ取込み版を開く
const mapTo = computed(() => {
    // 場所を選び直して読んでいる間と、読めなかったときは、前の場所のグラフが data に残っている
    if (loading.value || error.value || !graph.value?.link?.node_ids?.length) {
        return null;
    }
    return {
        name: 'projects.structure-map',
        params: { project: props.projectId },
        query: { import_id: graph.value.snapshot.import_id, location_id: locationId.value },
    };
});

const errorText = computed(() => {
    if (!error.value) {
        return '';
    }
    if (error.value.status === 403) {
        return 'このプロジェクトのメンバーだけが見られます。';
    }
    if (error.value.status === 404) {
        return 'この仮置きは見つかりません。';
    }
    // 場所がこの仮置きの物でない（取り込み直して場所が変わった）など。ほかの 422（max_nodes など）は下の文で出す
    if (error.value.status === 422 && error.value.body?.errors?.location_id) {
        return 'この場所のグラフは表示できません。ページを再読み込みしてください。';
    }
    // 503 は、読取りの上限を超えた（「グラフが大きすぎるため表示できません。」）。API の文をそのまま出す
    return `グラフを読み込めませんでした：${error.value.message}`;
});

const selectClass = 'mt-1 block w-full rounded border-0 px-3 py-2 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600';
</script>

<template>
    <div class="space-y-3">
        <p
            v-if="!locations.length"
            class="text-sm text-gray-700"
        >
            直す場所が分からないため、グラフを表示できません。
        </p>
        <template v-else>
            <div
                v-if="locations.length > 1 || canReload || mapTo"
                class="flex flex-wrap items-end gap-3"
            >
                <label
                    v-if="locations.length > 1"
                    class="block min-w-0 flex-1 text-sm"
                >
                    表示する場所
                    <select
                        v-model="locationId"
                        :class="selectClass"
                    >
                        <option
                            v-for="location in locations"
                            :key="location.id"
                            :value="location.id"
                        >
                            {{ location.file_path }}:{{ location.line }}
                        </option>
                    </select>
                </label>
                <BaseButton
                    v-if="canReload"
                    variant="secondary"
                    class="ml-auto"
                    :loading="loading"
                    @click="reload"
                >
                    再読み込み
                </BaseButton>
                <RouterLink
                    v-if="mapTo"
                    :to="mapTo"
                    class="ml-auto text-sm text-blue-700 hover:underline"
                >
                    構造マップで開く
                </RouterLink>
            </div>
            <KariGraph
                :graph="graph"
                :loading="loading"
                :error="errorText"
            />
        </template>
    </div>
</template>

<script setup>
// 仮置き詳細（F4 #17）に、コード構造グラフ（G5 #39・API 仕様 6-5）を出す。描くのは担当D の部品（components/graph/KariGraph.vue）。
// - グラフは、仮置きの場所（6-2 の locations）のうち、選んでいる 1 か所の分を取る（location_id が必須・最初は 1 か所目）。場所が 2 か所以上なら、どの場所のグラフかを選ぶ
// - 場所の記録が無い仮置きは、location_id が無いので API を呼ばない
// - 取れなかった（403・404・422・503 など）は KariGraph の error に、グラフの生成の失敗・解析中は data.status で出す（6-5 の error_message）
// - グラフは仮置きの理由・状態を変えても変わらないので、仮置きを読み直しても取り直さない。解析中のときなどは「読み直す」で取り直す
import { computed, ref, watch } from 'vue';
import { useApiGet } from '../../composables/useApiGet';
import KariGraph from '../graph/KariGraph.vue';
import BaseButton from '../ui/BaseButton.vue';

const props = defineProps({
    kariId: { type: String, required: true },
    // 6-2 の locations（id・file_path・line）
    locations: { type: Array, default: () => [] },
});

const locationId = ref(props.locations[0]?.id ?? null);

// 仮置きを読み直して、選んでいた場所が無くなったときは、最初の場所に戻す（場所が無くなったら呼ばない）
watch(() => props.locations, (list) => {
    if (!list.some((location) => location.id === locationId.value)) {
        locationId.value = list[0]?.id ?? null;
    }
});

const { data, error, loading, reload } = useApiGet(() => (locationId.value
    ? `/api/karis/${props.kariId}/graph?location_id=${locationId.value}`
    : ''));
const graph = computed(() => data.value?.data ?? null);

const errorText = computed(() => {
    if (!error.value) {
        return '';
    }
    if (error.value.status === 403) {
        return 'このプロジェクトのメンバーではないため、グラフを見られません。';
    }
    if (error.value.status === 404) {
        return '仮置きが見つかりません。';
    }
    // 場所がこの仮置きの物でない（取り込み直して場所が変わった）など。ほかの 422（max_nodes など）は下の文で出す
    if (error.value.status === 422 && error.value.body?.errors?.location_id) {
        return 'グラフを出す場所の指定が正しくありません。画面を読み直してください。';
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
            場所の記録が無いため、グラフを出せません。目印を直して取り込み直すと、ここに出ます。
        </p>
        <template v-else>
            <div class="flex flex-wrap items-end gap-3">
                <label
                    v-if="locations.length > 1"
                    class="block min-w-0 flex-1 text-sm"
                >
                    どの場所のグラフか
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
                <p
                    v-else
                    class="min-w-0 flex-1 font-mono text-sm text-gray-700"
                >
                    {{ locations[0].file_path }}:{{ locations[0].line }}
                </p>
                <BaseButton
                    variant="secondary"
                    :loading="loading"
                    @click="reload"
                >
                    読み直す
                </BaseButton>
            </div>
            <KariGraph
                :graph="graph"
                :loading="loading"
                :error="errorText"
            />
        </template>
    </div>
</template>

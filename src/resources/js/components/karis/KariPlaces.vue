<script setup>
// 直す場所（6-2 の locations）。ファイルと、その行のコード。GitHub から取り込んだときは、同じ行を GitHub で開ける。
// リンクは、その場所を見つけた取込み（5-7）のリポジトリとコミットから作る（この画面のコードと同じ中身の行が開く）。
// zip の取込みや、取込みを読めなかったときは、リンクだけ出さない
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useApiGet } from '../../composables/useApiGet';
import { githubLineUrl } from '../../utils/githubUrl';
import UiIcon from '../ui/UiIcon.vue';

const props = defineProps({
    adopted: Boolean,
    // 「修正済み」の後。コードは、この場所を最後に見つけた取込みの物なので、直す前のことがある。見出しを「直す場所」にしない
    fixed: Boolean,
    // 仮置きの番号（Q-008）。コードの中の目印 KARI(Q-008) を、エディタで探せるように出す
    code: { type: String, required: true },
    locations: { type: Array, required: true },
    // 選んだ場所の id（構造マップから開いたとき・グラフで場所を選んだとき）。場所が 2 か所以上なら、その場所を線で囲む
    chosenId: { type: Number, default: null },
});

// 場所は、どれも最後に見つかった取込みの物（6-2）なので、1 つ目の取込みを読めばよい
const importId = computed(() => props.locations[0]?.import_id ?? null);
const { data } = useApiGet(() => (importId.value ? `/api/imports/${importId.value}` : ''));
const places = computed(() => props.locations.map((location) => ({
    ...location,
    url: githubLineUrl(data.value?.data, location.file_path, location.line),
    chosen: props.locations.length > 1 && location.id === props.chosenId,
})));

// 場所が多くて、選んだ場所が画面の外にあるときは、見える所まで動かす。
// 画面の下には「修正済みにする」のバーが貼り付くので、隠れないように、その分（scroll-mb-24）を空けて止める
const list = ref(null);
function showChosen() {
    list.value?.querySelector('[aria-current]')?.scrollIntoView?.({ block: 'nearest' });
}
onMounted(showChosen);
// 狭い画面では、取込みを読めて「GitHub で開く」が出ると、上の場所の高さが伸びて下へずれるので、もう一度だけ動かす。
// 取込みが遅れて届くまでに、開発者が画面を触っていたら、選んだ場所へは動かさず、今いる欄を同じ高さに残す
// （質問を書いている途中に、書いている欄が画面の外へ出ないように）
const TOUCHES = ['pointerdown', 'keydown', 'wheel', 'touchmove'];
let touched = false;
let shownAt = 0;
function onTouch() {
    touched = true;
    stopWatching();
}
function stopWatching() {
    TOUCHES.forEach((name) => window.removeEventListener(name, onTouch, true));
}
onMounted(() => {
    shownAt = window.scrollY;
    TOUCHES.forEach((name) => window.addEventListener(name, onTouch, { capture: true, passive: true }));
});
onBeforeUnmount(stopWatching);
watch(data, async () => {
    stopWatching();
    const active = document.activeElement;
    const top = active?.getBoundingClientRect().top;
    // スクロールバーをつかんで動かしたときは、上の操作のどれも届かないので、位置でも見る
    const moved = touched || Math.abs(window.scrollY - shownAt) > 1;
    await nextTick();
    if (!moved) {
        showChosen();
    } else if (active?.isConnected) {
        window.scrollBy(0, active.getBoundingClientRect().top - top);
    }
}, { once: true });
</script>

<template>
    <section aria-labelledby="kari-places">
        <h2
            id="kari-places"
            class="mb-2 flex flex-wrap items-baseline text-sm font-semibold"
        >
            {{ fixed ? '最後に見つかった場所' : '直す場所' }}
            <span
                v-if="places.length > 1"
                class="ml-1 font-normal text-gray-600"
            >{{ places.length }} か所</span>
            <span class="ml-auto select-all font-mono text-xs font-normal text-gray-600">{{ adopted ? code : `KARI(${code})` }}</span>
        </h2>
        <p
            v-if="adopted"
            class="mb-2 text-xs text-violet-900"
        >
            目印なし候補から開発者が採用した箇所です。行番号は最後に採用・照合できた比較条件の位置です。
        </p>
        <!-- 初めて見つかった時に書式が違う・目印の下にコードが無いと、場所の記録が無いまま仮置きができる（docs/marker.md 6章） -->
        <p
            v-if="!places.length"
            class="card p-4 text-sm text-gray-700"
        >
            {{ adopted ? '採用箇所を確認できません。' : fixed ? '場所の記録はありません。' : '目印を直してもう一度取り込むと、ここに表示されます。' }}
        </p>
        <ul
            v-else
            ref="list"
            class="card divide-y divide-gray-200 overflow-hidden"
        >
            <li
                v-for="place in places"
                :key="place.id"
                :aria-current="place.chosen ? 'location' : undefined"
                class="scroll-mb-24"
                :class="place.chosen ? 'rounded-md outline-2 -outline-offset-2 outline-blue-600' : ''"
            >
                <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-3 py-2">
                    <p class="min-w-0 break-all font-mono text-sm text-gray-800">
                        {{ place.file_path }}
                    </p>
                    <a
                        v-if="place.url"
                        :href="place.url"
                        target="_blank"
                        rel="noopener"
                        class="inline-flex shrink-0 scroll-mb-24 items-center gap-1 text-sm text-blue-700 hover:underline"
                    >
                        GitHub で開く
                        <UiIcon name="external" />
                    </a>
                </div>
                <pre class="flex gap-4 overflow-x-auto bg-gray-900 px-3 py-2.5 text-sm text-gray-100"><span class="select-none text-gray-400">{{ place.line }}</span><code>{{ place.snippet || (adopted ? '（引用なし）' : '（目印の下にコードがありません）') }}</code></pre>
                <!-- 1 か所だけのときは、上の案内（utils/kariAdvice.js）に書いてある -->
                <p
                    v-if="!adopted && !place.marker_present && places.length > 1"
                    class="px-3 py-2 text-sm text-red-800"
                >
                    目印が消えています
                </p>
            </li>
        </ul>
    </section>
</template>

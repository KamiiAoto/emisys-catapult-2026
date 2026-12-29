<script setup>
import { computed, useId } from 'vue';
import InfoTip from '../ui/InfoTip.vue';
import { graphLayout, nodeLabels } from './graphLayout.mjs';

const props = defineProps({
    graph: { type: Object, default: null },
    loading: Boolean,
    error: { type: String, default: '' },
});

// 画面に出す言葉。API の値（METHOD・CALLS・partial など）と、中で使う番号は画面に出さない
const NODE_TEXT = { FILE: 'ファイル', CLASS: 'クラス', FUNCTION: '関数', METHOD: 'メソッド' };
const EDGE_TEXT = { CONTAINS: '中に含む', CALLS: '呼び出す' };
// 仮置きの場所が、グラフのどこに当たるか（link.status）。1 つに決まったとき（linked）は、太枠で分かるので文を出さない
const LINK_TEXT = {
    linked: '',
    ambiguous: 'この仮置きの場所を、1 つに決められませんでした。',
    unmatched: 'この仮置きの場所が見つからないため、グラフを表示できません。',
    out_of_scope: 'この仮置きがあるファイルは、グラフの対象外です。',
};
// グラフになるファイル（取込みで読む範囲。graph.md・#221）。範囲を広げる時は、ここと KariGraphQuery の FAILED_OUT_OF_SCOPE_TEXT も直す
const SCOPE_TEXT = 'グラフになるのは、いちばん上の app フォルダの、すぐ下にある PHP のファイルだけです。';
// unmatched のうち、場所は分かっていて、ファイルの方を読み取れなかった時の理由（link.reason）
const UNREAD_FILE = ['parse_failed', 'source_or_scope_unverified'];

const arrow = useId();
const layout = computed(() => {
    if (props.graph?.status !== 'succeeded' || !props.graph?.link || !props.graph?.snapshot || !props.graph?.coverage || !Object.hasOwn(LINK_TEXT, props.graph.link.status)) {
        return null;
    }
    try {
        return graphLayout(props.graph);
    } catch {
        return null;
    }
});
const statusMessage = computed(() => {
    if (!props.graph) {
        return '';
    }
    if (props.graph.status === 'not_generated') {
        return 'この取り込みのグラフは、まだありません。';
    }
    if (props.graph.status === 'processing') {
        return 'グラフを作っています…';
    }
    if (props.graph.status === 'failed') {
        return props.graph.error_message || 'グラフを作れませんでした。';
    }
    if (props.graph.status === 'succeeded' && props.graph.link === null) {
        return 'この仮置きがグラフのどこに当たるかは、まだ調べていません。';
    }
    return 'グラフを表示できません。';
});
const linkText = computed(() => {
    const { status, reason } = props.graph?.link ?? {};
    if (status === 'unmatched' && UNREAD_FILE.includes(reason)) {
        return 'この仮置きがあるファイルを読み取れなかったため、グラフを表示できません。';
    }
    return status === 'out_of_scope' ? LINK_TEXT[status] + SCOPE_TEXT : LINK_TEXT[status];
});
// 箱の中に出す名前（入りきる長さにした物）。省いていない名前は、マウスを乗せた時と一覧に出す
const labels = computed(() => nodeLabels(layout.value?.nodes ?? []));
// 読み取れなかった所。数（unresolved_reference_count）に入るのは「つながり」だけで、丸ごと読み取れなかったファイルは入らない。数があっても、ほかに抜けた所が無いとは言えない
const coverageText = computed(() => {
    const { status, unresolved_reference_count: places } = props.graph?.coverage ?? {};
    if (places) {
        return `つながりを読み取れなかった所が ${places} か所あります。ほかにも、読み取れなかったコードがあるかもしれません。`;
    }
    return status === 'partial' ? '一部のコードを読み取れませんでした。' : '';
});
// 太枠の説明。メソッドか関数の外（クラスの定数など）のときは、その場所が入っているクラスかファイルが太枠になる
const boldText = computed(() => {
    const link = props.graph?.link;
    if (link?.status === 'ambiguous') {
        return 'この仮置きの場所の候補';
    }
    if (link?.match_level === 'enclosing_fallback') {
        return `この仮置きが入っている${link.precision === 'file' ? 'ファイル' : 'クラス'}`;
    }
    return 'この仮置きの場所';
});

// 線の説明（図の線にマウスを乗せたとき）と、一覧に出す文。まだ確認していない線（candidate）には「（候補）」を付ける
const candidateMark = (edge) => (edge.status === 'candidate' ? '（候補）' : '');
const nodeName = (id) => layout.value.nodes.find((node) => node.id === id).name;
const edgeSentence = (edge) => (edge.type === 'CALLS'
    ? `${nodeName(edge.source)} が ${nodeName(edge.target)} を呼び出す`
    : `${nodeName(edge.source)} の中に ${nodeName(edge.target)} がある`) + candidateMark(edge);
</script>

<template>
    <div
        class="space-y-3 text-sm"
        aria-live="polite"
    >
        <p v-if="loading">
            読み込んでいます…
        </p>
        <p
            v-else-if="error"
            role="alert"
        >
            {{ error }}
        </p>
        <p v-else-if="!graph">
            グラフをまだ読み込んでいません。
        </p>
        <p v-else-if="graph.status !== 'succeeded' || graph.link === null">
            {{ statusMessage }}
        </p>
        <p
            v-else-if="!layout"
            role="alert"
        >
            グラフを表示できません。
        </p>
        <template v-else>
            <p v-if="linkText">
                {{ linkText }}
            </p>
            <p v-if="coverageText && layout.nodes.length">
                {{ coverageText }}
            </p>
            <p
                v-if="graph.truncated && layout.nodes.length"
                class="font-semibold"
            >
                この図は一部だけです。出ていない箱や線があります。
            </p>
            <p
                v-if="layout.nodes.length"
                class="flex flex-wrap items-center gap-x-4 text-gray-600"
            >
                <span>実線：コードから読み取れたつながり</span>
                <span>破線：まだ確認していない候補</span>
                <span class="inline-flex items-center gap-x-2">
                    太枠：{{ boldText }}
                    <InfoTip label="グラフの見方">
                        コードを読み取って作った図です。実際に動かした時のつながりとは、違うことがあります。{{ SCOPE_TEXT }}
                    </InfoTip>
                </span>
            </p>
            <p v-else-if="!['unmatched', 'out_of_scope'].includes(graph.link.status)">
                グラフを表示できません。
            </p>
            <div
                v-if="layout.nodes.length"
                class="overflow-auto rounded border border-gray-200"
                style="max-height: 32rem"
            >
                <svg
                    :viewBox="`0 0 ${layout.width} ${layout.height}`"
                    :width="layout.width"
                    :height="layout.height"
                    role="img"
                    aria-label="コード構造グラフ（詳細は下の一覧）"
                >
                    <defs><marker
                        :id="arrow"
                        markerWidth="8"
                        markerHeight="8"
                        refX="7"
                        refY="3"
                        orient="auto"
                        markerUnits="userSpaceOnUse"
                    ><path
                        d="M 0 0 L 7 3 L 0 6 z"
                        fill="#475569"
                    /></marker></defs>
                    <path
                        v-for="edge in layout.edges"
                        :key="edge.id"
                        :d="edge.d"
                        fill="none"
                        stroke="#475569"
                        stroke-width="1.5"
                        :stroke-dasharray="edge.status === 'candidate' ? '6 4' : undefined"
                        :marker-end="`url(#${arrow})`"
                    ><title>{{ EDGE_TEXT[edge.type] }}{{ candidateMark(edge) }}</title></path>
                    <g
                        v-for="node in layout.nodes"
                        :key="node.id"
                        :transform="`translate(${node.x},${node.y})`"
                    >
                        <title>{{ node.name }} — {{ node.path }}:{{ node.start_line }}–{{ node.end_line }}</title>
                        <rect
                            x="-100"
                            y="-24"
                            width="200"
                            height="48"
                            rx="5"
                            fill="#fff"
                            stroke="#334155"
                            :stroke-width="graph.link.node_ids.includes(node.id) ? 3 : 1"
                        />
                        <text
                            y="-6"
                            text-anchor="middle"
                            font-size="11"
                        >{{ NODE_TEXT[node.type] }}</text>
                        <text
                            y="12"
                            text-anchor="middle"
                            font-size="11"
                        >{{ labels.get(node.id) }}</text>
                    </g>
                </svg>
            </div>
            <details v-if="layout.nodes.length">
                <summary>一覧で見る</summary>
                <ul class="list-disc pl-5">
                    <li
                        v-for="node in layout.nodes"
                        :key="node.id"
                    >
                        {{ NODE_TEXT[node.type] }} {{ node.name }} — {{ node.path }}:{{ node.start_line }}–{{ node.end_line }}
                    </li>
                </ul>
                <ul class="list-disc pl-5">
                    <li
                        v-for="edge in layout.edges"
                        :key="edge.id"
                    >
                        {{ edgeSentence(edge) }}<span v-if="edge.site"> — {{ edge.site.path }}:{{ edge.site.line }}</span>
                    </li>
                </ul>
            </details>
        </template>
    </div>
</template>

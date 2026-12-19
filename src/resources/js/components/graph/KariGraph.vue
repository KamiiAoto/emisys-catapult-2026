<script setup>
import { computed, useId } from 'vue';
import { graphLayout } from './graphLayout.mjs';

const props = defineProps({
    graph: { type: Object, default: null },
    loading: Boolean,
    error: { type: String, default: '' },
});
const arrow = useId();
const layout = computed(() => {
    if (props.graph?.status !== 'succeeded' || !props.graph?.link || !props.graph?.snapshot || !props.graph?.coverage) {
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
        return 'この取込み版のグラフは未生成です。';
    }
    if (props.graph.status === 'processing') {
        return '解析中です。';
    }
    if (props.graph.status === 'failed') {
        return props.graph.error_message || 'グラフの生成に失敗しました。';
    }
    if (props.graph.status === 'succeeded' && props.graph.link === null) {
        return '仮置きとの照合結果は未保存です。';
    }
    return 'グラフの状態を確認できません。';
});
const linkText = computed(() => ({
    linked: '照合済み',
    ambiguous: '複数候補（未確定）',
    unmatched: '解析対象内の照合失敗',
    out_of_scope: '解析対象外',
})[props.graph?.link?.status] ?? '照合結果なし');
</script>

<template>
    <div
        class="space-y-3 text-sm"
        aria-live="polite"
    >
        <p v-if="loading">
            構造グラフを取得しています。
        </p>
        <p
            v-else-if="error"
            role="alert"
        >
            {{ error }}
        </p>
        <p v-else-if="!graph">
            構造グラフは取得されていません。
        </p>
        <p v-else-if="graph.status !== 'succeeded' || graph.link === null">
            {{ statusMessage }}
        </p>
        <p
            v-else-if="!layout"
            role="alert"
        >
            グラフのデータ形式が不正です。
        </p>
        <template v-else>
            <p>取込み {{ graph.snapshot.import_id }} / グラフ {{ graph.snapshot.graph_run_id }} — {{ linkText }}<span v-if="graph.link.match_level === 'enclosing_fallback'">（包含する要素への粗い照合）</span><span v-else-if="graph.link.match_level === 'direct'">（直接照合）</span></p>
            <p v-if="graph.link.reason">
                理由: {{ graph.link.reason }}
            </p>
            <p>解析被覆: {{ graph.coverage.status }}（対象外 {{ graph.coverage.unsupported_count }} / 未解決参照 {{ graph.coverage.unresolved_reference_count }}）</p>
            <p
                v-if="graph.truncated"
                class="font-semibold"
            >
                表示範囲の上限に到達しました。解析被覆とは別の制限です。
            </p>
            <p class="text-gray-600">
                実線: 確定辺 / 破線: 候補辺（未承認） / 太枠: 照合候補または確定照合。静的な関係であり実行時の挙動を保証しません。
            </p>
            <p v-if="!layout.nodes.length">
                表示対象のノードがありません。
            </p>
            <div
                v-else
                class="overflow-auto rounded border border-gray-300"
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
                    ><title>{{ edge.type }} / {{ edge.status }} / {{ edge.id }}</title></path>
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
                        >{{ node.type }} · #{{ node.id }}</text>
                        <text
                            y="12"
                            text-anchor="middle"
                            font-size="11"
                        >{{ node.name.length > 24 ? `${node.name.slice(0, 21)}…` : node.name }}</text>
                    </g>
                </svg>
            </div>
            <details>
                <summary>ノードと辺の詳細</summary>
                <ul class="list-disc pl-5">
                    <li
                        v-for="node in layout.nodes"
                        :key="node.id"
                    >
                        #{{ node.id }} {{ node.type }} {{ node.name }} — {{ node.path }}:{{ node.start_line }}–{{ node.end_line }}
                    </li>
                </ul>
                <ul class="list-disc pl-5">
                    <li
                        v-for="edge in layout.edges"
                        :key="edge.id"
                    >
                        #{{ edge.id }}: {{ edge.source }} → {{ edge.target }} / {{ edge.type }} / {{ edge.status }}<span v-if="edge.site"> — {{ edge.site.path }}:{{ edge.site.line }}</span>
                    </li>
                </ul>
            </details>
        </template>
    </div>
</template>

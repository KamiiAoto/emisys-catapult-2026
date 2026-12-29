// 箱に入る長さ（幅 200・字の大きさ 11）
const LABEL_MAX = 28;
// 長い名前は真ん中を省く（クラス名の頭と、メソッド名の終わりで見分ける）
const middle = (text) => (text.length > LABEL_MAX ? `${text.slice(0, 11)}…${text.slice(-16)}` : text);
const tail = (text) => (text.length > LABEL_MAX ? `…${text.slice(1 - LABEL_MAX)}` : text);

/** 箱の中に出す名前（id => 名前）。入りきらない名前は、名前空間を省く。それで同じ字になる箱どうしは、省く前の名前の終わりの方を出す */
export function nodeLabels(nodes) {
    const short = nodes.map(({ name }) => (name.length > LABEL_MAX ? middle(name.split('\\').pop()) : name));
    return new Map(nodes.map((node, i) => [node.id, short.indexOf(short[i]) === short.lastIndexOf(short[i]) ? short[i] : tail(node.name)]));
}

// G5 isolated prototype. No graph mutation or semantic inference.
export function graphLayout(data) {
    if (!data || !Array.isArray(data.nodes) || !Array.isArray(data.edges)) throw new Error('invalid graph');
    const nodes = [...data.nodes].sort((a, b) => a.id - b.id);
    const ids = new Set();
    for (const n of nodes) {
        if (!Number.isSafeInteger(n.id) || n.id < 1 || ids.has(n.id) || !['FILE', 'CLASS', 'FUNCTION', 'METHOD'].includes(n.type) || typeof n.name !== 'string' || typeof n.path !== 'string' || !Number.isInteger(n.start_line) || !Number.isInteger(n.end_line) || n.start_line < 1 || n.start_line > n.end_line) throw new Error('invalid node');
        ids.add(n.id);
    }
    const edges = [...data.edges].sort((a, b) => a.id - b.id);
    const edgeIds = new Set();
    for (const e of edges) {
        if (!Number.isSafeInteger(e.id) || e.id < 1 || edgeIds.has(e.id) || !ids.has(e.source) || !ids.has(e.target) || !['CONTAINS', 'CALLS'].includes(e.type) || !['confirmed', 'candidate'].includes(e.status)) throw new Error('invalid edge');
        edgeIds.add(e.id);
    }
    if (typeof data.truncated !== 'boolean' || !Array.isArray(data.link?.node_ids) || data.link.node_ids.some(id => !ids.has(id)) || (data.center !== null && !ids.has(data.center))) throw new Error('invalid center/link');
    const cols = Math.max(1, Math.min(3, Math.ceil(Math.sqrt(nodes.length))));
    const positioned = nodes.map((n, i) => ({ ...n, x: 125 + (i % cols) * 250, y: 100 + Math.floor(i / cols) * 180 }));
    const byId = new Map(positioned.map(n => [n.id, n]));
    const groups = new Map();
    for (const e of edges) {
        const key = [Math.min(e.source, e.target), Math.max(e.source, e.target)].join(':');
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push(e);
    }
    const paths = [];
    for (const group of groups.values()) {
        group.forEach((e, i) => {
            const a = byId.get(e.source), b = byId.get(e.target);
            let d;
            if (a.id === b.id) {
                const r = 42 + 14 * i;
                d = `M ${a.x - 26} ${a.y - 24} C ${a.x - r} ${a.y - 24 - r}, ${a.x + r} ${a.y - 24 - r}, ${a.x + 26} ${a.y - 24}`;
            } else {
                const dx = b.x - a.x, dy = b.y - a.y, norm = Math.hypot(dx, dy);
                const ux = dx / norm, uy = dy / norm;
                const sign = a.id < b.id ? 1 : -1;
                const offset = (i - (group.length - 1) / 2) * 24 * sign;
                const inset = Math.min(100 / Math.max(Math.abs(ux), 0.001), 24 / Math.max(Math.abs(uy), 0.001));
                d = `M ${a.x + ux * inset} ${a.y + uy * inset} Q ${(a.x + b.x) / 2 - uy * offset} ${(a.y + b.y) / 2 + ux * offset} ${b.x - ux * (inset + 4)} ${b.y - uy * (inset + 4)}`;
            }
            paths.push({ ...e, d });
        });
    }
    return { nodes: positioned, edges: paths, width: cols * 250, height: Math.max(200, Math.ceil(nodes.length / cols) * 180 + 20) };
}

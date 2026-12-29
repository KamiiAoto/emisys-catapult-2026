// 箱に入る長さ（幅 200・字の大きさ 11）
const LABEL_MAX = 28;
// 長い名前は真ん中を省く（クラス名の頭と、メソッド名の終わりで見分ける）
const middle = (text) => (text.length > LABEL_MAX ? `${text.slice(0, 11)}…${text.slice(-16)}` : text);
const tail = (text) => (text.length > LABEL_MAX ? `…${text.slice(1 - LABEL_MAX)}` : text);

const short = (text) => (text.length > LABEL_MAX ? middle(text.split('\\').pop()) : text);

// 名前を単語に分ける（長すぎる単語は 12 文字ずつ）
const words = (name) => name.match(/::|_?[A-Z]?[a-z0-9]{1,24}(?![a-z0-9])|[A-Z]{1,24}(?![a-z])|[\\/_.]|.{1,12}?(?=[A-Z\\/_.:]|$)|.{1,12}/gu) ?? [];

// 続いた単語を 1 か所か 2 か所だけ残した字を選ぶ。others に当てはまる名前が少ない物、メソッド名の入る物、長い物の順。used にある字は使わない
function distinct(name, others, used) {
    const parts = words(name);
    const method = parts.lastIndexOf('::') + 1;
    // 同じ名前は、どう残しても当てはまる
    const least = others.filter((other) => other === name).length;
    const runs = [];
    for (let from = 0; from < parts.length; from++) {
        // とても長い名前は、始めと終わりの 30 語ずつだけを見る（画面を止めないため）
        if (from === 30 && parts.length > 60) from = parts.length - 30;
        let text = '';
        for (let to = from; to < parts.length && (text += parts[to]).length <= LABEL_MAX; to++) runs.push({ from, to, text });
    }
    let best = { label: null, count: Infinity, rank: 0 };
    const consider = (first, second = first) => {
        const open = first.from > 0, cut = second.to < parts.length - 1, two = second !== first;
        const size = first.text.length + (two ? second.text.length + 1 : 0) + open + cut;
        const rank = size + (second.to >= method ? LABEL_MAX : 0);
        if (size > LABEL_MAX || (best.count === least && rank <= best.rank)) return;
        const label = `${open ? '…' : ''}${first.text}${two ? `…${second.text}` : ''}${cut ? '…' : ''}`;
        if (used.has(label)) return;
        const fits = (other) => {
            const at = open ? other.indexOf(first.text) : other.startsWith(first.text) ? 0 : -1;
            if (at < 0) return false;
            const end = at + first.text.length;
            if (!two) return cut || (open ? other.endsWith(first.text) : other === first.text);
            return cut ? other.indexOf(second.text, end) >= 0 : other.length - second.text.length >= end && other.endsWith(second.text);
        };
        let count = 0;
        for (const other of others) if (fits(other) && ++count > best.count) return;
        if (count < best.count || rank > best.rank) best = { label, count, rank };
    };
    for (const first of runs) {
        consider(first);
        for (const second of runs) {
            if (second.from > first.to + 1 && first.text.length + second.text.length < LABEL_MAX) consider(first, second);
        }
    }
    return best;
}

/** 箱の中に出す名前（id => 名前）。入りきらない名前は、名前空間を省く。同じ字になる箱は、省く前の名前の終わりの方を、それも同じなら、ほかの箱と見分けられる所を出す */
export function nodeLabels(nodes) {
    const labels = new Map();
    const settle = (rest, text, done) => {
        const same = new Map();
        for (const node of rest) same.set(text(node.name), [...(same.get(text(node.name)) ?? []), node]);
        return rest.filter(({ id, name }) => {
            const label = text(name);
            if (done(same.get(label))) labels.set(id, label);
            return !labels.has(id);
        });
    };
    const long = settle(nodes, short, (group) => group.length === 1);
    const left = settle(long, tail, (group) => group.every(({ name }) => name === group[0].name));
    const names = [...new Set(nodes.map(({ name }) => name))];
    const own = (name) => name.split('\\').pop();
    const found = new Map();
    for (const name of new Set(left.map((node) => node.name))) {
        const others = names.filter((other) => other !== name);
        const used = new Set([...labels.values(), ...found.values()]);
        // クラスより後ろだけで見分けられなければ、名前空間も使う
        const inner = distinct(own(name), others.map(own), used);
        const whole = inner.count > 0 && own(name) !== name ? distinct(name, others, used) : inner;
        const label = (whole.count < inner.count ? whole : inner).label ?? tail(name);
        found.set(name, label);
    }
    left.forEach(({ id, name }) => labels.set(id, found.get(name)));
    return labels;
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

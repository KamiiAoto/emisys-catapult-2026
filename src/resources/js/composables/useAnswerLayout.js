// 回答ページの付箋の置き場所（#234）。どこに置いたか・どれを束ねたか・まだ並べていない付箋を持ち、端末に残す。
//
//   spots … 1 枚ずつ置いた付箋の位置（質問の ID → x・y・z）
//   groups … 重ねた束（id・name・ids・x・y・z）。ids は上から見える順。フォルダに入れた付箋も、戻せるように残しておく
//   pad … 数が多いときに、まだ並べていない付箋の ID
//
// お客様が動かすまでは、番号の順に並べる（位置を持たない）。一度でも動かしたら、置いた所に留める。
// 画面の幅が変わって置いた位置に収まらないときだけ、番号の順に並べて見せる。置いた位置は消さないので、幅が戻れば元どおりになる
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { deviceStore } from '../utils/deviceStore';
import { hasAnswer, isDead } from './useAnswerBoard';

const store = deviceStore('answer-place-');

// これより多いと、はじめは DEAL 枚だけ並べて、残りは束にする
const MANY = 12;
const DEAL = 6;

const number = (value) => (Number.isFinite(value) ? value : 0);
const spotFrom = (value) => ({ x: Math.max(0, number(value.x)), y: Math.max(0, number(value.y)), z: number(value.z) });

export function useAnswerLayout(notes, wall) {
    const width = ref(0);
    const rem = ref(16);
    const spots = reactive({});
    const groups = ref([]);
    const pad = ref([]);
    const arranged = ref(false);
    const arrangedWidth = ref(0);

    // 付箋の大きさ。文字を大きくする設定に合わせるため、rem から決める。tape は束の名前、strip は束の中で見えている部分の高さ
    const size = computed(() => {
        const unit = rem.value;
        const wide = 13.5 * unit;
        const pair = Math.floor((width.value - 14) / 2);
        const isWide = width.value >= wide * 2 + 22;
        return {
            w: isWide ? wide : pair >= 10 * unit ? pair : width.value,
            h: (isWide ? 14 : 13.25) * unit,
            gap: isWide ? 22 : 14,
            tape: 2.75 * unit,
            strip: 2.875 * unit,
        };
    });
    const columns = computed(() => Math.max(1, Math.floor((width.value + size.value.gap) / (size.value.w + size.value.gap))));

    const padNotes = computed(() => wall.value.filter((n) => pad.value.includes(n.id)));

    // ボードに置く物。付箋 1 枚か、束。名前の無い束の残りが 1 枚だけなら、ただの付箋に見せる
    const items = computed(() => {
        const rest = new Map(wall.value.filter((n) => !pad.value.includes(n.id)).map((n) => [n.id, n]));
        const list = [];
        for (const group of groups.value) {
            const members = group.ids.filter((id) => rest.has(id)).map((id) => rest.get(id));
            members.forEach((n) => rest.delete(n.id));
            if (members.length) {
                const isGroup = members.length > 1 || group.name !== '';
                list.push({ key: isGroup ? `group:${group.id}` : `note:${members[0].id}`, isGroup, group, notes: members, spot: group });
            }
        }
        for (const note of rest.values()) {
            list.push({ key: `note:${note.id}`, isGroup: false, group: null, notes: [note], spot: spots[note.id] });
        }
        const rank = new Map(notes.value.map((n, index) => [n.id, index]));
        const first = (item) => Math.min(...item.notes.map((n) => rank.get(n.id)));
        return list.sort((a, b) => first(a) - first(b));
    });

    const heightOf = (item) => (item.isGroup ? size.value.tape + (item.notes.length - 1) * size.value.strip : 0) + size.value.h;

    // 番号の順に、いちばん短い列へ並べる
    function flow() {
        const bottoms = Array(columns.value).fill(0);
        return new Map(items.value.map((item) => {
            const top = Math.min(...bottoms);
            const column = bottoms.indexOf(top);
            bottoms[column] += heightOf(item) + size.value.gap;
            return [item.key, { x: column * (size.value.w + size.value.gap), y: top, z: 1 }];
        }));
    }

    const isPlaced = computed(() => arranged.value
        && size.value.w === arrangedWidth.value
        && items.value.every((item) => item.spot && item.spot.x + size.value.w <= width.value));
    const places = computed(() => (isPlaced.value ? new Map(items.value.map((item) => [item.key, item.spot])) : flow()));
    const height = computed(() => Math.max(0, ...items.value.map((item) => places.value.get(item.key).y + heightOf(item))));

    const topZ = () => Math.max(0, ...items.value.map((item) => item.spot?.z ?? 0)) + 1;

    // ほかの物と重ならない、いちばん上の空き
    function free() {
        const { w, h, gap } = size.value;
        const taken = items.value.filter((item) => item.spot);
        for (let cell = 0; ; cell++) {
            const x = (cell % columns.value) * (w + gap);
            const y = Math.floor(cell / columns.value) * (h + gap);
            const hit = taken.some((item) => Math.abs(item.spot.x - x) < w - 12 && item.spot.y < y + h - 12 && y < item.spot.y + heightOf(item) - 12);
            if (!hit) {
                return { x, y, z: topZ() };
            }
        }
    }

    // 動かした後に出てきた付箋（新しい質問など）は、空いている所へ置く
    function settle() {
        if (!arranged.value || size.value.w !== arrangedWidth.value) {
            return;
        }
        for (const item of items.value.filter((i) => !i.spot)) {
            spots[item.notes[0].id] = free();
        }
    }

    // 今見えている並びを、置いた位置にする。動かす前に必ず呼ぶ
    function freeze() {
        const now = items.value.map((item) => [item, places.value.get(item.key)]);
        for (const [item, { x, y, z }] of now) {
            if (item.group) {
                Object.assign(item.group, { x, y, z });
            } else {
                spots[item.notes[0].id] = { x, y, z };
            }
        }
        // 今は見えていない物（フォルダの中）も、戻したときに画面からはみ出さないようにする
        [...groups.value, ...Object.values(spots)].forEach((spot) => {
            spot.x = within(spot.x, spot.y).x;
        });
        arranged.value = true;
        arrangedWidth.value = size.value.w;
    }

    function save() {
        for (const note of notes.value.filter((n) => !n.sent)) {
            const group = groups.value.find((g) => g.ids.includes(note.id));
            store.write(note.id, {
                until: note.expiresAt,
                pad: pad.value.includes(note.id),
                width: arrangedWidth.value,
                spot: arranged.value && !group ? spots[note.id] : undefined,
                group: group && { ...group, ids: undefined, at: group.ids.indexOf(note.id) },
            });
        }
    }

    // 束・まだ並べていない付箋から取り外す
    function detach(id) {
        pad.value = pad.value.filter((other) => other !== id);
        groups.value.forEach((group) => {
            group.ids = group.ids.filter((other) => other !== id);
        });
        groups.value = groups.value.filter((group) => group.ids.length);
    }

    const within = (x, y) => ({
        x: Math.round(Math.min(Math.max(0, x), Math.max(0, width.value - size.value.w))),
        y: Math.round(Math.max(0, y)),
    });
    const itemOf = (key) => items.value.find((item) => item.key === key);

    // 付箋（note:ID）か束（group:ID）を動かす。束の中の付箋なら、束から外して置く
    function moveTo(key, x, y) {
        freeze();
        const spot = { ...within(x, y), z: topZ() };
        const item = itemOf(key);
        if (item) {
            Object.assign(item.spot, spot);
        } else {
            const id = Number(key.slice('note:'.length));
            detach(id);
            spots[id] = spot;
        }
        save();
    }

    // 付箋か束を、ほかの付箋か束に重ねる
    function join(key, onto) {
        freeze();
        const target = itemOf(onto);
        const source = itemOf(key);
        const ids = source ? [...(source.group?.ids ?? [source.notes[0].id])] : [Number(key.slice('note:'.length))];
        const name = source?.group?.name ?? '';
        const id = target.notes[0].id;
        const z = topZ();
        ids.forEach(detach);
        const group = target.group ?? { id: `${Date.now()}-${id}`, name: '', ids: [id], x: spots[id].x, y: spots[id].y };
        if (!target.group) {
            groups.value.push(group);
        }
        const kept = groups.value.find((g) => g.id === group.id);
        kept.ids.push(...ids);
        kept.z = z;
        // 名前の無い付箋・束に、名前のある束を重ねたら、名前を引き継ぐ
        kept.name ||= name;
        save();
        return `group:${kept.id}`;
    }

    function rename(id, name) {
        const group = groups.value.find((g) => g.id === id);
        if (group) {
            group.name = name;
            save();
        }
    }

    function deal(ids = padNotes.value.slice(0, DEAL).map((n) => n.id)) {
        pad.value = pad.value.filter((id) => !ids.includes(id));
        settle();
        save();
    }

    // フォルダから戻した付箋が、後から置いた物の真上に重なって隠すときは、空いている所へ置き直す
    function putBack(id) {
        const item = itemOf(`note:${id}`);
        if (!isPlaced.value || !item?.spot) {
            return;
        }
        const { w, h } = size.value;
        const buried = items.value.some((other) => other !== item
            && Math.abs(other.spot.x - item.spot.x) < w / 2 && Math.abs(other.spot.y - item.spot.y) < h / 2);
        if (buried) {
            detach(id);
            delete spots[id];
            settle();
            save();
        }
    }

    // 新しく来た質問を入れる。前に開いたときの置き場所が端末に残っていれば、そこへ戻す
    const known = new Set();
    function adopt(list) {
        const saved = list.map((note) => [note, store.read(note.id)]);
        const members = saved.filter(([, entry]) => entry.group?.id).sort((a, b) => a[1].group.at - b[1].group.at);
        for (const [note, { group }] of members) {
            const id = String(group.id);
            const found = groups.value.find((g) => g.id === id);
            if (found) {
                found.ids.push(note.id);
            } else {
                groups.value.push({ id, name: String(group.name ?? '').slice(0, 20), ids: [note.id], ...spotFrom(group) });
            }
        }
        for (const [note, entry] of saved) {
            if (entry.spot) {
                spots[note.id] = spotFrom(entry.spot);
            }
            if (entry.spot || entry.group?.id) {
                arranged.value = true;
                arrangedWidth.value = number(entry.width);
            }
            // 答えを書いた付箋は、隠さない
            if (entry.pad === true && !hasAnswer(note)) {
                pad.value.push(note.id);
            }
        }
        const fresh = saved.filter(([note, entry]) => !entry.until && !hasAnswer(note) && !isDead(note)).map(([note]) => note.id);
        if (pad.value.length) {
            pad.value.push(...fresh);
        } else if (fresh.length > MANY) {
            pad.value = fresh.slice(DEAL);
        }
    }

    // 位置は、画面に出す前に決める。並べた物が無くなったら、残りから次を並べる
    watch([wall, size], () => {
        const list = notes.value.filter((n) => !known.has(n.id));
        list.forEach((n) => known.add(n.id));
        adopt(list);
        if (!items.value.length && padNotes.value.length) {
            deal();
        }
        settle();
    });

    // 送った付箋の置き場所は、もう使わない
    watch(() => notes.value.filter((n) => n.sent).map((n) => n.id), (ids) => ids.forEach(store.remove));

    onMounted(() => store.sweep());

    function resize(element) {
        width.value = element.clientWidth;
        rem.value = parseFloat(getComputedStyle(document.documentElement).fontSize);
    }

    return { size, items, places, height, padNotes, resize, moveTo, join, rename, deal, putBack };
}

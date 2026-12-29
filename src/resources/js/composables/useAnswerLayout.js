// 回答ページの付箋の置き場所（#234）。どこに置いたか・どれを束ねたか・まだ並べていない付箋を持ち、端末に残す。
//
//   groups … 重ねた束（id・name・ids）。ids は上から見える順。フォルダに入れた付箋も、戻せるように残しておく
//   pad … 数が多いときに、まだ並べていない付箋の ID
//   layouts … 置いた位置（spots。note:ID・group:ID → x・y・z）。動かしたときのボードの幅（width）ごとに持つ
//
// お客様が動かすまでは、番号の順に並べる（位置を持たない）。一度でも動かしたら、置いた所に留める。
// 初めての幅では、ほかの幅の並びのうち収まる物を見せ、無ければ番号の順に並べる。そこで動かしたら、その幅の並びを別に作る
import { computed, onMounted, ref, watch } from 'vue';
import { deviceStore } from '../utils/deviceStore';
import { hasAnswer, isDead } from './useAnswerBoard';

const store = deviceStore('answer-place-');

// これより多いと、はじめは DEAL 枚だけ並べて、残りは束にする
const MANY = 12;
const DEAL = 6;
// 位置を覚えておく、画面の幅の数
const MAX_LAYOUTS = 4;
// 幅の違いがこれまでなら、同じ画面とみなす（スクロールバーが出たり消えたりすると、幅が 15px ほど変わる）
const SAME_WIDTH_PX = 24;

const number = (value) => (Number.isFinite(value) ? value : 0);
const spotFrom = (value) => ({ x: Math.max(0, number(value.x)), y: Math.max(0, number(value.y)), z: number(value.z) });

export function useAnswerLayout(notes, wall) {
    const width = ref(0);
    const rem = ref(16);
    const groups = ref([]);
    const pad = ref([]);
    const layouts = ref([]);

    // 付箋の大きさ。文字を大きくする設定に合わせるため、rem から決める。tape は束の名前、strip は束の中で見えている部分の高さ。
    // level は、キーで移るときに同じ段とみなす、高さの違い（傾きのずれより大きく、束の名前とすぐ下の付箋の間より小さくする）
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
            level: 2.5 * unit,
        };
    });
    const columns = computed(() => Math.max(1, Math.floor((width.value + size.value.gap) / (size.value.w + size.value.gap))));

    // 答えられなくなった質問は、まだ見せていないので、束からそのまま除く
    const padNotes = computed(() => wall.value.filter((n) => pad.value.includes(n.id) && !isDead(n)));

    // ボードに置く物。付箋 1 枚か、束。名前の無い束の残りが 1 枚だけなら、ただの付箋に見せる
    const items = computed(() => {
        const rest = new Map(wall.value.filter((n) => !pad.value.includes(n.id)).map((n) => [n.id, n]));
        const list = [];
        for (const group of groups.value) {
            const members = group.ids.filter((id) => rest.has(id)).map((id) => rest.get(id));
            members.forEach((n) => rest.delete(n.id));
            if (members.length) {
                const isGroup = members.length > 1 || group.name !== '';
                list.push({ key: isGroup ? `group:${group.id}` : `note:${members[0].id}`, place: `group:${group.id}`, isGroup, group, notes: members });
            }
        }
        for (const note of rest.values()) {
            list.push({ key: `note:${note.id}`, place: `note:${note.id}`, isGroup: false, group: null, notes: [note] });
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

    // 今の幅で動かした並び。無ければ、ほかの幅の並びのうち、今の幅に収まって、幅がいちばん近い物。それも無ければ、番号の順に並べる
    const widthGap = (item) => Math.abs(item.width - width.value);
    const isSameWidth = (item) => widthGap(item) <= SAME_WIDTH_PX;
    const layout = computed(() => layouts.value
        .filter((item) => item.w === size.value.w
            && (isSameWidth(item) || items.value.every(({ place }) => !item.spots[place] || item.spots[place].x + item.w <= width.value)))
        .sort((a, b) => widthGap(a) - widthGap(b))[0]);
    const spotOf = (item) => layout.value?.spots[item.place];
    const places = computed(() => {
        const flowed = flow();
        return new Map(items.value.map((item) => {
            const spot = spotOf(item);
            // 同じ画面とみなした分だけ幅が狭いときも、右へはみ出さないようにする
            return [item.key, spot ? { ...spot, x: within(spot.x, spot.y).x } : flowed.get(item.key)];
        }));
    });
    const height = computed(() => Math.max(0, ...items.value.map((item) => places.value.get(item.key).y + heightOf(item))));

    const topZ = () => Math.max(0, ...items.value.map((item) => spotOf(item)?.z ?? 0)) + 1;

    // 2 つの物が重なっている広さ
    function overlap(a, b) {
        const [p, q] = [spotOf(a), spotOf(b)];
        const across = size.value.w - Math.abs(p.x - q.x);
        const down = Math.min(p.y + heightOf(a), q.y + heightOf(b)) - Math.max(p.y, q.y);
        return Math.max(0, across) * Math.max(0, down);
    }

    // item を、ほかの物と重ならない、いちばん上の空きに置く
    function placeFree(item) {
        const { w, gap, h } = size.value;
        const others = items.value.filter((other) => other !== item && spotOf(other));
        const z = topZ();
        for (let cell = 0; ; cell++) {
            const x = (cell % columns.value) * (w + gap);
            const y = Math.floor(cell / columns.value) * (h + gap);
            const hit = others.some((other) => {
                const spot = spotOf(other);
                return Math.abs(spot.x - x) < w - 12 && spot.y < y + heightOf(item) - 12 && y < spot.y + heightOf(other) - 12;
            });
            if (!hit) {
                layout.value.spots[item.place] = { x, y, z };
                return;
            }
        }
    }

    // 動かした後に出てきた付箋（新しい質問など）は、空いている所へ置く
    function settle() {
        if (layout.value) {
            items.value.filter((item) => !spotOf(item)).forEach(placeFree);
        }
    }

    // 今見えている並びを、今の幅の並びにする。動かす前に必ず呼ぶ。ほかの幅の並びを見せていたら、写しを作って、元の並びは変えない
    function freeze() {
        const now = items.value.map((item) => [item.place, { ...places.value.get(item.key) }]);
        let current = layout.value;
        if (!current || !isSameWidth(current)) {
            const spots = Object.fromEntries(Object.entries(current?.spots ?? {}).map(([place, spot]) => [place, { ...spot }]));
            layouts.value = [...layouts.value, { w: size.value.w, width: width.value, spots }].slice(-MAX_LAYOUTS);
            current = layouts.value.at(-1);
        }
        current.width = width.value;
        Object.assign(current.spots, Object.fromEntries(now));
        // 今は見えていない物（フォルダの中）も、戻したときに画面からはみ出さないようにする
        Object.values(current.spots).forEach((spot) => {
            spot.x = within(spot.x, spot.y).x;
        });
    }

    const spotsOf = (place) => Object.fromEntries(layouts.value
        .filter(({ spots }) => spots[place])
        .map(({ w, width: board, spots }) => [`${w}/${board}`, spots[place]]));

    function save() {
        for (const note of notes.value.filter((n) => !n.sent)) {
            const group = groups.value.find((g) => g.ids.includes(note.id));
            store.write(note.id, {
                until: note.expiresAt,
                pad: pad.value.includes(note.id),
                spots: spotsOf(`note:${note.id}`),
                group: group && { id: group.id, name: group.name, at: group.ids.indexOf(note.id), spots: spotsOf(`group:${group.id}`) },
            });
        }
    }

    // 端末に残した位置を、その幅の並びに戻す
    function restoreSpots(place, saved) {
        for (const [key, spot] of Object.entries(saved ?? {})) {
            const [w, board] = key.split('/').map(Number);
            if (!w || !board || !spot) {
                continue;
            }
            let found = layouts.value.find((l) => l.w === w && l.width === board);
            if (!found) {
                layouts.value.push({ w, width: board, spots: {} });
                found = layouts.value.at(-1);
            }
            found.spots[place] = spotFrom(spot);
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

    // ボードからはみ出さない位置。付箋の幅は小数になることがあるので、切り捨てる（切り上げると、右端で収まらなくなる）
    function within(x, y) {
        return {
            x: Math.floor(Math.min(Math.max(0, x), Math.max(0, width.value - size.value.w))),
            y: Math.floor(Math.max(0, y)),
        };
    }
    const itemOf = (key) => items.value.find((item) => item.key === key);

    // 付箋（note:ID）か束（group:ID）を動かす。束の中の付箋なら、束から外して置く
    function moveTo(key, x, y) {
        freeze();
        const spot = { ...within(x, y), z: topZ() };
        const item = itemOf(key);
        if (!item) {
            detach(Number(key.slice('note:'.length)));
        }
        layout.value.spots[item?.place ?? key] = spot;
        save();
    }

    // 付箋か束を、ほかの付箋か束に重ねる
    function join(key, onto) {
        freeze();
        const target = itemOf(onto);
        const source = itemOf(key);
        const ids = source ? [...(source.group?.ids ?? [source.notes[0].id])] : [Number(key.slice('note:'.length))];
        const name = source?.group?.name ?? '';
        const z = topZ();
        ids.forEach(detach);
        let group = target.group;
        if (!group) {
            const { id } = target.notes[0];
            groups.value.push({ id: `${Date.now()}-${id}`, name: '', ids: [id] });
            group = groups.value.at(-1);
            // 束は、重ねた相手のあった所に置く。ほかの幅の並びでも同じ
            for (const { spots } of layouts.value) {
                if (spots[target.place]) {
                    spots[`group:${group.id}`] = { ...spots[target.place] };
                }
            }
        }
        group.ids.push(...ids);
        // 名前の無い付箋・束に、名前のある束を重ねたら、名前を引き継ぐ
        group.name ||= name;
        layout.value.spots[`group:${group.id}`].z = z;
        save();
        return `group:${group.id}`;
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

    // フォルダから戻した付箋を、いちばん上に出す。後から置いた物とほとんど重なるときは、空いている所へ置き直す
    function putBack(id) {
        const item = itemOf(`note:${id}`) ?? items.value.find((i) => i.notes.some((n) => n.id === id));
        if (!layout.value || !item) {
            return;
        }
        settle();
        freeze();
        const { w, h } = size.value;
        if (item.notes.length === 1 && items.value.some((other) => other !== item && overlap(item, other) > w * h / 2)) {
            placeFree(item);
        } else {
            spotOf(item).z = topZ();
        }
        save();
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
                groups.value.push({ id, name: String(group.name ?? '').slice(0, 20), ids: [note.id] });
                restoreSpots(`group:${id}`, group.spots);
            }
        }
        for (const [note, entry] of saved) {
            restoreSpots(`note:${note.id}`, entry.spots);
            // 答えを書いた付箋は、隠さない
            if (entry.pad === true && !hasAnswer(note)) {
                pad.value.push(note.id);
            }
        }
        // 初めて見せる質問。答えを書いた付箋は隠さないが、数には入れる（答えた後に開き直しても、残りの束が急に広がらない）
        const fresh = saved.filter(([note, entry]) => !entry.until && !isDead(note)).map(([note]) => note);
        const rest = pad.value.length ? fresh : fresh.length > MANY ? fresh.slice(DEAL) : [];
        pad.value.push(...rest.filter((note) => !hasAnswer(note)).map((note) => note.id));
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

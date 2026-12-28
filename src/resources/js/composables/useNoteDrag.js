// 付箋をつかんで運ぶ操作（#234）。マウスは動かしたとき、指は長押しでつかむ（すぐにつかむと、画面のスクロールとぶつかる）。
//
// 画面の側は、つかめる物に data-grab（note:ID・group:ID・pad）、ボードに置いてある物に data-item（同じ値）、
// フォルダに data-drop="folder"、ボードに data-drop="wall" を付ける。
// 運んでいるあいだは、つかんだ物の写しを指の下に出す。離したら onDrop({ key, to, onto, left, top }) を呼ぶ
//   to … folder・wall・''（置けない所）。onto … 重ねた相手の data-item（無ければ空）。left・top … 写しの左上（画面の中の位置）
import { nextTick, onMounted, onUnmounted, ref } from 'vue';

const HOLD_MS = 400;
// これより動いたら、マウスはつかむ。指は、長押しの前ならスクロールとみなしてやめる
const START_PX = 8;
// 離した所がこれより近ければ、動かさずに押しただけとみなす
const STILL_PX = 16;
const EDGE_PX = 60;
const SCROLL_PX = 9;

export function useNoteDrag(rootEl, onDrop) {
    // 画面に映す分：つかんでいる物と、今の置き先
    const dragging = ref('');
    const over = ref('');

    let grab = null;
    // つかんで運んだ後の、離したときの click は、付箋を押したことにしない
    let swallow = false;

    // つかむ物の、今の要素。束の名前が変わると作り直されるので、つかむ直前に探す
    function locate(key) {
        const handle = rootEl.value.querySelector(`[data-grab="${key}"]`);
        const item = handle?.closest('[data-item]');
        return { home: item?.dataset.item ?? '', el: item?.dataset.item === key ? item : handle };
    }

    async function lift() {
        const mine = grab;
        if (mine.lifting) {
            return;
        }
        mine.lifting = true;
        // 書いている途中の束の名前を、束が変わる前に決める（指でつかんだときは、欄から勝手には離れない）
        if (document.activeElement?.matches('input')) {
            document.activeElement.blur();
        }
        await nextTick();
        if (grab !== mine) {
            return;
        }
        Object.assign(grab, locate(grab.key));
        if (!grab.el) {
            release();
            return;
        }
        const box = grab.el.getBoundingClientRect();
        const ghost = grab.el.cloneNode(true);
        ghost.classList.add('ghost');
        ghost.inert = true;
        ghost.setAttribute('aria-hidden', 'true');
        // 元の置き場所（left・top）と重なりの順も写るので消す。残すと、写しが指から離れた所に出る
        Object.assign(ghost.style, { left: '', top: '', zIndex: '', width: `${grab.el.offsetWidth}px` });
        [ghost, ...ghost.querySelectorAll('[style]')].forEach((el) => {
            el.style.viewTransitionName = 'none';
        });
        rootEl.value.append(ghost);
        const inside = (value, max) => Math.min(Math.max(0, value), max);
        Object.assign(grab, {
            ghost,
            dx: inside(grab.x0 - box.left, grab.el.offsetWidth),
            dy: inside(grab.y0 - box.top, grab.el.offsetHeight),
        });
        dragging.value = grab.key;
        follow();
        grab.frame = requestAnimationFrame(scroll);
    }

    function follow() {
        const { ghost, x, y, dx, dy, key, home } = grab;
        ghost.style.translate = `${x - dx}px ${y - dy}px`;
        const under = document.elementsFromPoint(x, y);
        grab.to = under.map((el) => el.closest('[data-drop]')?.dataset.drop).find(Boolean) ?? '';
        const items = under.map((el) => el.closest('[data-item]')?.dataset.item).filter(Boolean);
        // 自分がいた束の上へ戻したとき（取り外さない）と、まだ並べていない付箋の上で離したときは、何もしない
        grab.back = grab.to === 'wall' && (items[0] === 'pad' || (home !== key && items[0] === home));
        grab.onto = grab.to === 'wall' && !grab.back ? items.find((item) => ![key, home, 'pad'].includes(item)) ?? '' : '';
        over.value = grab.to === 'folder' ? 'folder' : grab.onto;
    }

    // 画面の上か下の端まで運ぶと、続きが見えるように動かす。
    // ホイールなどで画面が動いたときも、指の下にある物は変わるので、毎回調べ直す
    function scroll() {
        follow();
        if (grab.to !== 'folder') {
            const by = grab.y < EDGE_PX ? -SCROLL_PX : grab.y > innerHeight - EDGE_PX ? SCROLL_PX : 0;
            if (by) {
                window.scrollBy({ top: by, behavior: 'instant' });
            }
        }
        grab.frame = requestAnimationFrame(scroll);
    }

    function release() {
        const last = grab;
        clearTimeout(last?.timer);
        cancelAnimationFrame(last?.frame);
        last?.ghost?.remove();
        grab = null;
        dragging.value = '';
        over.value = '';
        return last;
    }

    function cancel() {
        swallow = Boolean(release()?.ghost);
    }

    function onPointerdown(event) {
        swallow = false;
        if (grab || event.button || !event.isPrimary || event.target.closest('input')) {
            return;
        }
        const handle = event.target.closest('[data-grab]');
        if (!handle || !rootEl.value.contains(handle)) {
            return;
        }
        grab = {
            key: handle.dataset.grab,
            id: event.pointerId,
            touch: event.pointerType === 'touch',
            x0: event.clientX,
            y0: event.clientY,
            scroll0: window.scrollY,
            x: event.clientX,
            y: event.clientY,
        };
        if (grab.touch) {
            grab.timer = setTimeout(lift, HOLD_MS);
        }
    }

    // 運んだ距離。指を止めたまま画面を動かした分も数える
    const distance = ({ x, y, x0, y0, scroll0 }) => Math.hypot(x - x0, y - y0 + window.scrollY - scroll0);

    function onPointermove(event) {
        if (event.pointerId !== grab?.id) {
            return;
        }
        Object.assign(grab, { x: event.clientX, y: event.clientY });
        if (grab.ghost) {
            follow();
        } else if (distance(grab) > START_PX) {
            if (grab.touch) {
                release();
            } else {
                lift();
            }
        }
    }

    function onPointerup(event) {
        if (event.pointerId !== grab?.id) {
            return;
        }
        if (grab.ghost) {
            follow();
        }
        const last = release();
        if (!last.ghost || distance(last) < STILL_PX) {
            return;
        }
        swallow = true;
        if (last.to && !last.back) {
            onDrop({ key: last.key, to: last.to, onto: last.onto, left: last.x - last.dx, top: last.y - last.dy });
        }
    }

    function onPointercancel(event) {
        if (event.pointerId === grab?.id) {
            cancel();
        }
    }

    function onClick(event) {
        if (swallow && event.detail) {
            event.preventDefault();
            event.stopPropagation();
        }
        swallow = false;
    }

    // 指で運んでいるあいだは、画面をスクロールさせない・長押しのメニューを出さない
    function onTouchmove(event) {
        if (grab?.ghost) {
            event.preventDefault();
        }
    }
    function onContextmenu(event) {
        if (grab?.touch) {
            event.preventDefault();
        }
    }

    function onKeydown(event) {
        if (event.key === 'Escape' && grab?.ghost) {
            event.preventDefault();
            event.stopPropagation();
            cancel();
        }
    }

    const listeners = [
        ['pointerdown', onPointerdown],
        ['pointermove', onPointermove],
        ['pointerup', onPointerup],
        ['pointercancel', onPointercancel],
        ['click', onClick, true],
        ['touchmove', onTouchmove, { passive: false }],
        ['contextmenu', onContextmenu],
        ['keydown', onKeydown, true],
    ];
    onMounted(() => {
        listeners.forEach((args) => document.addEventListener(...args));
        window.addEventListener('blur', cancel);
    });
    onUnmounted(() => {
        release();
        listeners.forEach((args) => document.removeEventListener(...args));
        window.removeEventListener('blur', cancel);
    });

    return { dragging, over };
}

// 戻る・進むで来た画面を、前に見ていた位置（top）まで動かす。router.js の scrollBehavior が使う。
// 一覧や詳細は、API の返事が来てから下へ伸びる。すぐには届かないので、届くまで（長くても LIMIT_MS）毎フレーム動かし直す。
// 前より短くなっていたとき（修正済みにして、絞り込みから外れたなど）は、いちばん下で止まる。
// 待っている間に人が操作したとき・ほかの画面へ移ったとき（isCurrent が false）は、そこでやめる
const LIMIT_MS = 3000;
const USER_EVENTS = ['wheel', 'touchstart', 'pointerdown', 'keydown'];

export async function restoreScroll(top, isCurrent) {
    let touched = false;
    const onUser = () => {
        touched = true;
    };
    USER_EVENTS.forEach((type) => window.addEventListener(type, onUser, { passive: true }));
    const until = performance.now() + LIMIT_MS;
    try {
        while (!touched && isCurrent() && performance.now() < until) {
            window.scrollTo(0, top);
            // 画面の倍率によっては 1px に満たない差が残る
            if (window.scrollY >= top - 1) {
                return;
            }
            await new Promise((resolve) => requestAnimationFrame(resolve));
        }
    } finally {
        USER_EVENTS.forEach((type) => window.removeEventListener(type, onUser));
    }
}

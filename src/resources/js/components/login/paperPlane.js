// ログイン画面の紙飛行機の動き（CodeScene.vue から使う）。
// - 移動中（busy）：付箋の所から飛び立ち、ログインのボタンの右上で、ページが切り替わるまで旋回する
// - 失敗（failed）：ボタンの右上で旋回してから落ちる
// 時刻ごとの位置・向き・大きさを先に計算して、Web Animations API で動かす。通った跡は点で残し、数秒で消す。

const PI = Math.PI;
const LAP = 1.9; // 1 周の秒数
const DOT_GAP = 12; // 点の間隔（px）
// 失敗：待つ秒数、旋回する回数、落ちる秒数
const FAIL_DELAY = 0.5;
const FAIL_TURNS = 1.5;
const FALL = 0.95;

/** 旋回する輪。寝かせた輪を、遠近をつけて見た形。角度は 0＝右の端、PI/2＝手前、PI＝左の端、-PI/2＝奥 */
function makeRing({ x, y, radius, size, tilt }) {
    const at = (angle) => {
        const near = 2.7 / (2.7 - Math.sin(angle)); // 手前ほど大きい
        const dx = radius * Math.cos(angle) * near;
        const dy = radius * 0.4 * Math.sin(angle) * near;
        return {
            x: x + dx * Math.cos(tilt) - dy * Math.sin(tilt),
            y: y + dx * Math.sin(tilt) + dy * Math.cos(tilt),
            size: size * near,
            // 手前や奥を向くときは、機体が短く見える
            length: Math.max(0.5, Math.hypot(Math.sin(angle), 0.4 * Math.cos(angle))),
        };
    };
    return {
        at,
        laps: (from, turns) => {
            const count = Math.round(60 * turns);
            return Array.from({ length: count + 1 }, (_, i) => at(from + (i / 60) * 2 * PI));
        },
        /** その角度での、進む向きと速さ（px/秒） */
        heading: (angle) => {
            const a = at(angle - 0.01);
            const b = at(angle + 0.01);
            const distance = Math.hypot(b.x - a.x, b.y - a.y);
            return {
                x: (b.x - a.x) / distance,
                y: (b.y - a.y) / distance,
                speed: ((distance / 0.02) * 2 * PI) / LAP,
            };
        },
    };
}

/** SVG の path の上を進む位置の列。ease は、時間の割合（0〜1）と道の長さから、進んだ割合を返す */
function alongRoad(road, d, ease, sizeFrom, sizeTo) {
    road.setAttribute('d', d);
    const total = road.getTotalLength();
    return Array.from({ length: 61 }, (_, i) => {
        const done = ease(i / 60, total);
        const { x, y } = road.getPointAtLength(done * total);
        return { x, y, size: sizeFrom + (sizeTo - sizeFrom) * done, length: 1 };
    });
}

/** 位置の列に、向き（angle）と傾き（flip）を足す。左へ飛ぶときは上下を返し、返す途中は薄く見せる */
function withPose(points, isLoop = false) {
    const last = points.length - 1;
    let previous = 0;
    return points.map((point, i) => {
        const next = points[isLoop ? (i + 1) % last : Math.min(i + 1, last)];
        const before = points[isLoop ? (i - 1 + last) % last : Math.max(i - 1, 0)];
        let angle = Math.atan2(next.y - before.y, next.x - before.x);
        if (i) {
            // -PI と PI の境目で、1 回転してしまわないように
            angle += Math.round((previous - angle) / (2 * PI)) * 2 * PI;
        }
        previous = angle;
        const right = Math.cos(angle);
        const flip = (right < 0 ? -1 : 1) * Math.max(0.35, Math.min(1, Math.abs(right) * 1.9));
        return { ...point, angle, flip };
    });
}

function toTransform({ x, y, angle, size, length, flip }) {
    return `translate(${x.toFixed(1)}px, ${y.toFixed(1)}px) rotate(${angle.toFixed(3)}rad) scale(${(size * length).toFixed(3)}, ${(size * flip).toFixed(3)})`;
}

const move = (...points) => `M${points.map((n) => n.toFixed(1)).join(' ')}`;
const curve = (...points) => `C${points.map((n) => n.toFixed(1)).join(' ')}`;
const smooth = (...points) => `S${points.map((n) => n.toFixed(1)).join(' ')}`;

/** 今、紙飛行機がいる所（出ていなければ null）。失敗の後にもう一度押したとき、そこから飛び立つため */
export function whereIsPlane(layer, startedAt) {
    const style = getComputedStyle(layer.querySelector('[data-plane]'));
    if (style.visibility === 'hidden' || style.transform === 'none') {
        return null;
    }
    const { a, b, e, f } = new DOMMatrix(style.transform);
    const flying = performance.now() - startedAt < (FAIL_DELAY + FAIL_TURNS * LAP + FALL) * 1000;
    return { x: e, y: f, angle: Math.atan2(b, a), flying };
}

/**
 * 紙飛行機を飛ばす。戻り値を呼ぶと、動きを止めて消す。
 *
 * @param {object} options
 * @param {HTMLElement} options.layer 点と紙飛行機を描く所（画面全体に重なる）
 * @param {HTMLElement} options.code コードの面
 * @param {HTMLElement} options.note 付箋（飛び立つ所）
 * @param {HTMLElement} options.goal ログインのボタン
 * @param {HTMLElement|null} options.alert 失敗の知らせ（あれば、その上で旋回する）
 * @param {boolean} options.failed 失敗か（false なら移動中）
 * @param {object|null} options.takeoff 失敗の後にもう一度押したときの、飛び立つ所（whereIsPlane の値）
 * @param {boolean} options.stacked コードが上、ログインが下に並ぶか（スマホの縦向き）
 * @param {boolean} options.compact 小さく旋回するか（画面の幅が狭く、アプリ名と重なるとき）
 * @param {boolean} options.still 動かさないか（動きを減らす設定。失敗の最後の形だけを出す）
 * @param {number} options.elapsed 動き始めてからのミリ秒（画面の大きさが変わって作り直すとき、続きから動かす）
 */
export function flyPaperPlane({ layer, code, note, goal, alert, failed, takeoff, stacked, compact, still, elapsed }) {
    const svg = layer.querySelector('svg');
    const plane = layer.querySelector('[data-plane]');
    const make = (name) => svg.appendChild(document.createElementNS('http://www.w3.org/2000/svg', name));
    const road = make('path');
    road.setAttribute('fill', 'none');
    const animations = [];

    const origin = layer.getBoundingClientRect();
    const boxOf = (element) => {
        const box = element.getBoundingClientRect();
        return {
            left: box.left - origin.left,
            top: box.top - origin.top,
            right: box.right - origin.left,
            bottom: box.bottom - origin.top,
        };
    };
    const button = boxOf(goal);
    const top = alert ? boxOf(alert).top : button.top;
    const width = code.offsetWidth;
    const height = code.offsetHeight;

    const radius = compact ? 40 : 64;
    const size = compact ? 0.46 : 0.56;
    const ring = makeRing({
        x: Math.min(button.right - radius * 0.75, origin.width - radius - (compact ? 26 : 36)),
        y: top - (compact ? 44 : 66),
        radius,
        size,
        tilt: stacked ? -0.17 : 0.27,
    });

    const run = (points, delay, seconds, options = {}) => {
        animations.push(plane.animate(
            points.map((point) => ({ transform: toTransform(point), visibility: 'visible' })),
            { delay: delay * 1000, duration: seconds * 1000, ...options },
        ));
    };

    // 紙飛行機が通ったら出て、数秒で消える点。isLoop では、次に通るまでに薄れる
    const leaveDots = (points, delay, seconds, isLoop = false) => {
        const last = points.length - 1;
        let rest = 0;
        for (let i = 0; i < last; i++) {
            const from = points[i];
            const to = points[i + 1];
            const distance = Math.hypot(to.x - from.x, to.y - from.y);
            for (; rest < distance; rest += DOT_GAP) {
                const part = rest / distance;
                const dot = make('circle');
                dot.setAttribute('cx', (from.x + (to.x - from.x) * part).toFixed(1));
                dot.setAttribute('cy', (from.y + (to.y - from.y) * part).toFixed(1));
                dot.setAttribute('r', (1.7 * Math.min(1.5, Math.max(0.55, from.size / size))).toFixed(2));
                const passedAt = (delay + ((i + part) / last) * seconds) * 1000;
                animations.push(isLoop
                    ? dot.animate(
                        [{ opacity: 1 }, { opacity: 1, offset: 0.25 }, { opacity: 0.12 }],
                        { delay: passedAt, duration: seconds * 1000, iterations: Infinity },
                    )
                    : dot.animate(
                        [{ opacity: 0 }, { opacity: 1, offset: 0.04 }, { opacity: 1, offset: 0.5 }, { opacity: 0 }],
                        { delay: passedAt, duration: 3200 },
                    ));
            }
            rest -= distance;
        }
    };

    const fail = () => {
        // ボタンの下に落ちる所が無ければ、知らせの上に落とす
        const onAlert = stacked || origin.height - button.bottom < 90;
        const exit = onAlert ? PI : 0;
        const start = ring.at(exit);
        const heading = ring.heading(exit);
        const ground = onAlert ? [(button.left + button.right) / 2, top - 25] : [button.right - 34, origin.height - 27];
        const turns = FAIL_TURNS;
        const circling = turns * LAP;
        const falling = FALL;

        const circle = withPose(ring.laps(exit - turns * 2 * PI, turns));
        const leave = [start.x + heading.x * 70, onAlert ? start.y + heading.y * 70 : button.bottom];
        const into = onAlert
            ? [ground[0] + 4, ground[1] - 95]
            : [start.x + 6, button.bottom + (origin.height - button.bottom) * 0.45];
        const side = Math.sign(circle.at(-1).flip);
        const fall = withPose(alongRoad(
            road,
            move(start.x, start.y) + curve(...leave, ...into, ...ground),
            (t, total) => {
                const first = Math.min(0.8, (heading.speed * falling) / total);
                return first * t + (1 - first) * t * t;
            },
            size,
            size * 1.2,
        )).map((point, i) => ({ ...point, flip: side * (0.35 + 0.65 * Math.min(1, i / 25)) }));
        const end = fall.at(-1);

        // 動き終わった後（と、動かさないとき）の形
        plane.style.visibility = 'visible';
        plane.style.transform = toTransform(end);
        if (still) {
            return;
        }
        const delay = FAIL_DELAY;
        run(circle, delay, circling);
        run(fall, delay + circling, falling);
        // 刺さって揺れる
        run(Array.from({ length: 25 }, (_, i) => ({
            ...end,
            angle: end.angle + Math.sin((i / 24) * 4 * PI) * 0.24 * (1 - i / 24),
        })), delay + circling + falling, 0.7);
        animations.push(plane.animate(
            [{ opacity: 0 }, { opacity: 1 }],
            { duration: 300, delay: delay * 1000, fill: 'backwards' },
        ));
        leaveDots(circle, delay, circling);
        leaveDots(fall, delay + circling, falling);
    };

    const go = () => {
        let entry = -PI / 2;
        if (takeoff && !stacked) {
            entry = PI;
        } else if (!takeoff && stacked) {
            entry = 0;
        }
        const end = ring.at(entry);
        const heading = ring.heading(entry);
        const before = (distance) => [end.x - heading.x * distance, end.y - heading.y * distance];
        const delay = takeoff ? 0 : 0.42; // 付箋が折られるのを待つ
        let seconds = 2.1;

        let d;
        if (takeoff) {
            // 飛んでいる途中なら今の向きのまま、落ちた後なら上へ飛び立つ
            const x = Math.min(takeoff.x, origin.width - 20);
            const y = Math.min(takeoff.y, origin.height - 27);
            const leave = takeoff.flying
                ? [x + Math.cos(takeoff.angle) * 60, y + Math.sin(takeoff.angle) * 60]
                : [x, y - 95];
            d = move(x, y) + curve(...leave, ...before(compact ? 60 : 120), end.x, end.y);
            road.setAttribute('d', d);
            seconds = Math.min(1.3, Math.max(0.5, (road.getTotalLength() / heading.speed) * 1.2));
        } else {
            // 折られて縮んでいく途中でも変わらないように、transform の入らない offset で測る
            const x = note.offsetLeft + note.offsetWidth * 0.45;
            const y = note.offsetParent.offsetTop + note.offsetTop + note.offsetHeight * 0.45;
            d = stacked
                ? move(x, y)
                    + curve(x - width * 0.1, y + height * 0.3, width * 0.1, height * 0.95, width * 0.12, height * 0.55)
                    + smooth(width * 0.8, height * 0.02, width * 0.9, height * 0.5)
                    + smooth(...before(90), end.x, end.y)
                : move(x, y)
                    + curve(x + width * 0.2, y + height * 0.2, width * 0.62, height * 0.93, width * 0.4, height * 0.86)
                    + smooth(width * 0.1, height * 0.42, width * 0.42, height * 0.3)
                    + smooth(...before(230), end.x, end.y);
        }
        // 着くときの速さを、旋回の速さに合わせる
        const flight = withPose(alongRoad(
            road,
            d,
            (t, total) => (t ** 3 - 2 * t ** 2 + t) * 0.5
                + (3 * t ** 2 - 2 * t ** 3)
                + ((t ** 3 - t ** 2) * heading.speed * seconds) / total,
            takeoff ? size * 1.2 : (stacked ? 0.8 : 1),
            end.size,
        ));
        const circle = withPose(ring.laps(entry, 1), true);
        run(flight, delay, seconds);
        run(circle, delay + seconds, LAP, { iterations: Infinity });
        leaveDots(flight, delay, seconds);
        leaveDots(circle, delay + seconds, LAP, true);
    };

    if (failed) {
        fail();
    } else if (!still) {
        go();
    }
    road.remove();
    if (elapsed) {
        animations.forEach((animation) => {
            animation.currentTime = elapsed;
        });
    }

    return () => {
        animations.forEach((animation) => animation.cancel());
        svg.replaceChildren();
        plane.removeAttribute('style');
    };
}

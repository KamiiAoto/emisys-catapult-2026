// 回答待ちの画面を開いている間にお客様の回答が届いたら、その場で画面に出す（仮置き詳細 F4・質問詳細 F5）。
// path の API を 5 秒ごと（interval で変えられる）に読み、isWaiting(返事の data) が false なら（もう待っていなければ）reload を呼ぶ。path が空の間は確かめない。
// - 画面が隠れている間（ほかのタブを見ているときなど）は止める。戻ってきたら、すぐに 1 回確かめる
// - 前の回が終わってから次の回までを数えるので、返事が遅くても重ならない
// - 読んだ返事は画面に入れない。入れるのは reload の返事だけにして、理由の保存などの返事と前後しても、前の値に戻さない
// - 確かめられなかったとき（通信の失敗など）は、知らせずに次の回に任せる
// 例：useAnswerCheck(() => (question.value?.status === 'sent' ? `/api/questions/${id}` : ''), (now) => now.status === 'sent', reload);
import { onScopeDispose, ref, toValue, watch } from 'vue';
import { api } from '../api/client';

const INTERVAL_MS = 5000;

export function useAnswerCheck(path, isWaiting, reload, interval = INTERVAL_MS) {
    const visible = ref(!document.hidden);
    const updateVisible = () => {
        visible.value = !document.hidden;
    };
    let timer = null;
    // 止めた後に、前の回の続きが読み直しや次の回を始めないための番号
    let round = 0;

    async function check(mine) {
        try {
            const res = await api.get(toValue(path));
            if (mine === round && !isWaiting(res.data)) {
                await reload();
            }
        } catch {
            // 次の回で確かめる
        }
        if (mine === round) {
            timer = setTimeout(check, interval, mine);
        }
    }

    watch([() => toValue(path), visible], ([url, shown], [prevUrl, wasShown] = []) => {
        clearTimeout(timer);
        const mine = ++round;
        if (url && shown) {
            const cameBack = url === prevUrl && wasShown === false;
            timer = setTimeout(check, cameBack ? 0 : interval, mine);
        }
    }, { immediate: true });

    document.addEventListener('visibilitychange', updateVisible);
    onScopeDispose(() => {
        clearTimeout(timer);
        round++;
        document.removeEventListener('visibilitychange', updateVisible);
    });
}

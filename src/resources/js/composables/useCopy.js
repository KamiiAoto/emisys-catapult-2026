// 文字をクリップボードにコピーし、結果を出すための状態を持つ。
// state：''（まだ）／'done'（コピーした。3 秒で '' に戻る）／'failed'（コピーできなかった。もう一度押すまで残る）
// 'done' を戻すのは、出したままだと、後で別の物をコピーしても、まだ入っているように見えるため。
// copy の 2 つ目に、true か false を返す Promise を渡すと、それを待ち、false なら 'done' にしない（コピーした物が古かったときなど）
// 例：const { state, copy } = useCopy();   <button @click="copy('KARI(Q-011): ')">
import { onScopeDispose, ref } from 'vue';

const DONE_MS = 3000;

export function useCopy() {
    const state = ref('');
    let timer;
    let round = 0;

    // 結果を消す。コピーを待っている途中なら、後で届いた結果も出さない
    function reset() {
        clearTimeout(timer);
        round += 1;
        state.value = '';
    }

    async function copy(text, check = true) {
        reset();
        const mine = round;
        let ok = true;
        try {
            await navigator.clipboard.writeText(text);
        } catch {
            // 断られたとき。https でも localhost でもない所では、navigator.clipboard が無い
            ok = false;
        }
        const checked = await check;
        if (mine !== round || (ok && !checked)) {
            return;
        }
        state.value = ok ? 'done' : 'failed';
        if (ok) {
            timer = setTimeout(reset, DONE_MS);
        }
    }

    onScopeDispose(reset);
    return { state, copy, reset };
}

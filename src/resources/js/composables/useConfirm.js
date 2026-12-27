// 「取り下げますか？」などの確認を、アプリの中の窓で出す（ブラウザの window.confirm の代わり）。
// 窓は components/ui/ConfirmDialog.vue。App.vue に 1 つだけ置いてあるので、使う側はこの関数を呼ぶだけでよい。
// 押したボタンの返事を待ち、進めてよければ true、やめるときは false を返す（Esc・窓の外を押す・ほかの画面へ移るときも false）。
// 例：
//   const ok = await confirmDialog({ title: 'この質問を取り下げますか？', text: 'お客様は回答できなくなります。', ok: '取り下げる', danger: true });
//   if (!ok) {
//       return;
//   }
// window.confirm と違い、窓が出ている間も、届いた返事や読み直しは画面に入る。
// 窓を出す前に見ていた物（下書きの版・質問の状態など）を、窓の返事の後の物と比べ、変わっていたら進めないこと
import { shallowRef } from 'vue';

// いま出している窓の中身（出していなければ null）。ConfirmDialog.vue が読む
export const currentConfirm = shallowRef(null);

export function confirmDialog({ title, text = '', ok, cancel = 'キャンセル', danger = false }) {
    // 前の窓が残っていたら、やめたことにする（窓は 1 つずつ）
    currentConfirm.value?.answer(false);
    return new Promise((resolve) => {
        currentConfirm.value = {
            title,
            text,
            ok,
            cancel,
            danger,
            answer(value) {
                currentConfirm.value = null;
                resolve(value);
            },
        };
    });
}

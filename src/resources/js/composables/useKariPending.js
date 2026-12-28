// 仮置きごとの「処理中」の印（仮置き詳細 F4 #17 で使う）。
// 仮置き詳細の部品（KariDetail・QuestionDraftEditor）は、別の仮置きへ移ると作り直す（pages/KariPage.vue の key）。
// 印を部品の中に持つと、A → B → A と戻ったとき、まだ終わっていない頼みがあっても印が外れ、同じ頼みをもう一度送れてしまう
// （PR #73 のレビュー 1）。そこで印は部品の外に、仮置きの id ごとに持つ。
// - 印には「頼みを出した部品」を入れる（終わったら null）。頼みを出した部品が消えた後も、終わったときにその部品が外す
// - 戻った部品は、ほかの部品が出した頼みが終わったら、画面を読み直す（KariDetail の watch）
import { reactive } from 'vue';

// generating：AI で作る（7-1）／reasonSaving：理由の保存（6-3）／statusSaving：状態の変更（6-4）
// draftSaving：下書きの保存（7-2・7-3）／sending：お客様に送る（7-4）
export const KARI_PENDING_KINDS = ['generating', 'reasonSaving', 'statusSaving', 'draftSaving', 'sending'];

const byKari = reactive({});

// その仮置きの印（どの部品からも同じ物）。値は、頼みを出した部品の印（owner）か null
export function useKariPending(kariId) {
    // URL の "01" と、仮置きの id の 1 を同じ印にする（PR #73 のレビュー）
    const key = String(Number(kariId));
    if (!byKari[key]) {
        byKari[key] = Object.fromEntries(KARI_PENDING_KINDS.map((kind) => [kind, null]));
    }
    return byKari[key];
}

// 頼みを1つ、印を付けて流す。終わったら（失敗しても）印を外す。
// 質問を送っている・下書きを保存している間にページを閉じる・開き直すと、失敗しても知らせられない（保存だけが済んで、追加されないこともある）。
// その間だけ、ブラウザの確かめ（「このサイトを離れますか？」）を出す
export async function withKariPending(pending, kind, owner, run) {
    const warn = (event) => event.preventDefault();
    if (['draftSaving', 'sending'].includes(kind)) {
        window.addEventListener('beforeunload', warn);
    }
    pending[kind] = owner;
    try {
        return await run();
    } finally {
        pending[kind] = null;
        window.removeEventListener('beforeunload', warn);
    }
}

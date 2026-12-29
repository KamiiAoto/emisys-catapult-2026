// 頼みの途中でほかの画面へ移った後に、その頼みが失敗したことを知らせる（元の画面はもう無いので、失敗の文を出す所が無い）。
// 出すのは components/ui/NoticeList.vue。開発者の画面の枠（layouts/AppLayout.vue）に 1 つだけ置いてある。閉じるまで残る。
// 例：
//   showNotice('kari-1', { userId: 1, title: '予約の時間は 30 分刻み', text: '回答ページに追加できませんでした。', to: { name: 'karis.show', params: { kari: 1 } }, link: '仮置きを開く' });
import { ref, watch } from 'vue';
import { me } from '../api/auth';

export const notices = ref([]);

// 同じ key の知らせがあれば、新しい方に置き換える。userId は、頼みを出した人。ログアウトした後に届いた失敗は出さない（次にログインした人に見えてしまうため）
export function showNotice(key, { userId, title, text, to, link }) {
    if (me.value?.id !== userId) {
        return;
    }
    closeNotice(key);
    notices.value.push({ key, title, text, to, link });
}

export function closeNotice(key) {
    notices.value = notices.value.filter((notice) => notice.key !== key);
}

// ログアウトしたとき・ほかの人がログインしたときは消す
watch(() => me.value?.id, () => {
    notices.value = [];
}, { flush: 'sync' });

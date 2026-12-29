// GET の結果を画面に出すための部品。URL が変わったら取り直す。URL が空のあいだは呼ばない。
//
// 使い方（<script setup> の中）：
//   const { data, error, loading, reload, startPut } = useApiGet(() => `/api/karis/${route.params.kari}`);
//   // data.value に返ってきた JSON（{ data: ... }）、失敗したら error.value に ApiError
//   // 画面が自分で頼んだ API の返事を data に入れるときは、下の startPut を使う
//   // 2 つ目の引数 { isOlder } は、startPut の返事と読み込みの返事のどちらが新しいかを、返事の中身で比べるとき（下の startPut）
//   // headers は、いつも付けて送るヘッダー（回答ページの X-Answer-Token）
//
// URL の「?」より前が変わったとき（別のプロジェクトや仮置きを開いたとき）は、新しい結果が返るまで data を null にする。
// 前の物が画面に残ったまま、それを操作できてしまわないように（PR #71・#73〜#75 のレビュー）。
// 「?」の後ろ（絞り込みの条件）だけが変わったときと、reload（同じ URL の読み直し）では、読み直す間も今の data を残す（PR #68 のレビュー）。
import { ref, toValue, watch } from 'vue';
import { api } from '../api/client';

export function useApiGet(path, { isOlder, headers } = {}) {
    const data = ref(null);
    const error = ref(null);
    const loading = ref(false);
    // URL がすぐに変わったとき、前の URL の結果で上書きしないための番号
    let latest = 0;
    // 頼んだ順の番号（読み込みと、画面が自分で頼んだ物＝startPut の両方に付ける）と、
    // 画面が自分で頼んで data に入れた返事のうち、いちばん後に頼んだ物の番号
    let started = 0;
    let putOrder = 0;
    // 画面が入れた返事が届いたときに、もう始まっていた読み込みの番号の最大（startPut）
    let putSeen = 0;

    async function load() {
        const mine = ++latest;
        const order = ++started;
        const url = toValue(path);
        error.value = null;
        if (!url) {
            data.value = null;
            loading.value = false;
            return;
        }
        loading.value = true;
        try {
            const res = await api.get(url, headers);
            // 読み込みを始めた後に画面が頼んで入れた返事があれば、この返事は使わない（下の startPut）
            if (mine === latest && order > putOrder && !(order <= putSeen && isOlder?.(res, data.value))) {
                data.value = res;
            }
        } catch (e) {
            if (mine === latest && order > putOrder) {
                error.value = e;
            }
        } finally {
            if (mine === latest) {
                loading.value = false;
            }
        }
    }

    // 画面が自分で頼んだ API の返事（6-3・6-4 など。data と同じ形の物）を data に入れるとき。頼む前に呼び、返事が来たら、返した関数に渡す：
    //   const put = startPut();
    //   const res = await api.patch(...);
    //   put(res);
    // 頼むより前に始まっていた読み込み（reload など）の返事は、後から届いても data に入れない。入れると、画面が入れた返事
    // （保存した後の値）を、保存の前に読んだ値に戻してしまう（PR #154 のレビュー）。頼んだ後に始まった読み込みの返事は、今までどおり入れる。
    // 画面が入れる返事は、届いたときにいつも入れる（今までと同じ）
    //
    // 頼んだ後、返事が届く前に始まった読み込みは、サーバが頼みの前に処理したか後に処理したかが、届いた順では分からない。
    // isOlder（返事, 今の data）を渡した画面では、その読み込みの返事が後から届いたときに、isOlder が真なら入れない（#173）。
    // 返事が届いた後に始まった読み込みの返事は、いつも入れる（今までと同じ）。isOlder を渡さない画面は、今までと同じ
    function startPut() {
        const order = ++started;
        return (res) => {
            putOrder = Math.max(putOrder, order);
            putSeen = Math.max(putSeen, started);
            data.value = res;
        };
    }

    // URL の「?」より前（どの物の URL か）
    function target(url) {
        return url ? url.split('?')[0] : '';
    }

    watch(() => toValue(path), (url, previous) => {
        if (target(url) !== target(previous)) {
            data.value = null;
        }
        load();
    }, { immediate: true });

    return { data, error, loading, reload: load, startPut };
}

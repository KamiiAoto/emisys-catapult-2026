// GET の結果を画面に出すための部品。URL が変わったら取り直す。URL が空のあいだは呼ばない。
//
// 使い方（<script setup> の中）：
//   const { data, error, loading, reload } = useApiGet(() => `/api/karis/${route.params.kari}`);
//   // data.value に返ってきた JSON（{ data: ... }）、失敗したら error.value に ApiError
//
// URL の「?」より前が変わったとき（別のプロジェクトや仮置きを開いたとき）は、新しい結果が返るまで data を null にする。
// 前の物が画面に残ったまま、それを操作できてしまわないように（PR #71・#73〜#75 のレビュー）。
// 「?」の後ろ（絞り込みの条件）だけが変わったときと、reload（同じ URL の読み直し）では、読み直す間も今の data を残す（PR #68 のレビュー）。
import { ref, toValue, watch } from 'vue';
import { api } from '../api/client';

export function useApiGet(path) {
    const data = ref(null);
    const error = ref(null);
    const loading = ref(false);
    // URL がすぐに変わったとき、前の URL の結果で上書きしないための番号
    let latest = 0;

    async function load() {
        const mine = ++latest;
        const url = toValue(path);
        error.value = null;
        if (!url) {
            data.value = null;
            loading.value = false;
            return;
        }
        loading.value = true;
        try {
            const res = await api.get(url);
            if (mine === latest) {
                data.value = res;
            }
        } catch (e) {
            if (mine === latest) {
                error.value = e;
            }
        } finally {
            if (mine === latest) {
                loading.value = false;
            }
        }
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

    return { data, error, loading, reload: load };
}

// GET の結果を画面に出すための部品。URL が変わったら取り直す。URL が空のあいだは呼ばない。
//
// 使い方（<script setup> の中）：
//   const { data, error, loading, reload } = useApiGet(() => `/api/karis/${route.params.kari}`);
//   // data.value に返ってきた JSON（{ data: ... }）、失敗したら error.value に ApiError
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

    watch(() => toValue(path), load, { immediate: true });

    return { data, error, loading, reload: load };
}

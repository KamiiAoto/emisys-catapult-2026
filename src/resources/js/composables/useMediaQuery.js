// 画面の幅などの条件（CSS のメディアクエリ）に当てはまるかを、変わるたびに受け取る。
// 例：const isWide = useMediaQuery('(min-width: 64rem)');   // Tailwind の lg と同じ
// matchMedia が無い環境（テストなど）では fallback を返す
import { onScopeDispose, ref } from 'vue';

export function useMediaQuery(query, fallback = true) {
    const media = window.matchMedia?.(query);
    const matches = ref(media ? media.matches : fallback);
    const update = (event) => {
        matches.value = event.matches;
    };
    media?.addEventListener('change', update);
    onScopeDispose(() => media?.removeEventListener('change', update));
    return matches;
}

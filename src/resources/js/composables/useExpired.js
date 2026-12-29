// 日時（ISO 8601）を過ぎたか。画面を開いたまま過ぎたときも分かるように、1 分ごとに確かめる。日時が無い間は false。
// 例：const expired = useExpired(() => question.value?.answer_url_expires_at);
import { onScopeDispose, ref, toValue, watch } from 'vue';
import { isOlderThanDays } from '../utils/datetime';

export function useExpired(at) {
    const expired = ref(false);
    const check = () => {
        expired.value = isOlderThanDays(toValue(at), 0);
    };
    watch(() => toValue(at), check, { immediate: true });
    const timer = setInterval(check, 60 * 1000);
    onScopeDispose(() => clearInterval(timer));
    return expired;
}

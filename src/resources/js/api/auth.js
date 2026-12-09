// ログイン中の人（GET /api/me・API 仕様 4-4）を、画面全体で1つだけ持つ。
// - router.js：開発者の画面を開く前に loadMe() を呼ぶ。401（ログインしていない）なら、ログイン画面へ戻す
// - AppLayout.vue：上の帯に名前を出す（me）
// - ログアウトしたら forgetMe() で忘れる（次に画面を開くときに、もう一度確かめる）
import { ref } from 'vue';
import { api } from './client';

// ログイン中の人（{ id, name, email, github_login }）。まだ分からないあいだは null
export const me = ref(null);

let pending = null;

// ログイン中の人を返す。もう分かっていれば API を呼ばない。
// ログインしていなければ ApiError（status 401）を投げる。
export async function loadMe() {
    if (me.value) {
        return me.value;
    }
    // 画面の移動が重なっても、API は1回だけ呼ぶ
    if (!pending) {
        pending = api
            .get('/api/me')
            .then((res) => {
                me.value = res.data;
                return me.value;
            })
            .finally(() => {
                pending = null;
            });
    }
    return pending;
}

export function forgetMe() {
    me.value = null;
}

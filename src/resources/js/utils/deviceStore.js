// 質問ごとの値を、この端末（localStorage）に期限つきで残す。値の until（質問の期限）が過ぎたら sweep() で消す。
// 端末に残せない設定のときは、write() が false を返すだけで、ほかは何も起きない
export function deviceStore(prefix) {
    function read(id) {
        try {
            return JSON.parse(localStorage.getItem(prefix + id)) ?? {};
        } catch {
            return {};
        }
    }

    function write(id, value) {
        try {
            localStorage.setItem(prefix + id, JSON.stringify(value));
            return true;
        } catch {
            return false;
        }
    }

    function remove(id) {
        try {
            localStorage.removeItem(prefix + id);
        } catch {
            // 残っていないので、消す物も無い
        }
    }

    function sweep() {
        try {
            Object.keys(localStorage)
                .filter((key) => key.startsWith(prefix))
                .map((key) => key.slice(prefix.length))
                .filter((id) => !(new Date(read(id).until) > new Date()))
                .forEach(remove);
        } catch {
            // 端末に残せない設定のとき
        }
    }

    return { read, write, remove, sweep };
}

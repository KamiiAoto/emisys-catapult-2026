// プロジェクトごとの「取込みを頼んでいる途中」の印（プロジェクトの詳細 F2 #15 で使う）。
// 印を画面の中に持つと、A → B → A と戻ったとき、まだ返事の来ていない頼みがあっても印が外れ、
// 「取り込む」をもう一度押せてしまう（PR #71 のレビュー・仮置き詳細の useKariPending と同じ理由）。
// そこで印は画面の外に、プロジェクトの id ごとに持つ。返事が来たら（失敗しても）、どの画面からでも外れる。
import { reactive } from 'vue';

const starting = reactive(new Set());

// そのプロジェクトの取込みを、今頼んでいる途中か
export function isImportStarting(projectId) {
    return starting.has(projectId);
}

// 頼みを1つ、印を付けて流す。終わったら（失敗しても）印を外す
export async function withImportStarting(projectId, run) {
    starting.add(projectId);
    try {
        return await run();
    } finally {
        starting.delete(projectId);
    }
}

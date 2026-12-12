// コードの取込みの決まり（F2 #15）。

// 取込みの結果（API 仕様 5-7）を見る間隔。仕様に「2 秒ごとに呼ぶ」とある
export const IMPORT_POLL_MS = 2000;

// 最後の取込みから、この日数がたったら「古い」と目立たせる（API 仕様 5-1 で「F2 で決める」とされた値）
export const IMPORT_STALE_DAYS = 7;

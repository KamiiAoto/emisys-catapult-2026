// コードの取込みの決まり（F2 #15）。

// 取込みの結果（API 仕様 5-7）を見る間隔。仕様に「2 秒ごとに呼ぶ」とある
export const IMPORT_POLL_MS = 2000;

// 結果（5-7）を読むのに、この回数続けて失敗したら、見るのをやめて知らせる。
// 1 回の失敗は通信の乱れのこともあるので、すぐにはやめない（PR #71 のレビュー）
export const IMPORT_POLL_MAX_FAILURES = 3;

// 最後の取込みから、この日数がたったら「古い」と目立たせる（API 仕様 5-1 で「F2 で決める」とされた値）
export const IMPORT_STALE_DAYS = 7;

// 取込みの結果に、はじめから出す警告の数。残りはボタンで出す（全部並べると、下の履歴とメンバーの欄まで遠くなる）
export const IMPORT_WARNING_LIMIT = 10;

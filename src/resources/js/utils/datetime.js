// 日時を画面に出す形にする。API の日時は ISO 8601・日本時間（API 仕様 1章）。
// 例：formatDateTime('2026-12-08T10:30:00+09:00') → '2026/12/08 10:30'
// 値が無い（null・空文字）ときは「—」を返す。読めない値は、そのまま返す。
const FORMAT = new Intl.DateTimeFormat('ja-JP', {
    timeZone: 'Asia/Tokyo',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
});

export function formatDateTime(value) {
    if (!value) {
        return '—';
    }
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? value : FORMAT.format(date);
}

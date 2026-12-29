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

// お客様に見せる期限。例：「1月7日 13:21」
const DEADLINE = new Intl.DateTimeFormat('ja-JP', {
    timeZone: 'Asia/Tokyo',
    month: 'long',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
});

export function formatDeadline(value) {
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? value : DEADLINE.format(date);
}

// 月と日だけを短く出す。例：formatMonthDay('2026-12-08T10:30:00+09:00') → '12/8'
const MONTH_DAY = new Intl.DateTimeFormat('ja-JP', { timeZone: 'Asia/Tokyo', month: 'numeric', day: 'numeric' });

export function formatMonthDay(value) {
    const date = new Date(value ?? '');
    return Number.isNaN(date.getTime()) ? '' : MONTH_DAY.format(date);
}

// value から今までに、days 日以上たったか。値が無い・読めないときは false
export function isOlderThanDays(value, days, now = new Date()) {
    if (!value) {
        return false;
    }
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return false;
    }
    return now.getTime() - date.getTime() >= days * 24 * 60 * 60 * 1000;
}

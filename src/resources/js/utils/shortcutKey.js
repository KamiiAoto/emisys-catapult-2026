// ショートカットキーの読み取り（回答ページの付箋のボード）。

const isTyping = (event) => event.target.closest('input, textarea') !== null;

// 押したキーを、半角の小文字でそろえて返す（Enter などの名前は、そのまま）。
// 日本語入力がオンだと全角の「２」「？」や Process、CapsLock だと大文字で届くので、そのときはキーの位置（code）から読む
export function shortcutKey(event) {
    const { key, code } = event;
    if (/^[!-~]$/.test(key)) {
        return key.toLowerCase();
    }
    if (key.length > 1 && !['Process', 'Unidentified', 'Dead'].includes(key)) {
        return key;
    }
    if (code === 'Slash' && event.shiftKey) {
        return '?';
    }
    return /^(?:Key|Digit|Numpad)([A-Z0-9])$/.exec(code)?.[1].toLowerCase() ?? '';
}

// 押したキーが向きのキーなら、矢印キーの名前（ArrowLeft など）で返す。違えば空文字。
// h・j・k・l は左・下・上・右（Vim と同じ）。文字を書く欄の中では、ふつうの文字なので向きにしない
const LETTERS = { h: 'ArrowLeft', j: 'ArrowDown', k: 'ArrowUp', l: 'ArrowRight' };

export function arrowKey(event) {
    if (event.isComposing || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) {
        return '';
    }
    const key = shortcutKey(event);
    if (key.startsWith('Arrow')) {
        return key;
    }
    return isTyping(event) ? '' : LETTERS[key] ?? '';
}

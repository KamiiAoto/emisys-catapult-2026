// 送った文字の前後から、サーバ（Laravel の TrimStrings）と同じ文字を取り除く。
// 画面で「欄がサーバの値から変わったか」を比べる所と、モック（api/mock.js）が保存する所で使う（PR #171 の Approve の限界 3）。
// JS の trim() で比べると、端にゼロ幅の空白などを足しただけの欄を「直した欄」とみなし、送ってしまう

// サーバが、送った文字の前後から取り除く文字（Laravel の TrimStrings が使う Str::trim。空白・改行・見えない文字・NUL の 65 文字）。
// U+0000〜U+10FFFF（サロゲートを除く）を 1 文字ずつ Str::trim に通して数えた：PHP 8.3.37・8.4.26（Laravel 13.46.0）と、チームの PHP 8.5.13（#149 のレビュー）で、どれも同じ 65 文字。
// 取り除く文字は、PHP（正規表現の \s）と Laravel（Str::INVISIBLE_CHARACTERS）の版で変わることがある。PHP か Laravel の版を上げたら、同じ数え方で数え直して、ここを確かめる。
// JS の trim() は、このうち NEL（U+0085）・ゼロ幅の空白（U+200B）・U+2800・U+3164・NUL などを取り除かないので、ここに書き出す
// 結合文字（U+034F・U+17B4・U+17B5）は、前の文字と組み合わせた 1 文字に読めないように、先頭に置く（ESLint の no-misleading-character-class）
const SERVER_TRIM_CHAR = /[\u034F\u17B4\u17B5\0\t-\r \u0085\u00A0\u00AD\u061C\u115F\u1160\u1680\u180E\u2000-\u200F\u2028\u2029\u202F\u205F-\u2065\u206A-\u206F\u2800\u3000\u3164\uFEFF\uFFA0\u{1D159}\u{1D173}-\u{1D17A}\u{E0020}]/u;

// 前と後ろから、上の文字だけを取り除く（間の文字はそのまま。絵文字などは 1 文字として数える）
export function serverTrim(value) {
    const chars = [...value];
    let start = 0;
    let end = chars.length;
    while (start < end && SERVER_TRIM_CHAR.test(chars[start])) {
        start += 1;
    }
    while (end > start && SERVER_TRIM_CHAR.test(chars[end - 1])) {
        end -= 1;
    }
    return chars.slice(start, end).join('');
}

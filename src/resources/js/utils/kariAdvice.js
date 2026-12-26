// 仮置きの警告を、状態と組み合わせて「何をすればよいか」の一言にする（API 仕様 2章の終わり「画面は、状態と組み合わせて出し分ける」）。
// 仮置き一覧（F3）と仮置き詳細（F4）で使う。
// 返す値：{ tone, text }（tone は StatusBadge と同じ色の名前）。当たるものが無いとき・仮置きがまだ無い（null）ときは null。
// 例：kariAdvice({ status: 'asked', warnings: ['marker_removed'] }) → { tone: 'red', text: '回答の前に目印が消えました。…' }

// 「要確認」の6つ。1つでも付いていたら、消えた・移った・変わったの判定より先に出す（PR #54 の突き合わせの順）
export const NEEDS_CHECK_WARNINGS = ['duplicate_code', 'no_snippet', 'invalid_format', 'unreadable_file', 'unsupported_file', 'removal_unclear'];

export function kariAdvice(kari) {
    if (!kari) {
        return null;
    }
    const warnings = kari.warnings ?? [];
    const has = (names) => names.some((name) => warnings.includes(name));
    if (has(NEEDS_CHECK_WARNINGS)) {
        return { tone: 'amber', text: 'コードを見て確かめてください。' };
    }
    // 回答の前に目印が消えると、直す場所が分からなくなる。強く出す
    if (['unasked', 'asked'].includes(kari.status) && has(['marker_removed', 'marker_only_removed'])) {
        return { tone: 'red', text: '回答の前に目印が消えました。直す場所が分からなくなるので、コードを見て目印を書き直してください。' };
    }
    // 回答の後でコードが変わったなら、もう直したのかもしれない
    if (kari.status === 'answered' && has(['marker_removed', 'snippet_changed'])) {
        return { tone: 'blue', text: 'コードを直した後かもしれません。直したなら「修正済み」にしてください。' };
    }
    return null;
}

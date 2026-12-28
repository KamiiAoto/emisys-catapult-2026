// 仮置きの警告を、状態と組み合わせて「何が起きたか（reason）」と「何をすればよいか（text）」にする（API 仕様 2章「仮置きの警告」）。
// 仮置き詳細（F4）は、バッジを並べずに reason と text を 1 つの案内で出す。仮置き一覧（F3）は、警告の言葉だけを出し、この案内は出さない。
// 返す値：{ tone, reason, text }（tone は StatusBadge と同じ色の名前）。することが無いとき・仮置きがまだ無い（null）ときは null。
// 例：kariAdvice({ status: 'asked', warnings: ['marker_removed'] }) → { tone: 'red', reason: '目印が消えています。', text: 'コードの同じ場所に…' }

// 「要確認」の6つ。1つでも付いていたら、消えた・移った・変わったの判定より先に出す（PR #54 の突き合わせの順）
const NEEDS_CHECK = {
    duplicate_code: '同じ番号の目印が 2 か所以上にあります。',
    no_snippet: '目印の下にコードがありません。',
    invalid_format: '目印の書き方が違います。',
    unreadable_file: '目印のあったファイルを読めませんでした。',
    unsupported_file: '読めない種類のファイルに目印があります。',
    removal_unclear: '目印が見つからず、元の場所も分かりませんでした。',
};
export const NEEDS_CHECK_WARNINGS = Object.keys(NEEDS_CHECK);

export function kariAdvice(kari) {
    const warnings = kari?.warnings ?? [];
    const has = (name) => warnings.includes(name);
    const reasons = NEEDS_CHECK_WARNINGS.filter(has);
    if (reasons.length) {
        return { tone: 'amber', reason: reasons.map((name) => NEEDS_CHECK[name]).join(''), text: 'コードを確認してください。' };
    }
    const removed = has('marker_removed') || has('marker_only_removed');
    // 回答の前に目印が消えると、直す場所が分からなくなる。強く出す
    if (['unasked', 'asked'].includes(kari?.status) && removed) {
        return { tone: 'red', reason: '目印が消えています。', text: 'コードの同じ場所に、目印を書き直してください。' };
    }
    // 回答を待っている間にコードが変わると、送った質問と合わなくなることがある
    if (kari?.status === 'asked' && has('snippet_changed')) {
        return { tone: 'amber', reason: 'コードが変わっています。', text: '質問の内容と合っているか、確認してください。' };
    }
    if (kari?.status === 'answered') {
        // 目印の下の行は変わっていないとき。直す所が無かった・前後に処理を足した・近くの別の行を直した、のどれもありうる（#220）
        if (has('marker_only_removed')) {
            return { tone: 'blue', reason: '目印は消えましたが、その下の行は前と同じです。', text: '対応が済んでいる場合は、「修正済みにする」を押してください。' };
        }
        // 回答の後でコードが変わったなら、もう直したのかもしれない
        if (removed || has('snippet_changed')) {
            return { tone: 'blue', reason: removed ? '目印が消えています。' : 'コードが変わっています。', text: 'もう直した場合は、「修正済みにする」を押してください。' };
        }
    }
    return null;
}

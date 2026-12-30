// 状態の値と、画面に出す言葉（API 仕様 2章「状態の一覧」）。
// tone は StatusBadge の色の名前。色だけで意味を伝えないように、いつも言葉と一緒に出す。
// 仕様の値が増えたり名前が変わったりしたら（警告の値は K3 #31 で確定）、ここだけを直す。

export const KARI_STATUS = {
    unasked: { label: '未質問', tone: 'gray' },
    asked: { label: '回答待ち', tone: 'blue' },
    answered: { label: '回答済み・未修正', tone: 'amber' },
    fixed: { label: '修正済み', tone: 'green' },
};

export const KARI_WARNING = {
    marker_removed: { label: '目印が消えた', tone: 'red' },
    marker_only_removed: { label: '目印だけ消えた', tone: 'red' },
    snippet_changed: { label: 'コードが変わった', tone: 'amber' },
    duplicate_code: { label: '目印の番号が重複', tone: 'amber' },
    no_snippet: { label: '目印の下にコードがない', tone: 'amber' },
    invalid_format: { label: '目印の書き方が違う', tone: 'amber' },
    unreadable_file: { label: 'ファイルを読めない', tone: 'amber' },
    unsupported_file: { label: '読めない種類のファイルに目印がある', tone: 'amber' },
    removal_unclear: { label: '目印の場所が分からない', tone: 'amber' },
};

export const QUESTION_STATUS = {
    draft: { label: '下書き', tone: 'gray' },
    sent: { label: '回答待ち', tone: 'blue' },
    // API の closed（終わった質問）は、回答が来たか・取り下げたかで言葉を分ける（下の questionStatus で決める）
    answered: { label: '回答済み', tone: 'green' },
    withdrawn: { label: '取り下げ', tone: 'gray' },
};

// お客様の回答ページの質問（useAnswers の stateOf）。サーバの状態ではなく、画面で書いている途中かどうかも入る
export const ANSWER_STATUS = {
    todo: { label: '未回答', tone: 'gray' },
    draft: { label: '未送信', tone: 'amber' },
    done: { label: '回答済み', tone: 'green' },
    answered: { label: '回答済み', tone: 'gray' },
    expired: { label: '期限切れ', tone: 'red' },
    closed: { label: '取り下げ', tone: 'gray' },
    link: { label: '送信できません', tone: 'red' },
};

// API の質問の状態を、QUESTION_STATUS の値にする。例：questionStatus('closed', true) → 'answered'
export function questionStatus(status, hasAnswer) {
    if (status !== 'closed') {
        return status;
    }
    return hasAnswer ? 'answered' : 'withdrawn';
}

// 取込みの状態は、仕様に「画面に出す言葉」が無いので、ここで決めた
export const IMPORT_STATUS = {
    processing: { label: '取り込み中', tone: 'blue' },
    succeeded: { label: '取り込み済み', tone: 'green' },
    failed: { label: '取り込み失敗', tone: 'red' },
};

// StatusBadge の kind で選ぶ
export const STATUS_KINDS = {
    kari: KARI_STATUS,
    warning: KARI_WARNING,
    question: QUESTION_STATUS,
    answer: ANSWER_STATUS,
    import: IMPORT_STATUS,
};

// 仮置きの履歴のきっかけ（API 仕様 2章の cause）。仮置き詳細（F4）の履歴に出す
export const KARI_HISTORY_CAUSE = {
    // 取込みで見つかった（→ 未質問）と、取込みで直ったと判定した（→ 修正済み。X2 #44）の両方に使う
    import: '取り込み',
    question_sent: '回答ページに追加した',
    question_withdrawn: '質問を取り下げた',
    answered: 'お客様が回答した',
    manual: '手動で変更した',
};

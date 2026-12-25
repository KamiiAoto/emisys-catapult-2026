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
    snippet_changed: { label: '中身が変わった', tone: 'amber' },
    duplicate_code: { label: '要確認（2 か所にある）', tone: 'amber' },
    no_snippet: { label: '要確認（目印の下にコードがない）', tone: 'amber' },
    invalid_format: { label: '要確認（書式が違う）', tone: 'amber' },
    unreadable_file: { label: '要確認（読み取り不能）', tone: 'amber' },
    removal_unclear: { label: '要確認（目印だけ消えたか判断できない）', tone: 'amber' },
    // 取込みの結果にだけ出る（仮置きは作らない）
    unsupported_file: { label: '目印を読めない種類のファイル', tone: 'amber' },
};

export const QUESTION_STATUS = {
    draft: { label: '下書き', tone: 'gray' },
    sent: { label: '回答待ち', tone: 'blue' },
    closed: { label: '終わり', tone: 'green' },
};

// 取込みの状態は、仕様に「画面に出す言葉」が無いので、ここで決めた
export const IMPORT_STATUS = {
    processing: { label: '取込み中', tone: 'blue' },
    succeeded: { label: '取込み済み', tone: 'green' },
    failed: { label: '取込み失敗', tone: 'red' },
};

// StatusBadge の kind で選ぶ
export const STATUS_KINDS = {
    kari: KARI_STATUS,
    warning: KARI_WARNING,
    question: QUESTION_STATUS,
    import: IMPORT_STATUS,
};

// 仮置きの履歴のきっかけ（API 仕様 2章の cause）。仮置き詳細（F4）の履歴の表に出す
export const KARI_HISTORY_CAUSE = {
    // 取込みで見つかった（→ 未質問）と、取込みで直ったと判定した（→ 修正済み。X2 #44）の両方に使う
    import: '取込み',
    question_sent: '質問を送った',
    question_withdrawn: '質問を取り下げた',
    answered: 'お客様が回答した',
    manual: '開発者が変えた',
};

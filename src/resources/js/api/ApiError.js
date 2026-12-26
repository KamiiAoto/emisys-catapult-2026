// API が失敗したときに投げるエラー。
// 画面は message の文字ではなく、status（410・503 は body.reason・body.ai_status）で場合を分ける（API 仕様 1章）。
// status の 0 は、通信できなかったとき（サーバの返事が無い）。
//
// message は、画面にそのまま出してよい文にする。サーバの文が日本語ならそれを使う。英語の決まった文（"Unauthenticated."・"Server Error" など）か、
// 文が無いときは、ここで決めた文にする
const MESSAGES = {
    0: '通信できませんでした。時間をおいて、もう一度お試しください。',
    401: 'ログインの期限が切れました。もう一度ログインしてください。',
};
const JAPANESE = /[ぁ-んァ-ヶ一-龠]/;

function messageFor(status, message) {
    if (JAPANESE.test(message)) {
        return message;
    }
    return MESSAGES[status] ?? `エラーが起きました（${status}）。時間をおいて、もう一度お試しください。`;
}

export class ApiError extends Error {
    constructor(status, body) {
        super(messageFor(status, body?.message));
        this.name = 'ApiError';
        this.status = status;
        // 返ってきた JSON。422 なら body.errors に、入力欄ごとのメッセージが入る
        this.body = body;
    }
}

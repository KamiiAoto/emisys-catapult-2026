// API が失敗したときに投げるエラー。
// 画面は message の文字ではなく、status（410・503 は body.reason・body.ai_status）で場合を分ける（API 仕様 1章）。
export class ApiError extends Error {
    constructor(status, body) {
        super(body?.message || `API でエラーが起きました（${status}）`);
        this.name = 'ApiError';
        this.status = status;
        // 返ってきた JSON。422 なら body.errors に、入力欄ごとのメッセージが入る
        this.body = body;
    }
}

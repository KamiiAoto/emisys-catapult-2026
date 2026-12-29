// API を呼ぶ部品。画面からは必ずこれを通す（fetch を画面に直接書かない）。
//
// モックと本物の切り替え：
// - ふだんは本物の API を呼ぶ（GitHub でログインして使う。準備は README の「はじめての準備」）。
// - src/.env に VITE_API_MOCK=true と書いて Vite（node コンテナ）を起動し直すと、開発中（npm run dev）だけ
//   モック（例の JSON＝resources/api-examples/）を返す。API がまだ無い画面を先に作るとき用。
// - 本番の build（npm run build）では、いつも本物を呼ぶ。
//
// 使い方：
//   import { api } from '../api/client';
//   const res = await api.get('/api/projects');        // res.data にプロジェクトの配列
//   await api.post('/api/projects', { name: '...' });   // 失敗したら ApiError を投げる
//   足したいヘッダーがあるときは、最後に渡す（回答ページの X-Answer-Token）
import { ApiError } from './ApiError';
import { mockRequest } from './mock';

export const isMock = import.meta.env.DEV && import.meta.env.VITE_API_MOCK === 'true';

function readCookie(name) {
    const hit = document.cookie.split('; ').find((row) => row.startsWith(`${name}=`));
    return hit ? decodeURIComponent(hit.slice(name.length + 1)) : '';
}

// 通信できなかったとき（fetch が失敗したとき）も ApiError にする。ブラウザの英語の文（"Failed to fetch"）を画面に出さないため
async function fetchOrThrow(path, options) {
    try {
        return await fetch(path, options);
    } catch {
        throw new ApiError(0);
    }
}

// ログインした後の API は、Sanctum のクッキーで本人を確かめる（API 仕様 4章）。
// POST などの前に1回、CSRF のクッキーを受け取っておく。
let csrfReady = false;
async function ensureCsrfCookie(force = false) {
    if (csrfReady && !force) {
        return;
    }
    await fetchOrThrow('/sanctum/csrf-cookie', { credentials: 'same-origin' });
    csrfReady = true;
}

function send(method, path, body, extraHeaders) {
    const headers = { ...extraHeaders, Accept: 'application/json' };
    if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
    }
    const xsrf = readCookie('XSRF-TOKEN');
    if (xsrf) {
        headers['X-XSRF-TOKEN'] = xsrf;
    }
    return fetchOrThrow(path, {
        method,
        headers,
        credentials: 'same-origin',
        body: body === undefined ? undefined : JSON.stringify(body),
    });
}

export async function request(method, path, body, headers) {
    if (isMock) {
        return mockRequest(method, path, body, headers);
    }
    if (method !== 'GET') {
        await ensureCsrfCookie();
    }
    let res = await send(method, path, body, headers);
    // 419＝CSRF のトークンが合わない・セッションが切れた。取り直して1回だけやり直す（API 仕様 1章）
    if (res.status === 419) {
        await ensureCsrfCookie(true);
        res = await send(method, path, body, headers);
    }
    const data = res.status === 204 ? null : await res.json().catch(() => undefined);
    if (!res.ok) {
        throw new ApiError(res.status, data ?? null);
    }
    // 成功の返事なのに中身を読めない＝返事の途中で通信が切れた。空のまま渡すと、画面が真っ白になる・英語のエラーが出る
    if (data === undefined) {
        throw new ApiError(0);
    }
    return data;
}

export const api = {
    get: (path, headers) => request('GET', path, undefined, headers),
    post: (path, body, headers) => request('POST', path, body, headers),
    patch: (path, body) => request('PATCH', path, body),
};

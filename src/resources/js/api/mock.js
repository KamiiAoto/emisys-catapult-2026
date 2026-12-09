// モック：本物の API の代わりに、例の JSON（resources/api-examples/）を返す。
// どの API にどの例を返すかは、API 仕様（docs/api.md）の「例のファイル」の表と同じにする。
// 例は、バックのテスト（assertMatchesApiExample）と同じファイルなので、モックの形は本物と同じになる。
import { ApiError } from './ApiError';

// 例の JSON は、モックで使うときに初めて読み込む（本番の画面には入らない）
const examples = import.meta.glob('../../api-examples/**/*.json', { import: 'default' });

// [メソッド, URL の形, 例の名前]。「:名前」の所は、どんな値でも合う。例の名前が null なら本文なし（204）
const routes = [
    ['GET', '/api/me', 'auth/me'],
    ['POST', '/api/logout', null],
    ['GET', '/api/projects', 'projects/index'],
    ['POST', '/api/projects', 'projects/show-not-imported'],
    ['GET', '/api/projects/:project', 'projects/show'],
    ['POST', '/api/projects/:project/members', 'members/store'],
    ['POST', '/api/projects/:project/imports', 'imports/store'],
    ['GET', '/api/projects/:project/imports', 'imports/index'],
    ['GET', '/api/imports/:import', 'imports/show'],
    ['GET', '/api/projects/:project/karis', 'karis/index'],
    ['GET', '/api/karis/:kari', 'karis/show'],
    ['PATCH', '/api/karis/:kari', 'karis/show'],
    ['PATCH', '/api/karis/:kari/status', 'karis/show'],
    ['POST', '/api/karis/:kari/questions/generate', 'questions/show-draft'],
    ['POST', '/api/karis/:kari/questions', 'questions/show-draft'],
    ['GET', '/api/questions/:question', 'questions/show'],
    ['PATCH', '/api/questions/:question', 'questions/show-draft'],
    ['POST', '/api/questions/:question/send', 'questions/send'],
    ['POST', '/api/questions/:question/close', 'questions/show-sent'],
    ['GET', '/api/answer/:token', 'answer/show'],
    ['POST', '/api/answer/:token', 'answer/store'],
].map(([method, pattern, example]) => ({
    method,
    regexp: new RegExp(`^${pattern.replace(/:[a-z]+/g, '[^/]+')}$`),
    example,
}));

// 読み込み中の表示を確かめられるように、少し待ってから返す
const DELAY_MS = 300;

export async function mockRequest(method, path) {
    const url = path.split('?')[0];
    const route = routes.find((r) => r.method === method && r.regexp.test(url));
    await new Promise((resolve) => setTimeout(resolve, DELAY_MS));

    if (!route) {
        throw new ApiError(404, { message: `モックに無い API です：${method} ${url}（api/mock.js に足してください）` });
    }
    if (route.example === null) {
        return null;
    }
    const load = examples[`../../api-examples/${route.example}.json`];
    if (!load) {
        throw new ApiError(404, { message: `例のファイルがありません：resources/api-examples/${route.example}.json` });
    }
    // 画面が中身を書き換えても、次に読むときは元の例に戻るように写しを返す
    return structuredClone(await load());
}

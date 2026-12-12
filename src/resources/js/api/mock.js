// モック：本物の API の代わりに、例の JSON（resources/api-examples/）を返す。
// どの API にどの例を返すかは、API 仕様（docs/api.md）の「例のファイル」の表と同じにする。
// 例は、バックのテスト（assertMatchesApiExample）と同じファイルなので、モックの形は本物と同じになる。
import { ApiError } from './ApiError';

// 例の JSON は、モックで使うときに初めて読み込む（本番の画面には入らない）
const examples = import.meta.glob('../../api-examples/**/*.json', { import: 'default' });

// 質問詳細（7-5）は、例の ID で出し分ける：/api/questions/2＝送った後・4＝送る前（下書き）・ほか＝回答の後
// （質問詳細の画面 F5 と、下書きを開く仮置き詳細の画面 F4 の両方で使う）
const QUESTION_EXAMPLES = { 2: 'questions/show-sent', 4: 'questions/show-draft' };

// [メソッド, URL の形, 例の名前, 返す前の書き換え]。「:名前」の所は、どんな値でも合う。
// 例の名前は、URL から決める関数 (url) => 名前 でもよい。例の名前が null なら本文なし（204）
// 返す前の書き換えは (json, url, { query, body, example, remember, recall }) => { ... }。例の写しを書き換える（例のファイルは変わらない）
// - query：URL の「?」の後ろ（?status=asked なら { status: 'asked' }）
// - body：画面が送った JSON（送るものが無ければ undefined）
// - example：ほかの例を読む関数（const index = await example('karis/index')）
// - remember(GET の URL, json)：画面で変えた中身を覚え、次からその GET には json を返す。recall(GET の URL)：覚えた中身（無ければ undefined）。
//   ページを読み直すと忘れる（例の形に戻る）
// 画面ごとに直す行が隣り合わないように（取り込むときにぶつからないように）、API 仕様の章ごとに注釈の行で区切っている。
const routes = [
    ['GET', '/api/me', 'auth/me'],
    ['POST', '/api/logout', null],
    ['GET', '/api/projects', 'projects/index'],
    ['POST', '/api/projects', 'projects/show-not-imported'],
    // プロジェクトは、例の ID で出し分ける：2＝まだ取り込んでいない（履歴も空）・ほか＝取り込んだ後
    ['GET', '/api/projects/:project', (url) => (url === '/api/projects/2' ? 'projects/show-not-imported' : 'projects/show')],
    ['POST', '/api/projects/:project/members', 'members/store'],
    ['POST', '/api/projects/:project/imports', 'imports/store'],
    ['GET', '/api/projects/:project/imports', 'imports/index', (json, url) => {
        if (url === '/api/projects/2/imports') {
            json.data = [];
        }
    }],
    // 取込みの結果は、どの ID でも「終わった」形で返す（取り込んだ直後の 4 も、次に見ると終わっている）
    ['GET', '/api/imports/:import', 'imports/show', (json, url) => {
        json.data.id = Number(url.split('/').pop());
    }],
    // 仮置きの一覧（6-1）
    // 絞り込み（status・warning・q）は、本物と同じように、例の 10 個から当てはまるものだけを返す（q は大文字と小文字を区別しない）
    ['GET', '/api/projects/:project/karis', 'karis/index', (json, url, { query }) => {
        const statuses = query.status ? query.status.split(',') : [];
        const words = (query.q ?? '').toLowerCase();
        json.data = json.data.filter((kari) => (statuses.length === 0 || statuses.includes(kari.status))
            && (query.warning !== '1' || kari.warnings.length > 0)
            && (kari.code.toLowerCase().includes(words) || kari.description.toLowerCase().includes(words)));
    }],
    // 仮置きの詳細と、質問を作る・直す・送る（6-2〜6-4・7-1〜7-4）
    ['GET', '/api/karis/:kari', 'karis/show'],
    ['PATCH', '/api/karis/:kari', 'karis/show'],
    ['PATCH', '/api/karis/:kari/status', 'karis/show'],
    ['POST', '/api/karis/:kari/questions/generate', 'questions/show-draft'],
    ['POST', '/api/karis/:kari/questions', 'questions/show-draft'],
    ['PATCH', '/api/questions/:question', 'questions/show-draft'],
    ['POST', '/api/questions/:question/send', 'questions/send'],
    // 質問の詳細と取り下げ（7-5・7-6）
    ['GET', '/api/questions/:question', (url) => QUESTION_EXAMPLES[url.split('/').pop()] ?? 'questions/show'],
    // 取り下げた質問は、送った後と同じ形で status が closed。仮置きは「未質問」に戻る（7-6）。
    // 取り下げた後は、その質問を開き直しても取り下げ済みのまま（ページを読み直すと戻る）
    ['POST', '/api/questions/:question/close', 'questions/show-sent', (json, url, { remember }) => {
        json.data.status = 'closed';
        json.data.kari.status = 'unasked';
        remember(url.replace(/\/close$/, ''), json);
    }],
    // お客様の回答フォーム（8章）。ログインしない
    // リンクの文字で、使えないリンクを出し分ける（下の answerExample）
    ['GET', '/api/answer/:token', (url) => answerExample(url, 'answer/show')],
    // 回答の後は、送った中身を返す。そのリンクは、次から回答済み（410）になる（下の storeAnswer）
    ['POST', '/api/answer/:token', (url) => answerExample(url, 'answer/store'), (json, url, tools) => storeAnswer(json, url, tools)],
].map(([method, pattern, example, edit]) => ({
    method,
    regexp: new RegExp(`^${pattern.replace(/:[a-z]+/g, '[^/]+')}$`),
    example,
    edit,
}));

// 回答フォームのリンクの文字が expired・answered・closed なら使えないリンク（410）、not-found なら無いリンク（404）にする（8-1）
const GONE_ANSWERS = {
    expired: '回答の期限が切れています。',
    answered: 'この質問には、すでに回答をいただいています。',
    closed: 'この質問は取り下げられました。',
};

// 回答できたリンクの文字。リンクは 1 回だけ使える（8-2）ので、次からは回答済み（410）にする。ページを読み直すと忘れる
const answeredTokens = new Set();

function answerExample(url, name) {
    const token = url.split('/').pop();
    if (token === 'not-found') {
        throw new ApiError(404, { message: 'Not Found' });
    }
    const reason = answeredTokens.has(token) ? 'answered' : token;
    if (GONE_ANSWERS[reason]) {
        throw new ApiError(410, { message: GONE_ANSWERS[reason], reason });
    }
    return name;
}

// 回答の後に返す中身（8-2）を、送った中身にする（例の answer/store は「B を選んだ」で決まっているので）
async function storeAnswer(json, url, { body, example }) {
    const show = await example('answer/show');
    const option = show.data.question.options.find((o) => o.id === body.question_option_id);
    json.data.option_label = option?.label ?? '';
    json.data.option_body = option?.body ?? '';
    json.data.body = body.body ?? '';
    json.data.respondent_name = body.respondent_name ?? '';
    answeredTokens.add(url.split('/').pop());
}

// 読み込み中の表示を確かめられるように、少し待ってから返す
const DELAY_MS = 300;

// モックのログイン状態。ログアウトすると、ログインし直すまで GET /api/me が 401 を返す
// （ログインしていないときにログイン画面へ戻る流れを、モックでも確かめられるように）。
// ブラウザのタブを閉じると、ログインした状態に戻る（sessionStorage）。
const LOGGED_OUT_KEY = 'emisys.mock.loggedOut';

// ログイン画面の「GitHub でログイン」を押したときに呼ぶ（モックのときだけ）
export function mockLogin() {
    sessionStorage.removeItem(LOGGED_OUT_KEY);
}

export async function mockRequest(method, path, body) {
    const [url, search = ''] = path.split('?');
    const route = routes.find((r) => r.method === method && r.regexp.test(url));
    await new Promise((resolve) => setTimeout(resolve, DELAY_MS));

    if (!route) {
        throw new ApiError(404, { message: `モックに無い API です：${method} ${url}（api/mock.js に足してください）` });
    }
    if (method === 'POST' && url === '/api/logout') {
        sessionStorage.setItem(LOGGED_OUT_KEY, '1');
    }
    if (method === 'GET' && url === '/api/me' && sessionStorage.getItem(LOGGED_OUT_KEY)) {
        throw new ApiError(401, { message: 'Unauthenticated.' });
    }
    if (method === 'GET' && remembered.has(url)) {
        return recall(url);
    }
    if (route.example === null) {
        return null;
    }
    const name = typeof route.example === 'function' ? route.example(url) : route.example;
    const json = await loadExample(name);
    const query = Object.fromEntries(new URLSearchParams(search));
    await route.edit?.(json, url, { query, body, example: loadExample, remember, recall });
    return json;
}

// 例を読む。画面が中身を書き換えても、次に読むときは元の例に戻るように写しを返す
async function loadExample(name) {
    const load = examples[`../../api-examples/${name}.json`];
    if (!load) {
        throw new ApiError(404, { message: `例のファイルがありません：resources/api-examples/${name}.json` });
    }
    return structuredClone(await load());
}

// 画面で変えた中身を覚えておく所（GET の URL → 返す JSON）。ページを読み直すと空に戻る
const remembered = new Map();

function remember(url, json) {
    remembered.set(url, structuredClone(json));
}

function recall(url) {
    return remembered.has(url) ? structuredClone(remembered.get(url)) : undefined;
}

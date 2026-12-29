// モック：本物の API の代わりに、例の JSON（resources/api-examples/）を返す。
// どの API にどの例を返すかは、API 仕様（docs/api.md）の「例のファイル」の表と同じにする。
// 例は、バックのテスト（assertMatchesApiExample）と同じファイルなので、モックの形は本物と同じになる。
import { ApiError } from './ApiError';
import { serverTrim } from '../utils/serverTrim';

// 例の JSON は、モックで使うときに初めて読み込む（本番の画面には入らない）
const examples = import.meta.glob('../../api-examples/**/*.json', { import: 'default' });

// 質問詳細（7-5）は、例の ID で出し分ける：/api/questions/2＝送った後・4＝送る前（下書き）・ほか＝回答の後
// （質問詳細の画面 F5 と、下書きを開く仮置き詳細の画面 F4 の両方で使う）
const QUESTION_EXAMPLES = { 2: 'questions/show-sent', 4: 'questions/show-draft' };

// コード構造グラフ（6-5）は、仮置きの ID で出し分ける：1＝照合済み・2＝複数候補・3＝照合失敗・4＝照合未実施・
// 5＝未生成・6＝解析中・7＝生成失敗・ほか＝照合済み（例の 7 つを、仮置き詳細の画面 F4 で順に見られるように）
const GRAPH_EXAMPLES = {
    1: 'karis/graph',
    2: 'karis/graph-ambiguous',
    3: 'karis/graph-unmatched',
    4: 'karis/graph-link-pending',
    5: 'karis/graph-not-generated',
    6: 'karis/graph-processing',
    7: 'karis/graph-failed',
};

// [メソッド, URL の形, 例の名前, 返す前の書き換え]。「:名前」の所は、どんな値でも合う。
// 例の名前は、URL から決める関数 (url, headers) => 名前 でもよい。例の名前が null なら本文なし（204）
// 返す前の書き換えは (json, url, { query, body, headers, example, remember, recall }) => { ... }。例の写しを書き換える（例のファイルは変わらない）
// - query：URL の「?」の後ろ（?status=asked なら { status: 'asked' }）
// - body：画面が送った値を、サーバが受け取るのと同じ形にした物（下の receivedByServer。送るものが無ければ {}＝undefined や null にはならない）
// - headers：画面が足したヘッダー（回答ページの X-Answer-Token。無ければ {}）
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
    ['POST', '/api/projects/:project/answer-link', 'projects/answer-link', renewAnswerLink],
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
    // 仮置きは一覧の例から ID で作り、この画面で変えた中身はページを読み直すまで覚える（下の「仮置き詳細のモック」）
    ['GET', '/api/karis/:kari', 'karis/show', showKari],
    ['PATCH', '/api/karis/:kari', 'karis/show', updateKari],
    ['PATCH', '/api/karis/:kari/status', 'karis/show', changeKariStatus],
    ['POST', '/api/karis/:kari/questions/generate', 'questions/show-draft', generateQuestion],
    ['POST', '/api/karis/:kari/questions', 'questions/show-draft', createQuestion],
    ['PATCH', '/api/questions/:question', 'questions/show-draft', updateQuestion],
    ['POST', '/api/questions/:question/send', 'questions/send', sendQuestion],
    // 仮置きのコード構造グラフ（6-5）。状態は仮置きの ID で出し分ける（上の GRAPH_EXAMPLES）
    // location_id が無い・正の整数でないときは、本物と同じ 422（その仮置きの場所かどうかまでは見ない）
    ['GET', '/api/karis/:kari/graph', (url) => GRAPH_EXAMPLES[idInUrl(url)] ?? 'karis/graph', (json, url, { query }) => {
        if (!/^[1-9][0-9]*$/.test(query.location_id ?? '')) {
            throw new ApiError(422, { message: '場所を指定してください。', errors: { location_id: ['場所を指定してください。'] } });
        }
    }],
    // 質問の詳細と取り下げ（7-5・7-6）
    // 例の下書き（4）の draft_version は、例のファイルの値でなく、モックの作り方で作った値を返す（下の withMockDraftVersion）
    ['GET', '/api/questions/:question', (url) => QUESTION_EXAMPLES[url.split('/').pop()] ?? 'questions/show', (json, url, context) => withMockDraftVersion(json.data, context)],
    // 取り下げた質問は、送った後と同じ形で status が closed。仮置きは「未質問」に戻る（7-6）。
    // 取り下げた後は、その質問を開き直しても取り下げ済みのまま（ページを読み直すと戻る）
    ['POST', '/api/questions/:question/close', 'questions/show-sent', (json, url, { remember }) => {
        json.data.status = 'closed';
        json.data.kari.status = 'unasked';
        remember(url.replace(/\/close$/, ''), json);
    }],
    // お客様の回答フォーム（8章）。ログインしない
    // 答えた質問は一覧から消える。リンクの文字が empty なら、質問が 1 つも無い形（下の showAnswerForm）
    ['GET', '/api/answer', (url, headers) => answerExample(url, headers, 'answer/show'), showAnswerForm],
    // 回答の後は、送った中身を返す。その質問は、次から回答済み（410）になる。中身がサーバで通らない回答は 422 で、質問は答えられるまま（下の storeAnswer）
    ['POST', '/api/answer/questions/:question', (url, headers) => answerExample(url, headers, 'answer/store'), storeAnswer],
].map(([method, pattern, example, edit]) => ({
    method,
    regexp: new RegExp(`^${pattern.replace(/:[a-z]+/g, '[^/]+')}$`),
    example,
    edit,
}));

// 回答フォームのリンクの文字が not-found なら無いリンク（404）、expired・answered・closed なら、どの質問に答えても 410 にする（8-2）
const GONE_ANSWERS = {
    expired: '回答の期限が切れています。',
    answered: 'この質問には、すでに回答をいただいています。',
    closed: 'この質問は取り下げられました。',
};

// 答えられなくなった質問の ID と理由（8-1 の gone_questions・8-2 の 410）。回答できた質問は回答済みになる。ページを読み直すと忘れる
const goneQuestions = new Map();

// 作り直した後の、前のリンクの文字。次からは 404（5-8）。ページを読み直すと忘れる
const oldAnswerTokens = new Set();

// 5-8 リンクを作り直す。次からプロジェクトの詳細（5-3）も新しいリンクを返す
async function renewAnswerLink(json, url, { example, remember, recall, body }) {
    const projectUrl = url.replace(/\/answer-link$/, '');
    const project = recall(projectUrl) ?? await example(projectUrl === '/api/projects/2' ? 'projects/show-not-imported' : 'projects/show');
    if (body?.answer_url === undefined) {
        throw new ApiError(422, { message: 'answer_url は必ず送ってください。', errors: { answer_url: ['answer_url は必ず送ってください。'] } });
    }
    if (body.answer_url !== project.data.answer_url) {
        throw new ApiError(409, { message: '回答ページの URL は、もう新しくなっています。' });
    }
    oldAnswerTokens.add(project.data.answer_url.split('#').pop());
    json.data.answer_url = json.data.answer_url.replace(/[^#]+$/, crypto.randomUUID().replaceAll('-', ''));
    project.data.answer_url = json.data.answer_url;
    remember(projectUrl, project);
}

function answerExample(url, headers, name) {
    // /api/answer（8-1）か /api/answer/questions/{question}（8-2）
    const token = headers['X-Answer-Token'];
    const [, , , , questionId] = url.split('/');
    if (!token || token === 'not-found' || oldAnswerTokens.has(token)) {
        throw new ApiError(404, { message: 'このリンクは見つかりません。' });
    }
    if (questionId !== undefined) {
        const reason = goneQuestions.get(Number(questionId)) ?? token;
        if (GONE_ANSWERS[reason]) {
            goneQuestions.set(Number(questionId), reason);
            throw new ApiError(410, { message: GONE_ANSWERS[reason], reason });
        }
    }
    return name;
}

function showAnswerForm(json, url, { headers }) {
    json.data.questions = headers['X-Answer-Token'] === 'empty' ? [] : json.data.questions.filter((q) => !goneQuestions.has(q.id));
    // 例の期限は決まった日なので、過ぎると書きかけが残らない。いつ開いても 14 日後にする
    const expiresAt = new Date(Date.now() + 14 * 24 * 60 * 60 * 1000).toISOString();
    json.data.questions.forEach((q) => Object.assign(q, { expires_at: expiresAt }));
    json.data.gone_questions.push(...[...goneQuestions].map(([id, reason]) => ({ id, reason })));
}

// 回答の後に返す中身（8-2）を、送った中身にする（例の answer/store は「B を選んだ」で決まっているので）。
// 中身はサーバと同じに確かめ、通らなければ 422（質問は回答済みにしない）
async function storeAnswer(json, url, { body, example }) {
    const show = await example('answer/show');
    const question = show.data.questions.find((q) => q.id === Number(url.split('/')[4]));
    if (!question) {
        throw new ApiError(404, { message: 'この質問は見つかりません。' });
    }
    const input = answerInput(body, question.options);
    const option = question.options.find((o) => BigInt(o.id) === input.optionId);
    json.data.option_label = option?.label ?? '';
    json.data.option_body = option?.body ?? '';
    json.data.body = input.body ?? '';
    json.data.respondent_name = input.respondentName ?? '';
    goneQuestions.set(question.id, 'answered');
}

// 8-2 で確かめること（サーバの AnswerController::validated と同じ文）
const ANSWER_ERRORS = {
    required: '選択肢を選ぶか、「その他・補足」に入力してください。',
    requiredNoOptions: '「ご回答」に入力してください。',
    optionNotInteger: '選択肢の形が違います。',
    optionNotInQuestion: 'この質問の選択肢から選んでください。',
    bodyNotText: '自由記述は文字で入力してください。',
    bodyTooLong: '自由記述は 10000 文字までにしてください。',
    nameNotText: 'お名前は文字で入力してください。',
    nameTooLong: 'お名前は 255 文字までにしてください。',
};

// 8-2 で送った値を、サーバと同じ順に確かめる（サーバの返事を 42 通り記録して、全部同じになるのを確かめた。PHP 8.4.26・Laravel 13.46.0）：
// 1. 前後の空白を取り除き（TrimStrings）、空になった文字は null にする（ConvertEmptyStringsToNull）。送らない項目と null は同じに扱う
// 2. 選択肢（整数・自由記述が無ければ必須）→ 自由記述（文字・10000 字まで・選択肢が無ければ必須）→ 名前（文字・255 字まで）の順に、
//    全部の決まりを確かめる（bail が無いので、1 つの項目にエラーが 2 つ付くことがある）。1 つでもエラーがあれば 422（message は Laravel と同じ形）
// 3. 通ったら、選択肢がこの質問の物かを確かめる（違えば 422・エラーはこの 1 つだけ）
// いちばん外がオブジェクトでない値（配列・文字・数・true・false）は、サーバでは 0 からの番号の項目になるので、{} と同じになる
function answerInput(body, options) {
    const fields = body !== null && typeof body === 'object' && !Array.isArray(body) ? body : {};
    const read = (key) => {
        const value = Object.hasOwn(fields, key) ? fields[key] : null;
        return typeof value === 'string' ? serverTrim(value) || null : value;
    };
    const optionValue = read('question_option_id');
    const text = read('body');
    const name = read('respondent_name');
    const optionId = optionValue === null ? null : phpInteger(optionValue);
    const required = options.length ? ANSWER_ERRORS.required : ANSWER_ERRORS.requiredNoOptions;
    const errors = {};
    const add = (key, message) => {
        errors[key] = [...(errors[key] ?? []), message];
    };
    if (optionValue !== null && optionId === null) {
        add('question_option_id', ANSWER_ERRORS.optionNotInteger);
    }
    if (!filled(text) && !filled(optionValue)) {
        add('question_option_id', required);
    }
    if (text !== null && typeof text !== 'string') {
        add('body', ANSWER_ERRORS.bodyNotText);
    }
    if (text !== null && sizeOf(text) > 10000) {
        add('body', ANSWER_ERRORS.bodyTooLong);
    }
    if (!filled(optionValue) && !filled(text)) {
        add('body', required);
    }
    if (name !== null && typeof name !== 'string') {
        add('respondent_name', ANSWER_ERRORS.nameNotText);
    }
    if (name !== null && sizeOf(name) > 255) {
        add('respondent_name', ANSWER_ERRORS.nameTooLong);
    }
    const messages = Object.values(errors).flat();
    if (messages.length > 0) {
        const more = messages.length - 1;
        throw new ApiError(422, {
            message: more === 0 ? messages[0] : `${messages[0]} (and ${more} more error${more === 1 ? '' : 's'})`,
            errors,
        });
    }
    if (optionId !== null && !options.some((o) => BigInt(o.id) === optionId)) {
        throw new ApiError(422, {
            message: ANSWER_ERRORS.optionNotInQuestion,
            errors: { question_option_id: [ANSWER_ERRORS.optionNotInQuestion] },
        });
    }
    return { optionId, body: text, respondentName: name };
}

// サーバの「必須」（Laravel の validateRequired）：null と、空の配列・オブジェクトは、無いとみなす（空の文字は、上の read で null になっている）
function filled(value) {
    return value !== null && !(typeof value === 'object' && Object.keys(value).length === 0);
}

// サーバの max で数える大きさ：文字は文字数（絵文字も 1 字）、配列とオブジェクトは個数。
// 数と true・false は、文字にした長さで数えるので、255 を超えない（0 にしておく）
function sizeOf(value) {
    if (typeof value === 'string') {
        return [...value].length;
    }
    return typeof value === 'object' ? Object.keys(value).length : 0;
}

// サーバの integer（PHP の filter_var の FILTER_VALIDATE_INT）が整数と読む値なら、その整数（BigInt）。読まない値なら null。
// - 数：JSON にした文字が、PHP の整数（-2^63〜2^63-1）に収まる整数だけ（4.5・1e21・2^63 以上は PHP では小数になる）
// - 文字：「+5」「-0」は整数・「05」「5.0」「abc」は整数でない（前後の空白は、もう取り除いてある）
// - true は 1・false と配列とオブジェクトは整数でない
const PHP_INT_MIN = -(2n ** 63n);
const PHP_INT_MAX = 2n ** 63n - 1n;

function phpInteger(value) {
    let digits = null;
    if (typeof value === 'number' && Number.isInteger(value) && Math.abs(value) < 1e21) {
        digits = String(value);
    } else if (typeof value === 'string' && /^[+-]?(0|[1-9][0-9]*)$/.test(value)) {
        digits = value;
    } else if (value === true) {
        digits = '1';
    }
    if (digits === null) {
        return null;
    }
    const n = BigInt(digits);
    return n >= PHP_INT_MIN && n <= PHP_INT_MAX ? n : null;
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

export async function mockRequest(method, path, sentBody, headers = {}) {
    // JSON にできない値（BigInt・自分を指す値）は、本物と同じく、ここで TypeError になる
    const body = receivedByServer(sentBody);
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
    const name = typeof route.example === 'function' ? route.example(url, headers) : route.example;
    const json = await loadExample(name);
    const query = Object.fromEntries(new URLSearchParams(search));
    await route.edit?.(json, url, { query, body, headers, example: loadExample, remember, recall });
    return json;
}

// 本物の client.js（send）は、送る値を JSON.stringify して送り、サーバ（Laravel の Request::json）は、それを PHP の json_decode で読む。
// モックも、サーバが受け取るのと同じ値を受け取る：NaN・Infinity は null、Date は文字になり、値が undefined の項目は無くなる。
// サーバが受け取る値は、いつも項目の集まり（PHP の配列）。次の場合は、どの項目も無い（モックは {}。body の項目を読む所が TypeError にならない）：
// - 何も送らない（undefined）・JSON にすると何も残らない値（関数など。本物の client.js は本文なしで送る）
// - いちばん外が null になる値（null・NaN・Infinity・new Date(NaN) など。PHP の (array) null は空の配列）
// - PHP が読めない JSON（片方だけのサロゲート・深すぎる入れ子）
function receivedByServer(sent) {
    const text = sent === undefined ? undefined : JSON.stringify(sent);
    if (text === undefined) {
        return {};
    }
    const value = JSON.parse(text);
    return value !== null && phpCanRead(value) ? value : {};
}

// PHP の json_decode（Laravel は既定の 512 段で読む）が読めるか：
// - {} と [] の入れ子が、いちばん外も数えて 512 段以上だと読めない（511 段までは読める。PHP 8.4.26 で数えた）
// - 文字かキーに、片方だけのサロゲート（対になっていない U+D800〜U+DFFF）があると読めない
// 境目は PHP の版で変わることがある。PHP を上げたら、511 段と 512 段の配列を json_decode に通して数え直し、ここを確かめる
const PHP_JSON_DEPTH = 512;

function phpCanRead(value, depth = 1) {
    if (typeof value === 'string') {
        return value.isWellFormed();
    }
    if (value === null || typeof value !== 'object') {
        return true;
    }
    if (depth >= PHP_JSON_DEPTH) {
        return false;
    }
    return Object.entries(value).every(([key, item]) => key.isWellFormed() && phpCanRead(item, depth + 1));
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

// ---- 仮置き詳細のモック（F4・6-2〜6-4・7-1〜7-4） ----
// - 仮置きは、一覧の例（karis/index）の同じ ID から作る（一覧から移ったときに中身がそろうように）。ID 1 は例（karis/show）のまま。
//   ほかの ID は、理由とほかの候補を空にし、質問は一覧の latest_question の1つ、履歴は今の状態までの分にする
// - この画面で変えた仮置きと下書きは remember で覚える（ページを読み直すと例に戻る）
// - AI で作る（7-1）は、仮置き 8 だけ失敗（503）にする（手で書く流れを確かめるため）。ほかは固定の案を返す
const MOCK_USER = { id: 1, name: '開発 太郎' };
const AI_FAILS_FOR_KARI = 8;
const QUESTION_BY_STATUS = { draft: 'questions/show-draft', sent: 'questions/show-sent', closed: 'questions/show' };

// URL の4つ目（/api/karis/1/status の 1）を ID にする
function idInUrl(url) {
    return Number(url.split('/')[3]);
}

function nowIso() {
    const japanTime = new Date(Date.now() + 9 * 60 * 60 * 1000);
    return `${japanTime.toISOString().slice(0, 19)}+09:00`;
}

function historyRow(kari, from, to, cause, note, createdAt = nowIso()) {
    return {
        id: Math.max(0, ...kari.history.map((row) => row.id)) + 1,
        from_status: from,
        to_status: to,
        cause,
        // 開発者が変えたときだけ、変えた人が入る（6-2）
        changed_by: ['manual', 'question_sent', 'question_withdrawn'].includes(cause) ? MOCK_USER : null,
        note,
        created_at: createdAt,
    };
}

// 取込みで「修正済み」になった時のメモ（サーバーの FixDetector::NOTE と同じ文）
const FIXED_BY_IMPORT_NOTE = '以前の取り込みと比べて、この仮置きのコードの行が変わったか無くなっていて、目印も消えていたため、自動で「修正済み」にしました';

async function currentKari(id, { example, recall }) {
    const saved = recall(`/api/karis/${id}`);
    if (saved) {
        return saved.data;
    }
    const show = (await example('karis/show')).data;
    if (id === show.id) {
        return show;
    }
    const item = (await example('karis/index')).data.find((kari) => kari.id === id);
    if (!item) {
        throw new ApiError(404, { message: 'Not Found' });
    }
    const { latest_question: latest, ...fields } = item;
    const kari = { ...show, ...fields, reason: '', alternatives: '', questions: [] };
    // 例の履歴は3行（回答が来た・送った・取込み）。今の状態までの分だけ残し、修正済みなら、取込みで自動で変わった1行を足す（取込み #3 の fixed_kari_count の 1 個）
    kari.history = show.history.slice(-{ unasked: 1, asked: 2, answered: 3, fixed: 3 }[kari.status]);
    if (kari.status === 'fixed') {
        kari.history.unshift(historyRow(kari, 'answered', 'fixed', 'import', FIXED_BY_IMPORT_NOTE, kari.updated_at));
    }
    if (latest) {
        const question = (await example(QUESTION_BY_STATUS[latest.status])).data;
        kari.questions = [{
            id: latest.id,
            status: latest.status,
            answered: latest.status === 'closed',
            // 例の質問が別の仮置きのものなら、文はモックの仮の文にする
            body: question.kari.id === id ? question.body : `（モックの文）${kari.code} についての質問`,
            created_at: question.created_at,
        }];
    }
    return kari;
}

async function currentQuestion(id, { example, recall }) {
    const saved = recall(`/api/questions/${id}`);
    if (saved) {
        return saved.data;
    }
    return withMockDraftVersion((await example(QUESTION_EXAMPLES[id] ?? 'questions/show')).data, { example, recall });
}

// 例の下書き（questions/show-draft）の draft_version は、例のファイルでは本物の形（SHA-256）なので、モックの作り方（mockDraftVersion）で作り直す。
// そのままだと、中身を変えない 6-3 の後でも値が変わり、前に読んだ値で 7-4 を送ると 409 になる（サーバは、中身が同じなら値も同じ）
async function withMockDraftVersion(question, context) {
    if (question.status === 'draft') {
        question.draft_version = mockDraftVersion(question, await currentKari(question.kari.id, context));
    }
    return question;
}

function rememberKari(kari, remember) {
    remember(`/api/karis/${kari.id}`, { data: kari });
}

// 下書きの draft_version（7-5）のモック。サーバと同じく、文・選択肢・AI の案に使った仮置きの情報が変わると変わる（メモは入れない）。
// 本物は SHA-256。画面は中身を読まず、そのまま送り返すだけなので、モックは短い文字にする
function mockDraftVersion(question, kari) {
    if (question.status !== 'draft') {
        return '';
    }
    const text = JSON.stringify([
        question.id,
        question.body,
        question.options.map((option) => option.body),
        question.ai_body ? [kari.description, kari.reason, kari.alternatives] : '',
    ]);
    let hash = 0x811c9dc5;
    for (const ch of text) {
        hash = Math.imul(hash ^ ch.codePointAt(0), 16777619) >>> 0;
    }
    return `mock-${hash.toString(16).padStart(8, '0')}`;
}

// AI の案を作ったときの仮置きの情報（質問の ID → 文字）。ai_stale（7-5）は、サーバ（KariInputHash）と同じく、これと今の情報を比べる。
// 直しても中身が同じなら古くならず、直して元に戻せば古くなくなる。例の下書きは、最初に直す前の情報で案を作ったとみなす（例の ai_stale は false）。
// ページを読み直すと空に戻る（remember と同じ）
const aiInputs = new Map();

// 案に使う仮置きの情報。項目はサーバの KariInputHash とそろえる（番号・説明・理由・ほかの候補・場所のファイルとその行の文）。
// モックで変わるのは理由とほかの候補だけ。空は null でも '' でも同じに扱う（サーバと同じ）
function aiInputOf(kari) {
    const locations = (kari.locations ?? []).map((location) => [location.file_path, location.snippet ?? '']);
    return JSON.stringify([kari.code, kari.description ?? '', kari.reason ?? '', kari.alternatives ?? '', locations]);
}

// 7-1・7-3・7-4 の draft_version の形（送るときは、空でない文字）
function checkVersionShape(value, required) {
    if (value === undefined && !required) {
        return;
    }
    if (typeof value !== 'string' || value === '') {
        throw new ApiError(422, { message: 'draft_version を送ってください。', errors: { draft_version: ['draft_version を送ってください。'] } });
    }
}

function draftChanged(message) {
    throw new ApiError(409, { message, reason: 'draft_changed' });
}

// 仮置きの questions に、質問の要約を入れる（無ければ先頭に足す）
function rememberQuestion(kari, question, remember) {
    question.draft_version = mockDraftVersion(question, kari);
    remember(`/api/questions/${question.id}`, { data: question });
    const summary = { id: question.id, status: question.status, answered: false, body: question.body, created_at: question.created_at };
    const index = kari.questions.findIndex((q) => q.id === question.id);
    if (index >= 0) {
        kari.questions[index] = summary;
    } else {
        kari.questions.unshift(summary);
    }
    rememberKari(kari, remember);
}

function labelOptions(options = []) {
    return options.map((option, index) => ({ id: 1000 + index, label: String.fromCharCode(65 + index), body: option.body }));
}

function bodyRequired(body) {
    if (!body?.trim()) {
        throw new ApiError(422, { message: '質問の文を入れてください。', errors: { body: ['質問の文を入れてください。'] } });
    }
}

// 新しい下書き。番号は、例の下書き（4）と重ならないように「100＋仮置きの ID」にする
function newDraft(template, kari, fields) {
    return {
        ...template,
        id: 100 + kari.id,
        kari: { id: kari.id, code: kari.code, description: kari.description, status: kari.status },
        status: 'draft',
        ai_stale: false,
        created_by: MOCK_USER,
        created_at: nowIso(),
        sent_by: null,
        sent_at: null,
        answer_url_expires_at: null,
        answer: null,
        ...fields,
    };
}

// 6-2 仮置きの詳細（覚えた中身があるときは、ここまで来ない）
async function showKari(json, url, context) {
    json.data = await currentKari(idInUrl(url), context);
}

// 6-3 で確かめること（サーバの UpdateKariRequest と同じ文）。送らなかった項目は見ない
const KARI_TEXT_ERRORS = {
    reason: { notText: '理由は文字で入力してください。', tooLong: '理由は 10000 文字までにしてください。' },
    alternatives: { notText: 'ほかの候補は文字で入力してください。', tooLong: 'ほかの候補は 10000 文字までにしてください。' },
};

// 6-3 で送った値を、サーバと同じ順に扱う：前後の空白を取り除き（TrimStrings）、空白だけと null は空にしてから確かめる。
// 文字でない値か、10000 文字（絵文字も 1 字と数える）を超える値が 1 つでもあれば、どの項目も変えずに 422（message は Laravel と同じ形）
function kariTextFields(body) {
    const values = {};
    const errors = {};
    for (const [key, message] of Object.entries(KARI_TEXT_ERRORS)) {
        const value = body?.[key];
        if (value === undefined) {
            continue;
        }
        if (value !== null && typeof value !== 'string') {
            // サーバは bail が無いので、max:10000 も続けて確かめる。配列とオブジェクトは個数で数え、10001 個以上ならエラーが 2 つになる
            // （数と true・false は、文字にした長さで数えるので、10000 を超えない）
            const count = typeof value === 'object' ? Object.keys(value).length : 0;
            errors[key] = count > 10000 ? [message.notText, message.tooLong] : [message.notText];
            continue;
        }
        const text = value === null ? '' : serverTrim(value);
        if ([...text].length > 10000) {
            errors[key] = [message.tooLong];
            continue;
        }
        values[key] = text;
    }
    const messages = Object.values(errors).flat();
    if (messages.length > 0) {
        const more = messages.length - 1;
        throw new ApiError(422, {
            message: more === 0 ? messages[0] : `${messages[0]} (and ${more} more error${more === 1 ? '' : 's'})`,
            errors,
        });
    }
    return values;
}

// 6-3 理由とほかの候補を直す。AI の案の下書きがあれば、案を作ったときと中身が変わったかで、その案が古いか（ai_stale）を決め直す。
// 中身が変わったときだけ、仮置きの updated_at を今にする（サーバと同じ。同じ値・前後の空白だけ違う値・送らない項目では変わらない）
async function updateKari(json, url, context) {
    const kari = await currentKari(idInUrl(url), context);
    const values = kariTextFields(context.body);
    const draft = kari.questions.find((q) => q.status === 'draft');
    const question = draft ? await currentQuestion(draft.id, context) : undefined;
    if (question && !aiInputs.has(question.id)) {
        aiInputs.set(question.id, aiInputOf(kari));
    }
    if (Object.entries(values).some(([key, value]) => (kari[key] ?? '') !== value)) {
        Object.assign(kari, values);
        kari.updated_at = nowIso();
    }
    if (question) {
        question.ai_stale = Boolean(question.ai_body) && aiInputs.get(question.id) !== aiInputOf(kari);
        question.draft_version = mockDraftVersion(question, kari);
        context.remember(`/api/questions/${question.id}`, { data: question });
    }
    rememberKari(kari, context.remember);
    json.data = kari;
}

// 6-4 修正済みにする・取り消す
async function changeKariStatus(json, url, context) {
    const kari = await currentKari(idInUrl(url), context);
    const to = context.body?.status;
    const from = { fixed: 'answered', answered: 'fixed' }[to];
    if (!from) {
        throw new ApiError(422, { message: '送れる状態は fixed か answered です。', errors: { status: ['送れる状態は fixed か answered です。'] } });
    }
    if (kari.status !== from) {
        throw new ApiError(409, { message: '今の状態では変えられません。' });
    }
    kari.history.unshift(historyRow(kari, from, to, 'manual', context.body.note ?? ''));
    kari.status = to;
    // 修正済みの仮置きには警告を付けない（2章）。取り消したら、一覧の例の警告に戻す
    const item = (await context.example('karis/index')).data.find((k) => k.id === kari.id);
    kari.warnings = to === 'fixed' ? [] : item?.warnings ?? [];
    kari.updated_at = nowIso();
    rememberKari(kari, context.remember);
    json.data = kari;
}

// 7-1 AI で質問を作る・作り直す。作り直しは、文と選択肢を新しい案に置き換え、開発者のメモは残す
async function generateQuestion(json, url, context) {
    const kari = await currentKari(idInUrl(url), context);
    // 確かめる順は 7-1 のとおり（形 → 未質問か → 画面が見ていた下書きと同じか → AI）
    const seen = context.body?.draft_version;
    checkVersionShape(seen, false);
    if (kari.status !== 'unasked') {
        throw new ApiError(409, { message: 'この仮置きには、もう質問を送ってあります。' });
    }
    const current = kari.questions.find((q) => q.status === 'draft');
    const currentVersion = current ? (await currentQuestion(current.id, context)).draft_version : undefined;
    if (seen !== currentVersion) {
        draftChanged('ほかの人が下書きを作ったか直したので、AI では作りませんでした。今の下書きを確かめてください。');
    }
    if (kari.id === AI_FAILS_FOR_KARI) {
        throw new ApiError(503, await context.example('questions/generate-failed'));
    }
    // 固定の案。例の下書き（仮置き 5）のときは例の文、ほかの仮置きは、その説明から作った仮の文
    const template = json.data;
    const plan = template.kari.id === kari.id
        ? { ai_body: template.ai_body, options: template.options, ai_warnings: template.ai_warnings }
        : {
            ai_body: `（モックの固定の案）${kari.description}。\nこの形でよいですか？`,
            options: labelOptions([{ body: '今の仮の形でよい' }, { body: '変えたい（下の欄に書いてください）' }]),
            ai_warnings: ['モックの固定の案です。本物は、AI が仮置きの情報から作ります（A1 #28・A2 #32）。'],
        };
    const summary = kari.questions.find((q) => q.status === 'draft');
    const question = summary
        ? { ...(await currentQuestion(summary.id, context)), ...plan, body: plan.ai_body, ai_stale: false }
        : newDraft(template, kari, { ...plan, body: plan.ai_body, dev_note: '' });
    aiInputs.set(question.id, aiInputOf(kari));
    rememberQuestion(kari, question, context.remember);
    json.data = question;
}

// 7-2 質問を手で書く（下書き）
async function createQuestion(json, url, context) {
    const kari = await currentKari(idInUrl(url), context);
    if (kari.status !== 'unasked' || kari.questions.some((q) => q.status === 'draft')) {
        throw new ApiError(409, { message: 'この仮置きには、もう下書きがあるか、質問を送ってあります。' });
    }
    bodyRequired(context.body?.body);
    const question = newDraft(json.data, kari, {
        ai_body: '',
        ai_warnings: [],
        body: context.body.body,
        dev_note: context.body.dev_note ?? '',
        options: labelOptions(context.body.options),
    });
    rememberQuestion(kari, question, context.remember);
    json.data = question;
}

// 7-3 下書きを直す。options を送ると丸ごと入れ替わる
async function updateQuestion(json, url, context) {
    const question = await currentQuestion(idInUrl(url), context);
    checkVersionShape(context.body?.draft_version, false);
    if (question.status !== 'draft') {
        throw new ApiError(409, { message: 'この質問は、もう送ってあります。' });
    }
    if (context.body?.draft_version !== undefined && context.body.draft_version !== question.draft_version) {
        draftChanged('ほかの人が下書きを直しました。');
    }
    for (const key of ['body', 'dev_note']) {
        if (typeof context.body?.[key] === 'string') {
            question[key] = context.body[key];
        }
    }
    if (Array.isArray(context.body?.options)) {
        question.options = labelOptions(context.body.options);
    }
    rememberQuestion(await currentKari(question.kari.id, context), question, context.remember);
    json.data = question;
}

// 7-4 送る。質問を回答待ち、仮置きを回答待ちにする。返すのは例の回答用のリンク
async function sendQuestion(json, url, context) {
    const question = await currentQuestion(idInUrl(url), context);
    // 確かめる順は 7-4 のとおり（形 → 下書きか → 未質問か → 見ていた下書きと同じか → 文が空でないか → AI の案が古くないか）
    checkVersionShape(context.body?.draft_version, true);
    if (context.body.accept_stale !== undefined && typeof context.body.accept_stale !== 'boolean') {
        throw new ApiError(422, { message: 'accept_stale は true か false です。', errors: { accept_stale: ['accept_stale は true か false です。'] } });
    }
    if (question.status !== 'draft') {
        throw new ApiError(409, { message: 'この質問は、もう送ってあります。' });
    }
    const kari = await currentKari(question.kari.id, context);
    if (kari.status !== 'unasked') {
        throw new ApiError(409, { message: '「未質問」の仮置きの質問だけ送れます。' });
    }
    if (context.body.draft_version !== question.draft_version) {
        draftChanged('送る前に、下書きか仮置きの情報が変わりました。今の中身を確かめてから、もう一度送ってください。');
    }
    bodyRequired(question.body);
    if (question.ai_stale && context.body.accept_stale !== true) {
        throw new ApiError(409, { message: '仮置きの情報が変わったので、AI の案が古くなっています。', reason: 'ai_stale' });
    }
    kari.history.unshift(historyRow(kari, kari.status, 'asked', 'question_sent', ''));
    kari.status = 'asked';
    kari.updated_at = nowIso();
    Object.assign(question, {
        status: 'sent',
        // 送った後は下書きではないので、AI の案が古いか（ai_stale）は false（サーバの DraftState::of と同じ。draft_version は rememberQuestion で '' になる）
        ai_stale: false,
        sent_by: MOCK_USER,
        sent_at: nowIso(),
        answer_url_expires_at: json.data.answer_url_expires_at,
    });
    question.kari.status = 'asked';
    rememberQuestion(kari, question, context.remember);
}

// 画面の URL と、そこで出す画面（pages/）の対応。
// - meta.layout：'app'＝上に帯がある、開発者の画面（既定）／'plain'＝帯なし（ログイン）／'customer'＝帯にアプリの名前だけ（お客様の回答ページ）
// - meta.public：true の画面は、ログインしなくても開ける。それ以外は、ログインしていなければログイン画面へ戻す（下の beforeEach）
//   ログインしている人がログイン画面を開いたときは、プロジェクト一覧へ移す（これも下の beforeEach）
// - meta.title：ブラウザのタブに出す名前
// URL は、作る画面の Issue（F1〜F6）で変えてよい。変えたら components/DevPageLinks.vue も直す。
import { createRouter, createWebHistory } from 'vue-router';
import { ApiError } from './api/ApiError';
import { loadMe, me } from './api/auth';
import { restoreScroll } from './utils/restoreScroll';

const routes = [
    { path: '/', redirect: '/projects' },
    {
        path: '/login',
        name: 'login',
        component: () => import('./pages/LoginPage.vue'),
        meta: { layout: 'plain', public: true, title: 'ログイン' },
    },
    {
        path: '/projects',
        name: 'projects.index',
        component: () => import('./pages/ProjectsPage.vue'),
        meta: { title: 'プロジェクト' },
    },
    {
        // コードの取込みとメンバーの追加（F2）
        path: '/projects/:project',
        name: 'projects.show',
        component: () => import('./pages/ProjectPage.vue'),
        meta: { title: 'プロジェクトの詳細' },
    },
    {
        path: '/projects/:project/structure-map',
        name: 'projects.structure-map',
        component: () => import('./pages/StructureMapPage.vue'),
        meta: { title: 'コード構造マップ' },
    },
    {
        path: '/projects/:project/karis',
        name: 'karis.index',
        component: () => import('./pages/KarisPage.vue'),
        meta: { title: '仮置き一覧' },
    },
    {
        path: '/karis/:kari',
        name: 'karis.show',
        component: () => import('./pages/KariPage.vue'),
        meta: { title: '仮置き詳細' },
    },
    {
        path: '/questions/:question',
        name: 'questions.show',
        component: () => import('./pages/QuestionPage.vue'),
        meta: { title: '質問詳細' },
    },
    {
        // 質問を送ると出る回答用のリンク（API 仕様 5-3 の answer_url＝/answer#文字）と同じ形。お客様はログインしない
        // 前の形の URL（/answer/文字。#244 でやめた）と、「#」が %23 に変わった URL でも、お客様向けの「リンクが正しいか確認してください」を出す
        path: '/answer:old([/%].*)?',
        name: 'answer.show',
        component: () => import('./pages/AnswerPage.vue'),
        meta: { layout: 'customer', public: true, title: 'ご回答のお願い' },
    },
    // 共通の部品の見本。開発中（npm run dev）だけ開ける
    ...(import.meta.env.DEV
        ? [
            {
                path: '/ui',
                name: 'ui',
                component: () => import('./pages/UiSamplesPage.vue'),
                meta: { title: '共通の部品' },
            },
        ]
        : []),
    {
        path: '/:pathMatch(.*)*',
        name: 'not-found',
        component: () => import('./pages/NotFoundPage.vue'),
        meta: { layout: 'plain', public: true, title: 'ページが見つかりません' },
    },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
    // 戻る・進むで来たときは、前に見ていた位置へ戻す。ほかの画面へ移ったときは上から見せる。
    // 同じ画面で URL の条件だけが変わったとき（仮置き一覧の絞り込み）は動かさない
    scrollBehavior(to, from, savedPosition) {
        if (savedPosition) {
            return restoreScroll(savedPosition.top, () => router.currentRoute.value.fullPath === to.fullPath);
        }
        return to.path === from.path ? false : { top: 0 };
    },
});

// ログインしていないとき（GET /api/me が 401）は、ログイン画面へ戻す（F1 #14）。
// /api/me がほかの理由で失敗したとき（500 など）は、そのまま画面を開く（画面が呼ぶ API のエラーとして出る）。
router.beforeEach(async (to) => {
    // ログインしている人がログイン画面を開いたら、プロジェクト一覧へ（#70 のレビュー）。
    // ログイン中の人がまだ分からない（me が null）ときは、API を呼ばずにログイン画面を出す
    if (to.name === 'login' && me.value) {
        return { name: 'projects.index' };
    }
    if (to.meta.public) {
        return true;
    }
    try {
        await loadMe();
        return true;
    } catch (e) {
        if (e instanceof ApiError && e.status === 401) {
            return { name: 'login' };
        }
        return true;
    }
});

const appName = import.meta.env.VITE_APP_NAME || 'karitore';

router.afterEach((to) => {
    document.title = to.meta.title ? `${to.meta.title} | ${appName}` : appName;
});

export default router;

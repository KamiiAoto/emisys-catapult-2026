// 画面の URL と、そこで出す画面（pages/）の対応。
// - meta.layout：'app'＝上に帯がある、開発者の画面（既定）／'plain'＝帯なし（ログインとお客様の回答フォーム）
// - meta.title：ブラウザのタブに出す名前
// URL は、作る画面の Issue（F1〜F6）で変えてよい。変えたら components/DevPageLinks.vue も直す。
import { createRouter, createWebHistory } from 'vue-router';

const routes = [
    { path: '/', redirect: '/projects' },
    {
        path: '/login',
        name: 'login',
        component: () => import('./pages/LoginPage.vue'),
        meta: { layout: 'plain', title: 'ログイン' },
    },
    {
        path: '/projects',
        name: 'projects.index',
        component: () => import('./pages/ProjectsPage.vue'),
        meta: { title: 'プロジェクト' },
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
        // 質問を送ると出る回答用のリンク（API 仕様 7-4 の answer_url）と同じ形
        path: '/answer/:token',
        name: 'answer.show',
        component: () => import('./pages/AnswerPage.vue'),
        meta: { layout: 'plain', title: 'ご回答のお願い' },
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
        meta: { layout: 'plain', title: 'ページが見つかりません' },
    },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
});

const appName = import.meta.env.VITE_APP_NAME || 'emisys';

router.afterEach((to) => {
    document.title = to.meta.title ? `${to.meta.title} | ${appName}` : appName;
});

export default router;

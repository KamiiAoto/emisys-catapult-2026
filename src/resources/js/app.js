import { createApp } from 'vue';
import App from './App.vue';
import router from './router';

const el = document.getElementById('app');
if (el) {
    const app = createApp(App).use(router);
    // 最初の画面が決まってから出す（決まる前に、違う枠が一瞬出ないように）
    router.isReady().then(() => app.mount(el));
}

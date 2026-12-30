import { createSSRApp } from 'vue';
import App from './App.vue';
import { API_BASE_URL } from './services/config';

// uni-app Vue3 入口：必须使用 createSSRApp（官方规范）
export function createApp() {
  const app = createSSRApp(App);
  // 本地联调地址；真机/生产替换为 HTTPS 正式域名
  app.config.globalProperties.$apiBaseUrl = API_BASE_URL;
  return { app };
}

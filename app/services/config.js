// 小程序只保存接口地址。微信 AppSecret 始终由 ThinkPHP 后端保管。
export const API_BASE_URL = (import.meta.env.VITE_APP_API_BASE_URL|| 'http://47.119.136.160:23759/app-api' || 'http://127.0.0.1:8000/app-api').replace(/\/+$/, '');
export const WECHAT_MINI = process.env.UNI_PLATFORM === 'mp-weixin';

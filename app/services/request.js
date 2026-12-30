import { API_BASE_URL, WECHAT_MINI } from './config';
import { trackRequest } from './pageFeedback';
import { MOCK_MODE, mockRequest } from './mock';

// 演示令牌与真实会员会话分开存储，切换环境后不复用旧凭据。
const storagePrefix = WECHAT_MINI ? 'mall_wx_' + API_BASE_URL + '_' : 'mall_app_';
const TOKEN_KEY = storagePrefix + 'token';
const REFRESH_TOKEN_KEY = storagePrefix + 'refresh_token';

let pendingRefresh = null;
// 区分账号切换和同一会话的令牌续期，页面缓存不持有令牌。
let sessionVersion = 0;
export const getSessionVersion = () => sessionVersion;

export function getToken() {
  try {
    return uni.getStorageSync(TOKEN_KEY) || '';
  } catch (error) {
    return '';
  }
}

export function setToken(token) {
  uni.setStorageSync(TOKEN_KEY, token);
}

export function getRefreshToken() {
  try {
    return uni.getStorageSync(REFRESH_TOKEN_KEY) || '';
  } catch (error) {
    return '';
  }
}

export function setTokens(accessToken, refreshToken, renewal = false) {
  if (!renewal) sessionVersion++;
  setToken(accessToken);
  if (refreshToken) uni.setStorageSync(REFRESH_TOKEN_KEY, refreshToken);
  else uni.removeStorageSync(REFRESH_TOKEN_KEY);
}

export function clearToken() {
  sessionVersion++;
  uni.removeStorageSync(TOKEN_KEY);
  uni.removeStorageSync(REFRESH_TOKEN_KEY);
}

function buildUrl(path) {
  return API_BASE_URL + '/' + path.replace(/^\/+/, '');
}

let navigating = false;
export function openLoginPage() {
  const pages = getCurrentPages();
  if (navigating || pages[pages.length - 1]?.route === 'pages/auth/login') return;
  navigating = true;
  // 已失效的受保护页面不能留在登录页下方，否则系统返回会再次触发 onShow。
  const options = { url: '/pages/auth/login', complete: () => { navigating = false; } };
  if (WECHAT_MINI) uni.reLaunch(options);
  else uni.navigateTo(options);
}

function expireLogin() {
  clearToken();
  openLoginPage();
}

/** Refreshes the access token with the separate, single-use refresh token. */
export function refreshAppToken() {
  if (MOCK_MODE && !WECHAT_MINI) {
    return Promise.resolve({ accessToken: getToken() || `mock-token-${Date.now()}`, mock: true });
  }
  if (pendingRefresh) return pendingRefresh;
  const refreshToken = getRefreshToken();
  if (!refreshToken) return Promise.reject(new Error('登录已过期，请重新登录'));

  pendingRefresh = trackRequest(new Promise((resolve, reject) => {
    uni.request({
      url: buildUrl('/member/auth/refresh-token'),
      method: 'POST',
      data: { refreshToken },
      timeout: 15000,
      header: { 'Content-Type': 'application/json' },
      success(response) {
        const { statusCode, data: body } = response;
        if (refreshToken !== getRefreshToken()) {
          reject(new Error('登录状态已更新'));
          return;
        }
        if (statusCode === 401 || statusCode === 403) {
          expireLogin();
          reject(new Error((body && body.msg) || '登录已过期，请重新登录'));
          return;
        }
        if (statusCode < 200 || statusCode >= 300) {
          reject(new Error(`刷新登录状态失败（HTTP ${statusCode}）`));
          return;
        }
        if (!body || (body.code !== 0 && body.code !== 200) || !body.data || !body.data.accessToken || !body.data.refreshToken) {
          expireLogin();
          reject(new Error((body && body.msg) || '登录已过期，请重新登录'));
          return;
        }
        setTokens(body.data.accessToken, body.data.refreshToken, true);
        resolve(body.data);
      },
      fail(error) {
        reject(new Error(`刷新登录状态失败：${error.errMsg || '请稍后重试'}`));
      }
    });
  })).finally(() => {
    pendingRefresh = null;
  });
  return pendingRefresh;
}

export function request(options) {
  return trackRequest(sendRequest(options, true));
}

function sendRequest(options, allowRefresh) {
  const { url, method = 'GET', data = {}, header = {}, filePath } = options;
  // 微信会员、积分和优惠券接入后端，其余演示业务保持原有数据源。
  const memberRequest = /^\/member\/(auth|user|level)\//.test(url);
  const couponRequest = /^\/promotion\/coupon(?:-template)?\//.test(url);
  const pointRequest = url.startsWith('/points/') || url === '/trade/points-goods/page' || url.startsWith('/trade/order/');
  if (MOCK_MODE && !(WECHAT_MINI && (memberRequest || couponRequest || pointRequest))) return mockRequest(options);
  const publicRequest = /^\/member\/auth\/(login|refresh-token|sms-login|send-sms-code)$/.test(url);
  const token = publicRequest ? '' : getToken();
  const version = getSessionVersion();
  return new Promise((resolve, reject) => {
    const config = {
      url: buildUrl(url),
      timeout: 15000,
      header: {
        ...(filePath ? {} : { 'Content-Type': 'application/json' }),
        ...(token ? { Authorization: 'Bearer ' + token } : {}),
        ...header
      },
      success({ statusCode, data: body }) {
        if (filePath && typeof body === 'string') {
          try { body = JSON.parse(body); } catch { body = null; }
        }
        if (statusCode === 401 && !publicRequest) {
          if (allowRefresh && getRefreshToken()) {
            // 并发请求可能已完成轮换，不要再次使用旧刷新令牌。
            const ready = token !== getToken() ? Promise.resolve() : refreshAppToken();
            ready.then((login) => {
              if (version !== getSessionVersion()) throw new Error('会员已变更，请重新操作');
              // 续期已经返回当前会员，避免恢复登录时再读取一次相同资料。
              if (method === 'GET' && url === '/member/user/get' && login?.user && login.accessToken === getToken()) {
                return login.user;
              }
              return sendRequest(options, false);
            }).then(resolve, reject);
            return;
          }
          if (token === getToken()) expireLogin();
        }
        if (statusCode >= 200 && statusCode < 300 && body && (body.code === 0 || body.code === 200)) {
          resolve(body.data);
          return;
        }
        reject(Object.assign(new Error(body?.msg || '请求失败（HTTP ' + statusCode + '）'), { statusCode }));
      },
      fail(error) {
        reject(new Error('网络异常：' + (error.errMsg || '请稍后重试')));
      }
    };
    if (filePath) uni.uploadFile({ ...config, filePath, name: 'avatar', formData: data });
    else uni.request({ ...config, method, data });
  });
}

/** 幂等键：领券/下单/支付/签到等写接口按契约需在 Header 传 X-Idempotency-Key */
export function createIdempotencyKey() {
  return 'fe-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
}

export const http = {
  get: (url, data) => request({ url, method: 'GET', data }),
  post: (url, data, header) => request({ url, method: 'POST', data, header }),
  /** 需要幂等的 POST：自动生成 X-Idempotency-Key */
  postIdem: (url, data) =>
    request({ url, method: 'POST', data, header: { 'X-Idempotency-Key': createIdempotencyKey() } }),
  upload: (url, filePath, data) => request({ url, filePath, data }),
  put: (url, data, header) => request({ url, method: 'PUT', data, header }),
  del: (url, data) => request({ url, method: 'DELETE', data })
};

export default http;

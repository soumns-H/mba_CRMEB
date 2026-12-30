import { authApi } from './api';
import { clearToken, getRefreshToken, getToken, openLoginPage, refreshAppToken, setTokens } from './request';
import { MOCK_MODE, mockWechatLogin } from './mock';
import { API_BASE_URL, WECHAT_MINI } from './config';

let pendingLogin = null;

// 引导按环境和会员区分。主动跳过后仍可从「我的」进入资料页。
const guideKey = (id) => 'mall_profile_guide_' + API_BASE_URL + '_' + id;

export function shouldGuideProfile(profile, isNewUser) {
  if (!WECHAT_MINI || !profile) return false;
  if (isNewUser) return true;
  if (!profile.needsProfile) return false;
  try {
    return !uni.getStorageSync(guideKey(profile.id));
  } catch {
    return true;
  }
}

export function finishProfileGuide(id) {
  if (!WECHAT_MINI || !id) return;
  try {
    uni.setStorageSync(guideKey(id), true);
  } catch {
    // 本地存储不足时仍允许进入首页。
  }
}

function exchangeWechatCode() {
  if (MOCK_MODE && !WECHAT_MINI) {
    return mockWechatLogin();
  }
  return new Promise((resolve, reject) => {
    uni.login({
      provider: 'weixin',
      success(result) {
        if (!result || !result.code) {
          reject(new Error('微信未返回登录凭证，请重试'));
          return;
        }
        authApi.wxLogin(result.code)
          .then((login) => {
            if (!login || !login.accessToken || !login.refreshToken) throw new Error('登录响应缺少访问令牌');
            setTokens(login.accessToken, login.refreshToken);
            resolve(login);
          })
          .catch(reject);
      },
      fail(error) {
        reject(new Error(error.errMsg || '微信登录失败'));
      }
    });
  });
}

// 仅在用户点击登录时发起微信授权。重复点击共用一次 code 交换。
export function loginWithWechat() {
  if (!pendingLogin) {
    pendingLogin = exchangeWechatCode().finally(() => { pendingLogin = null; });
  }
  return pendingLogin;
}

export function ensureAppLogin() {
  if (pendingLogin) return pendingLogin;
  if (getToken()) return Promise.resolve({ accessToken: getToken() });
  if (getRefreshToken()) return refreshAppToken();
  openLoginPage();
  return Promise.reject(new Error('请先登录'));
}

export async function logout() {
  try {
    await authApi.logout();
  } finally {
    clearToken();
    uni.reLaunch({ url: '/pages/auth/login' });
  }
}

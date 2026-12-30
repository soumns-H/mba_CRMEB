<template>
  <view class="login-page">
    <view class="status-bar" :style="{ height: statusBarHeight + 'px' }"></view>
    <view class="topbar">
      <view class="back-button" @tap="goBack" aria-label="返回"><image src="/static/icons/back.png" style="width:48rpx;height:48rpx;vertical-align:middle" /></view>
      <text class="topbar-title">会员登录</text>
      <view class="topbar-spacer"></view>
    </view>

    <view class="brand-block">
      <view class="brand-mark">云</view>
      <text class="welcome">欢迎来到云汇广场</text>
      <text class="subtitle">登录后享受会员积分与专属礼遇</text>
    </view>

    <view class="login-card">
      <!-- #ifndef MP-WEIXIN -->
      <text class="section-title">手机号登录</text>
      <view class="input-row">
        <text class="country-code">+86</text>
        <input
          v-model="mobile"
          class="login-input"
          type="number"
          maxlength="11"
          placeholder="请输入手机号"
          placeholder-class="input-placeholder"
        />
      </view>
      <view class="input-row code-row">
        <input
          v-model="code"
          class="login-input"
          type="number"
          maxlength="6"
          placeholder="请输入验证码"
          placeholder-class="input-placeholder"
        />
        <text class="send-code" :class="{ disabled: countdown > 0 || sendingCode }" @tap="sendCode">
          {{ countdown > 0 ? `${countdown}s 后重试` : sendingCode ? '发送中…' : '获取验证码' }}
        </text>
      </view>
      <text class="local-hint">演示模式：验证码固定 123456（任意 6 位数字也可通过）；未注册手机号将自动注册</text>
      <button class="primary-button" hover-class="none" :disabled="loggingIn" @tap="loginBySms">
        登录 / 注册
      </button>

      <view class="divider"><view></view><text>其他登录方式</text><view></view></view>
      <!-- #endif -->
      <button class="wechat-button" hover-class="none" :disabled="wechatLoading" @tap="loginByWechat">
        <view class="wechat-mark"><image src="/static/icons/chat-light.png" style="width:30rpx;height:30rpx" /></view>
        <text class="wechat-label">{{ restoring ? '正在获取资料…' : wechatLoading ? '正在登录…' : '微信一键登录' }}</text>
      </button>
      <!-- #ifdef MP-WEIXIN -->
      <text class="security-note">首次登录将自动注册为云汇广场会员</text>
      <!-- #endif -->
      <!-- #ifndef MP-WEIXIN -->
      <text class="security-note">演示环境：手机号/验证码仅本地校验，不会真实发送短信</text>
      <!-- #endif -->
      <text class="skip-link" @tap="skipLogin">先随便逛逛 <text class="nav-next"></text></text>
    </view>
    <page-loading :active="wechatLoading || loggingIn || sendingCode" />
  </view>
</template>

<script>
import { authApi, memberApi, passProfile } from '../../services/api';
import { loginWithWechat, shouldGuideProfile } from '../../services/auth';
import { getToken, getRefreshToken, setTokens } from '../../services/request';

export default {
  data() {
    return {
      statusBarHeight: uni.getSystemInfoSync().statusBarHeight || 20,
      mobile: '',
      code: '',
      countdown: 0,
      sendingCode: false,
      loggingIn: false,
      wechatLoading: false,
      restoring: false,
      countdownTimer: null
    };
  },
  async onLoad() {
    // #ifdef MP-WEIXIN
    if (!this.wechatLoading && (getToken() || getRefreshToken()) && getCurrentPages().length <= 1) {
      this.restoring = true;
      this.wechatLoading = true;
      try {
        const profile = await memberApi.getInfo();
        this.finishLogin('', profile);
      } catch (error) {
        this.restoring = false;
        uni.showToast({ title: error.message || '请重新登录', icon: 'none' });
        this.wechatLoading = false;
      }
    }
    // #endif
  },
  onUnload() {
    this.unloaded = true;
    if (this.countdownTimer) clearInterval(this.countdownTimer);
  },
  methods: {
    validateMobile() {
      if (!/^1[3-9]\d{9}$/.test(this.mobile)) {
        uni.showToast({ title: '请输入正确的手机号', icon: 'none' });
        return false;
      }
      return true;
    },
    async sendCode() {
      if (this.sendingCode || this.countdown > 0 || !this.validateMobile()) return;
      this.sendingCode = true;
      try {
        await authApi.sendSmsCode(this.mobile, 1);
        this.countdown = 60;
        this.countdownTimer = setInterval(() => {
          this.countdown = Math.max(0, this.countdown - 1);
          if (this.countdown === 0 && this.countdownTimer) {
            clearInterval(this.countdownTimer);
            this.countdownTimer = null;
          }
        }, 1000);
        uni.showToast({ title: '演示验证码：123456', icon: 'none' });
      } catch (error) {
        uni.showToast({ title: error.message || '验证码发送失败', icon: 'none' });
      } finally {
        this.sendingCode = false;
      }
    },
    async loginBySms() {
      if (this.loggingIn || !this.validateMobile()) return;
      if (!/^\d{6}$/.test(this.code)) {
        uni.showToast({ title: '请输入 6 位验证码', icon: 'none' });
        return;
      }
      this.loggingIn = true;
      try {
        const result = await authApi.smsLogin(this.mobile, this.code);
        if (!result || !result.accessToken) throw new Error('登录响应缺少访问令牌');
        setTokens(result.accessToken, result.refreshToken);
        this.finishLogin(result.user && result.user.isDemoNew ? '注册并登录成功' : '登录成功');
      } catch (error) {
        uni.showToast({ title: error.message || '登录失败，请重试', icon: 'none' });
      } finally {
        this.loggingIn = false;
      }
    },
    async loginByWechat() {
      if (this.wechatLoading) return;
      this.wechatLoading = true;
      try {
        const result = await loginWithWechat();
        this.finishLogin('', result.user, result.isNewUser);
      } catch (error) {
        uni.showToast({ title: error.message || '微信登录暂不可用', icon: 'none' });
        this.wechatLoading = false;
      }
    },
    finishLogin(message, profile, isNewUser = false) {
      if (this.unloaded) return;
      const fail = () => {
        this.restoring = false;
        this.wechatLoading = false;
        uni.showToast({ title: '页面打开失败，请重试', icon: 'none' });
      };
      passProfile(profile?.id ? profile : null);
      if (shouldGuideProfile(profile, isNewUser)) {
        uni.redirectTo({ url: '/pages/profile/profile?onboarding=1', fail });
        return;
      }
      if (message) uni.showToast({ title: message, icon: 'success' });
      if (getCurrentPages().length > 1) uni.navigateBack({ delta: 1, fail });
      else uni.switchTab({ url: '/pages/home/home', fail });
    },
    goBack() {
      if (this.wechatLoading) return;
      if (getCurrentPages().length > 1) uni.navigateBack({ delta: 1 });
      else this.skipLogin();
    },
    skipLogin() {
      if (!this.wechatLoading) uni.switchTab({ url: '/pages/home/home' });
    }
  }
};
</script>

<style lang="scss" scoped>
.login-page { min-height: 100vh; padding: 0 40rpx; background: linear-gradient(180deg,#f5ecdd 0,#faf8f4 43%,#f6f4f0 100%); color: #332b23; }
.status-bar { width: 100%; }
.topbar { position: relative; display: flex; height: 88rpx; align-items: center; justify-content: center; }
.back-button { position: absolute; left: -6rpx; width: 64rpx; color: #715a42; font-size: 58rpx; line-height: 1; }
.topbar-title { font-size: 32rpx; font-weight: 700; }
.topbar-spacer { position: absolute; right: 0; width: 52rpx; height: 52rpx; }
.brand-block { display: flex; flex-direction: column; align-items: center; padding: 76rpx 0 58rpx; }
.brand-mark { display: flex; width: 106rpx; height: 106rpx; align-items: center; justify-content: center; border: 4rpx solid rgba(255,255,255,.8); border-radius: 32rpx; background: linear-gradient(145deg,#e5c786,#bd8c4d); box-shadow: 0 12rpx 28rpx rgba(131,93,45,.2); color: #fffaf1; font-family: 'Songti SC',serif; font-size: 54rpx; font-weight: 700; }
.welcome { margin-top: 26rpx; font-family: 'Songti SC',serif; font-size: 38rpx; font-weight: 700; letter-spacing: 2rpx; }
.subtitle { margin-top: 12rpx; color: #907b60; font-size: 23rpx; }
.login-card { padding: 36rpx 32rpx 30rpx; border: 1rpx solid rgba(212,190,156,.45); border-radius: 28rpx; background: rgba(255,255,255,.9); box-shadow: 0 14rpx 38rpx rgba(89,68,42,.08); }
.section-title { display: block; margin-bottom: 22rpx; color: #4b3926; font-size: 28rpx; font-weight: 700; }
.input-row { display: flex; height: 92rpx; align-items: center; border-bottom: 1rpx solid #eee5d8; }
.country-code { padding-right: 22rpx; color: #625340; font-size: 26rpx; }
.login-input { flex: 1; height: 88rpx; color: #302820; font-size: 27rpx; }
.input-placeholder { color: #b4a896; font-size: 25rpx; }
.send-code { padding: 12rpx 0 12rpx 18rpx; color: #a76e39; font-size: 22rpx; white-space: nowrap; }
.send-code.disabled { color: #bdb4a8; }
.local-hint { display: block; margin-top: 16rpx; color: #9e8768; font-size: 19rpx; }
.primary-button { display: flex; height: 88rpx; align-items: center; justify-content: center; margin: 30rpx 0 0; border: 0; border-radius: 999rpx; background: linear-gradient(100deg,#c6a66b,#ab7c43); color: #fff; font-size: 28rpx; font-weight: 700; }
.primary-button::after,.wechat-button::after { border: 0; }
.divider { display: flex; align-items: center; gap: 18rpx; margin: 34rpx 0 24rpx; color: #b0a393; font-size: 19rpx; }
.divider view { flex: 1; height: 1rpx; background: #eee7dc; }
.wechat-button { display: flex; height: 82rpx; align-items: center; justify-content: center; gap: 15rpx; border: 1rpx solid #e7dfd3; border-radius: 999rpx; background: #fffdfa; color: #4f4436; font-size: 24rpx; }
.wechat-mark { display: flex; width: 42rpx; height: 42rpx; align-items: center; justify-content: center; border-radius: 50%; background: #6cae76; color: #fff; font-size: 21rpx; }
/* #ifdef MP-WEIXIN */
.wechat-label { width: 222rpx; text-align: center; }
.wechat-button, .wechat-button[disabled] { height: 92rpx; background: #087f55; color: white; font-size: 30rpx; font-weight: 600; }
.wechat-button .wechat-mark { background: white; color: #087f55; }
/* #endif */
.security-note { display: block; margin-top: 25rpx; color: #806d58; font-size: 23rpx; text-align: center; }
.skip-link { display: block; margin-top: 26rpx; color: #a76e39; font-size: 22rpx; text-align: center; }
</style>

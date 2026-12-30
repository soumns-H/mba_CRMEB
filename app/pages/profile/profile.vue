<template>
  <view class="page profile-page">
    <PageHeader :title="onboarding ? '完善会员资料' : '个人资料'" background-color="#FAF7F0" :show-back="!onboarding" fallback-url="/pages/mine/mine" />
    <view v-if="onboarding" class="intro">
      <text class="welcome">欢迎加入云汇广场</text>
      <text>设置头像和昵称，留下方便联系你的手机号</text>
    </view>
    <form class="profile-card" @submit="saveProfile">
      <!-- #ifdef MP-WEIXIN -->
      <button class="avatar-button" open-type="chooseAvatar" :disabled="!ready || saving" hover-class="none" @chooseavatar="chooseAvatar">
        <view class="avatar-preview">
          <image v-if="draftAvatar || form.avatar" class="avatar-image" :src="draftAvatar || form.avatar" mode="aspectFill" />
          <text v-else class="avatar-letter">{{ form.nickname.slice(0, 1) || '会' }}</text>
        </view>
        <text class="avatar-tip">{{ draftAvatar || form.avatar ? '更换头像' : '选择微信头像或照片' }}</text>
      </button>
      <!-- #endif -->
      <!-- #ifndef MP-WEIXIN -->
      <view class="avatar-preview">
        <image v-if="form.avatar" class="avatar-image" :src="form.avatar" mode="aspectFill" />
        <text v-else class="avatar-letter">{{ form.nickname.slice(0, 1) || '会' }}</text>
      </view>
      <text class="avatar-tip">会员头像</text>
      <!-- #endif -->
      <view class="form-list">
        <view class="form-row">
          <text class="form-label">昵称</text>
          <!-- #ifdef MP-WEIXIN -->
          <input name="nickname" type="nickname" class="form-input" :disabled="!ready || saving" maxlength="64" :value="form.nickname"
            placeholder="输入昵称或使用微信昵称" @blur="syncNickname" @input="syncNickname" />
          <!-- #endif -->
          <!-- #ifndef MP-WEIXIN -->
          <input name="nickname" v-model="form.nickname" class="form-input" maxlength="32" placeholder="请输入昵称" />
          <!-- #endif -->
        </view>
        <!-- #ifndef MP-WEIXIN -->
        <view class="form-row">
          <text class="form-label">头像地址</text>
          <input v-model="form.avatar" class="form-input" maxlength="512" placeholder="https://..." />
        </view>
        <picker mode="selector" :range="genderLabels" :value="form.gender" @change="selectGender">
          <view class="form-row picker-row">
            <text class="form-label">性别</text>
            <text class="form-value">{{ genderLabels[form.gender] }} <text class="chevron"><text class="nav-next"></text></text></text>
          </view>
        </picker>
        <picker mode="date" :value="form.birthday || '2000-01-01'" @change="selectBirthday">
          <view class="form-row picker-row">
            <text class="form-label">生日</text>
            <text class="form-value">{{ form.birthday || '未设置' }} <text class="chevron"><text class="nav-next"></text></text></text>
          </view>
        </picker>
        <!-- #endif -->
        <view class="form-row">
          <text class="form-label">手机号</text>
          <input v-if="!form.mobile || editingMobile" v-model="draftMobile" name="mobile" type="number"
            maxlength="11" class="form-input" :disabled="!ready || saving" :focus="editingMobile"
            :placeholder="form.mobile ? '请输入新手机号' : '请输入 11 位手机号（选填）'" />
          <text v-else class="form-value">{{ form.mobile }}</text>
          <text v-if="form.mobile" class="edit-mobile" @tap="toggleMobile">{{ editingMobile ? '取消' : '修改' }}</text>
        </view>
      </view>
      <button v-if="loadFailed" class="save-button" @tap="loadProfile">重新读取资料</button>
      <button v-else class="save-button" form-type="submit" :disabled="!ready || saving">
        {{ !ready ? '正在获取资料…' : saving ? '保存中…' : onboarding ? '保存并进入首页' : '保存资料' }}
      </button>
    </form>
    <button v-if="onboarding" class="later" :disabled="saving" @tap="leaveProfile">稍后完善</button>
    <button v-else-if="wechatMini" class="logout-button" @tap="signOut">退出登录</button>
    <view class="privacy-note">资料仅用于会员身份展示与权益服务</view>
    <page-loading :active="saving || (!ready && !loadFailed)" />
  </view>
</template>

<script>
import PageHeader from '../../components/page-header/page-header.vue';
import { memberApi, passProfile, takeProfile } from '../../services/api';
import { ensureAppLogin, finishProfileGuide, logout } from '../../services/auth';
import { WECHAT_MINI } from '../../services/config';

export default {
  components: { PageHeader },
  data() {
    return {
      wechatMini: WECHAT_MINI,
      onboarding: false,
      memberId: '',
      draftAvatar: '',
      ready: false,
      loadFailed: false,
      genderLabels: ['未设置', '男', '女'],
      form: { nickname: '', avatar: '', gender: 0, birthday: '', mobile: '' },
      saving: false,
      draftMobile: '',
      editingMobile: false
    };
  },
  // 选择头像和昵称时微信可能重新触发 onShow，不能覆盖正在编辑的草稿。
  onLoad(options) {
    this.onboarding = WECHAT_MINI && options.onboarding === '1';
    const profile = takeProfile();
    if (profile) return this.applyProfile(profile);
    return this.loadProfile();
  },
  methods: {
    syncNickname(event) {
      this.form.nickname = event.detail.value;
    },
    chooseAvatar(event) {
      if (event.detail.avatarUrl) this.draftAvatar = event.detail.avatarUrl;
    },
    toggleMobile() {
      if (this.saving) return;
      this.draftMobile = '';
      this.editingMobile = !this.editingMobile;
    },
    leaveProfile() {
      if (this.onboarding) {
        finishProfileGuide(this.memberId);
        uni.switchTab({ url: '/pages/home/home', fail: () => { this.saving = false; } });
      } else if (getCurrentPages().length > 1) {
        uni.navigateBack({ fail: () => { this.saving = false; } });
      } else {
        uni.switchTab({ url: '/pages/mine/mine', fail: () => { this.saving = false; } });
      }
    },
    signOut() {
      uni.showModal({
        title: '退出登录',
        content: '确定退出当前会员账号吗？',
        success: ({ confirm }) => {
          if (confirm) logout().catch(() => uni.showToast({ title: '已清除本机登录状态', icon: 'none' }));
        }
      });
    },
    applyProfile(profile) {
      this.memberId = profile.id;
      this.form = {
        nickname: this.onboarding && profile.nickname === '微信会员' ? '' : profile.nickname || '',
        avatar: profile.avatar || '',
        gender: Math.max(0, Math.min(2, Number(profile.gender || 0))),
        birthday: profile.birthday || '',
        mobile: profile.mobile || ''
      };
      this.ready = true;
    },
    async loadProfile() {
      this.loadFailed = false;
      try {
        await ensureAppLogin();
        const profile = await memberApi.getInfo();
        this.applyProfile(profile);
      } catch (error) {
        this.loadFailed = true;
        uni.showToast({ title: error.message || '会员资料读取失败', icon: 'none' });
      }
    },
    selectGender(event) {
      this.form.gender = Number(event.detail.value || 0);
    },
    selectBirthday(event) {
      this.form.birthday = event.detail.value || '';
    },
    async saveProfile(event) {
      if (this.saving || !this.ready) return;
      const nickname = (event.detail.value.nickname ?? this.form.nickname).trim();
      if (!nickname) {
        uni.showToast({ title: '请输入昵称', icon: 'none' });
        return;
      }
      const mobile = this.form.mobile && !this.editingMobile
        ? '' : String(event.detail.value.mobile ?? this.draftMobile).trim();
      if ((mobile || this.editingMobile) && !/^1[3-9]\d{9}$/.test(mobile)) {
        uni.showToast({ title: '请输入正确的 11 位手机号', icon: 'none' });
        return;
      }
      const fields = mobile ? { nickname, mobile } : { nickname };
      this.saving = true;
      try {
        if (this.draftAvatar) {
          passProfile(await memberApi.uploadProfile(fields, this.draftAvatar));
        } else if (this.wechatMini) {
          passProfile(await memberApi.updateProfile(fields));
        } else {
          await memberApi.updateProfile({
            ...fields, avatar: this.form.avatar.trim(), gender: this.form.gender,
            birthday: this.form.birthday || null
          });
        }
        uni.showToast({ title: '资料已保存', icon: 'success' });
        this.leaveProfile();
      } catch (error) {
        uni.showToast({ title: error.message || '保存失败，请稍后重试', icon: 'none' });
        this.saving = false;
      }
    }
  }
};
</script>

<style lang="scss" scoped>
.profile-page { min-height: 100vh; padding-bottom: 50rpx; background: #f4f2ee; }
.intro { display: flex; flex-direction: column; gap: 12rpx; margin: 42rpx 32rpx 36rpx; color: #80684f; font-size: 24rpx; text-align: center; }
.welcome { color: #372a1c; font-size: 40rpx; font-weight: 700; }
.avatar-button, .later { background: transparent; font-size: 26rpx; color: #715637; line-height: 1.6; }
.avatar-button::after, .later::after { border: none; }
.avatar-button .avatar-tip { color: #93612e; font-size: 24rpx; }
.later { margin: 18rpx auto 0; padding: 14rpx; }
.profile-card { display: block; margin: 28rpx 26rpx 0; padding: 36rpx 30rpx 32rpx; border: 1rpx solid #eee5d8; border-radius: 26rpx; background: #fffdf9; box-shadow: 0 10rpx 30rpx rgba(73, 57, 39, .06); }
.avatar-preview { display: flex; align-items: center; justify-content: center; width: 126rpx; height: 126rpx; margin: 0 auto; overflow: hidden; border: 5rpx solid #f0dfc6; border-radius: 50%; background: linear-gradient(140deg, #f4e2c7, #c79b68); }
.avatar-image { width: 100%; height: 100%; }
.avatar-letter { color: #754e2b; font-size: 48rpx; font-weight: 700; }
.avatar-tip { display: block; margin-top: 12rpx; color: #96836c; font-size: 21rpx; text-align: center; }
.form-list { margin-top: 34rpx; border-top: 1rpx solid #f0e9df; }
.form-row { display: flex; align-items: center; min-height: 100rpx; border-bottom: 1rpx solid #f0e9df; }
.form-label { flex: 0 0 150rpx; color: #473c31; font-size: 25rpx; }
.form-input { flex: 1; min-width: 0; color: #342c24; font-size: 25rpx; text-align: right; }
.form-value { flex: 1; color: #796b5c; font-size: 24rpx; text-align: right; }
.edit-mobile { padding: 22rpx 0 22rpx 24rpx; color: #a76e39; font-size: 22rpx; }
.chevron { margin-left: 12rpx; color: #b29a7d; font-size: 34rpx; }
.save-button { height: 88rpx; margin-top: 42rpx; border: 0; border-radius: 999rpx; background: linear-gradient(100deg, #c9a66e, #b98a4d); color: #fff; font-size: 28rpx; line-height: 88rpx; }
.save-button::after { border: 0; }
.save-button[disabled] { opacity: .65; }
.privacy-note { margin: 22rpx 34rpx; color: #a39788; font-size: 21rpx; text-align: center; }
.logout-button { margin: 28rpx 32rpx; border-radius: 48rpx; background: #fff; color: #785831; font-size: 28rpx; }
</style>

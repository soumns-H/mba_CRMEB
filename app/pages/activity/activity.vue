<template>
  <view class="page">
    <view class="hero">
      <view class="status-bar" :style="{ height: statusBarHeight + 'px' }"></view>
      <view class="topbar">
        <view class="back" @tap="goBack" aria-label="返回"><mall-icon name="back" size="48" /></view>
        <text class="title">活动中心</text>
        <text class="refresh" @tap="loadActivities">刷新</text>
      </view>
      <text class="eyebrow">YUNHUI MEMBER ACTIVITIES</text>
      <text class="hero-title">参与活动，领取会员礼遇</text>
      <text class="hero-subtitle">签到积分、幸运抽奖与会员报名</text>
    </view>

    <view class="content">
      <view v-for="activity in activities" :key="activity.id" class="activity-card">
        <image v-if="activity.coverUrl" class="cover" :src="activity.coverUrl" mode="aspectFill" />
        <view v-else class="cover cover-default"><text>YUNHUI</text><text>MEMBER BENEFITS</text></view>
        <view class="activity-body">
          <view class="activity-meta">
            <text class="type-tag">{{ typeName(activity.activityType) }}</text>
            <text class="joined" v-if="activity.joinedToday">今日已参与</text>
            <text class="joined" v-else-if="activity.activityType !== 1">已参与 {{ activity.joinCount || 0 }} 人</text>
          </view>
          <text class="activity-title">{{ activity.title }}</text>
          <text v-if="activity.subTitle" class="activity-subtitle">{{ activity.subTitle }}</text>
          <text v-if="activity.activityType === 1" class="activity-time">每天 0 点更新 · 北京时间</text>
          <text v-else class="activity-time">{{ formatTime(activity.startTime) }} 至 {{ formatTime(activity.endTime) }}</text>
          <view class="action-row">
            <text v-if="activity.activityType === 1" class="action-button" :class="{ disabled: activity.joinedToday }" @tap="joinActivity(activity, 'signIn')">
              {{ activity.joinedToday ? '今日已签到' : '立即签到' }}
            </text>
            <text v-else-if="activity.activityType === 2" class="action-button" :class="{ disabled: activity.joinedToday }" @tap="joinActivity(activity, 'lottery')">
              {{ activity.joinedToday ? '今日已抽奖' : '立即抽奖' }}
            </text>
            <text v-else-if="activity.activityType === 3" class="action-button" :class="{ disabled: activity.joinedToday }" @tap="openRegistration(activity)">
              {{ activity.joinedToday ? '今日已报名' : '立即报名' }}
            </text>
            <text v-else class="action-button disabled">即将开放</text>
          </view>
        </view>
      </view>

      <view v-if="!loading && activities.length === 0" class="empty-state">
        <view class="empty-mark"><mall-icon name="gift" size="48" /></view>
        <text class="empty-title">暂时没有进行中的活动</text>
        <text class="empty-copy">新的会员活动上线后会在这里展示</text>
      </view>
    </view>

    <view v-if="registrationActivity" class="modal-mask" @tap="closeRegistration">
      <view class="registration-panel" @tap.stop>
        <view class="panel-heading">
          <view><text class="panel-kicker">ACTIVITY REGISTRATION</text><text class="panel-title">{{ registrationActivity.title }}</text></view>
          <view class="panel-close" @tap="closeRegistration" aria-label="关闭"><mall-icon name="close" size="36" /></view>
        </view>
        <view v-if="registrationFields.length === 0" class="no-fields">本活动无需填写资料，确认后即可报名。</view>
        <view v-for="field in registrationFields" :key="field.key" class="field-row">
          <text class="field-label">{{ field.label || field.key }}<text v-if="field.required" class="required"> *</text></text>
          <input v-model="registrationForm[field.key]" class="field-input" :type="field.type === 'number' ? 'number' : 'text'" :placeholder="field.placeholder || `请输入${field.label || field.key}`" />
        </view>
        <text class="submit-button" :class="{ disabled: submitting }" @tap="submitRegistration">{{ submitting ? '提交中…' : '确认报名' }}</text>
      </view>
    </view>
    <page-loading />
  </view>
</template>

<script>
import { activityApi, pointsApi } from '../../services/api';
import { ensureAppLogin } from '../../services/auth';

export default {
  data() {
    return {
      statusBarHeight: 20,
      activities: [],
      loading: false,
      submitting: false,
      registrationActivity: null,
      registrationFields: [],
      registrationForm: {}
    };
  },
  onLoad() {
    const systemInfo = uni.getSystemInfoSync();
    this.statusBarHeight = systemInfo.statusBarHeight || 20;
  },
  onShow() {
    this.loadActivities();
  },
  methods: {
    async loadActivities() {
      if (this.loading) return;
      this.loading = true;
      try {
        await ensureAppLogin();
        const [page, points] = await Promise.all([
          activityApi.getPage({ pageNo: 1, pageSize: 50 }), pointsApi.getAccount()
        ]);
        this.activities = [
          { id: 'daily', activityType: 1, title: '每日签到', subTitle: '签到领取 ' + points.signInPoints + ' 积分', joinedToday: points.signedToday },
          ...page.list.filter(item => (item.activityType || item.type) !== 1).map(item => ({
            ...item, title: item.title || item.name, subTitle: item.subTitle || item.summary,
            activityType: item.activityType || item.type
          }))
        ];
      } catch (error) {
        uni.showToast({ title: error.message || '活动加载失败', icon: 'none' });
      } finally {
        this.loading = false;
      }
    },
    typeName(type) {
      return ({ 1: '每日签到', 2: '幸运抽奖', 3: '会员报名', 4: '积分活动', 5: '停车活动' })[type] || '会员活动';
    },
    formatTime(value) {
      return value ? String(value).replace('T', ' ').slice(0, 16) : '';
    },
    async joinActivity(activity, action) {
      if (activity.joinedToday || activity.pending) return;
      activity.pending = true;
      try {
        const result = action === 'signIn' ? await pointsApi.signIn() : await activityApi[action](activity.id);
        activity.joinedToday = true;
        if (action === 'lottery') {
          const prize = result && result.result ? result.result.prizeName : '';
          const points = Number(result && result.pointsAmount || 0);
          uni.showModal({ title: '抽奖结果', content: points > 0 ? `${prize || '恭喜中奖'}，获得 ${points} 积分` : prize || '谢谢参与', showCancel: false });
        } else {
          const points = Number(result && result.pointsAmount || 0);
          uni.showToast({ title: points > 0 ? '签到成功 +' + points : '今日已签到', icon: 'none' });
        }
      } catch (error) {
        uni.showToast({ title: error.message || '参与失败，请稍后重试', icon: 'none' });
      } finally {
        activity.pending = false;
      }
    },
    async openRegistration(activity) {
      if (activity.joinedToday) return;
      try {
        const detail = await activityApi.getDetail(activity.activityNo);
        const fields = detail && detail.config && Array.isArray(detail.config.formFields) ? detail.config.formFields : [];
        this.registrationFields = fields.map((field) => ({ ...field, key: field.key || field.name })).filter((field) => field.key);
        this.registrationForm = {};
        this.registrationActivity = activity;
      } catch (error) {
        uni.showToast({ title: error.message || '活动信息加载失败', icon: 'none' });
      }
    },
    async submitRegistration() {
      if (!this.registrationActivity || this.submitting) return;
      const formData = { ...this.registrationForm };
      const missing = this.registrationFields.find((field) => field.required && (formData[field.key] == null || String(formData[field.key]).trim() === ''));
      if (missing) {
        uni.showToast({ title: `请填写${missing.label || missing.key}`, icon: 'none' });
        return;
      }
      this.submitting = true;
      try {
        await activityApi.register(this.registrationActivity.id, formData);
        this.registrationActivity.joinedToday = true;
        uni.showToast({ title: '报名成功', icon: 'success' });
        this.closeRegistration();
      } catch (error) {
        uni.showToast({ title: error.message || '报名失败，请稍后重试', icon: 'none' });
      } finally {
        this.submitting = false;
      }
    },
    closeRegistration() {
      if (this.submitting) return;
      this.registrationActivity = null;
      this.registrationFields = [];
      this.registrationForm = {};
    },
    goBack() {
      const pages = getCurrentPages();
      if (pages.length > 1) uni.navigateBack();
      else uni.switchTab({ url: '/pages/home/home' });
    }
  }
};
</script>

<style lang="scss" scoped>
.page { min-height: 100vh; background: #f6f4f0; color: #332d26; }
.hero { padding: 0 34rpx 44rpx; background: linear-gradient(145deg, #faf6ee, #ead8b8); border-radius: 0 0 36rpx 36rpx; }
.status-bar { width: 100%; }
.topbar { display: flex; align-items: center; justify-content: center; height: 78rpx; position: relative; }
.back { position: absolute; left: 0; font-size: 52rpx; line-height: 1; color: #634f39; }
.title { font-size: 34rpx; font-weight: 700; }
.refresh { position: absolute; right: 0; font-size: 24rpx; color: #94724b; }
.eyebrow { display: block; margin-top: 26rpx; color: #a77a43; font-size: 18rpx; letter-spacing: 3rpx; }
.hero-title { display: block; margin-top: 12rpx; font-size: 38rpx; font-weight: 700; }
.hero-subtitle { display: block; margin-top: 10rpx; color: #786a59; font-size: 24rpx; }
.content { padding: 24rpx 28rpx 50rpx; }
.activity-card { overflow: hidden; margin-bottom: 22rpx; border-radius: 24rpx; background: #fff; box-shadow: 0 8rpx 22rpx rgba(77, 59, 37, .07); }
.cover { display: block; width: 100%; height: 230rpx; }
.cover-default { display: flex; flex-direction: column; justify-content: center; padding-left: 32rpx; box-sizing: border-box; background: linear-gradient(120deg, #d6b476, #f6ead5 62%, #c89b5b); color: #6d4c28; font-size: 38rpx; font-weight: 700; letter-spacing: 3rpx; }
.cover-default text + text { margin-top: 8rpx; font-size: 17rpx; letter-spacing: 4rpx; }
.activity-body { padding: 24rpx 26rpx 26rpx; }
.activity-meta { display: flex; align-items: center; justify-content: space-between; }
.type-tag { padding: 7rpx 15rpx; border-radius: 99rpx; background: #f7eee0; color: #9b6d3a; font-size: 20rpx; }
.joined { color: #9a9085; font-size: 20rpx; }
.activity-title { display: block; margin-top: 16rpx; font-size: 31rpx; font-weight: 700; }
.activity-subtitle { display: block; margin-top: 8rpx; color: #756b60; font-size: 23rpx; }
.activity-time { display: block; margin-top: 14rpx; color: #a29a91; font-size: 20rpx; }
.action-row { display: flex; justify-content: flex-end; margin-top: 20rpx; }
.action-button, .submit-button { padding: 14rpx 34rpx; border-radius: 99rpx; background: linear-gradient(135deg, #c8a76c, #a87d43); color: #fff; font-size: 23rpx; font-weight: 600; }
.action-button.disabled, .submit-button.disabled { opacity: .48; }
.empty-state { display: flex; flex-direction: column; align-items: center; padding: 210rpx 0; color: #9e9388; }
.empty-mark { display: flex; align-items: center; justify-content: center; width: 108rpx; height: 108rpx; border-radius: 50%; background: #efe6d8; color: #b48c56; font-size: 48rpx; }
.empty-title { margin-top: 25rpx; color: #64594e; font-size: 28rpx; font-weight: 600; }
.empty-copy { margin-top: 12rpx; color: #a29a91; font-size: 22rpx; text-align: center; }
.modal-mask { position: fixed; inset: 0; z-index: 10; display: flex; align-items: flex-end; background: rgba(28, 24, 20, .45); }
.registration-panel { width: 100%; padding: 34rpx 32rpx calc(34rpx + env(safe-area-inset-bottom)); box-sizing: border-box; border-radius: 30rpx 30rpx 0 0; background: #fffdf9; }
.panel-heading { display: flex; align-items: center; justify-content: space-between; margin-bottom: 26rpx; }
.panel-heading view { display: flex; flex-direction: column; }
.panel-kicker { color: #b38b55; font-size: 17rpx; letter-spacing: 2rpx; }
.panel-title { margin-top: 7rpx; font-size: 30rpx; font-weight: 700; }
.panel-close { color: #8d8175; font-size: 48rpx; line-height: 1; }
.field-row { margin-bottom: 20rpx; }
.field-label { display: block; margin-bottom: 10rpx; color: #66594b; font-size: 23rpx; }
.required { color: #bd5a36; }
.field-input { height: 78rpx; padding: 0 20rpx; border: 1rpx solid #e6ded3; border-radius: 14rpx; background: #fff; font-size: 24rpx; }
.no-fields { margin: 36rpx 0; color: #7e7368; font-size: 24rpx; text-align: center; }
.submit-button { display: block; margin-top: 28rpx; text-align: center; }
</style>

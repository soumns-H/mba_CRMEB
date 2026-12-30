<template>
  <view class="page-header" :style="{ backgroundColor: backgroundColor, color: textColor }">
    <view class="status-space" :style="{ height: statusBarHeight + 'px' }"></view>
    <view class="nav-row">
      <view class="left-space" :style="{ width: rightSafeWidth + 'px' }" @tap="goBack">
        <view v-if="showBack" class="back-arrow" aria-label="返回"><mall-icon name="back" size="48" /></view>
      </view>
      <text class="nav-title">{{ title }}</text>
      <view class="right-space" :style="{ width: rightSafeWidth + 'px' }"></view>
    </view>
  </view>
</template>

<script>
export default {
  props: {
    title: { type: String, required: true },
    backgroundColor: { type: String, default: '#fffdfa' },
    textColor: { type: String, default: '#29231d' },
    showBack: { type: Boolean, default: true },
    fallbackUrl: { type: String, default: '/pages/parking/parking' }
  },
  data() {
    return { statusBarHeight: 20, rightSafeWidth: 96 };
  },
  created() {
    const systemInfo = uni.getSystemInfoSync();
    this.statusBarHeight = systemInfo.statusBarHeight || 20;

    if (typeof wx !== 'undefined' && typeof wx.getMenuButtonBoundingClientRect === 'function') {
      const menuRect = wx.getMenuButtonBoundingClientRect();
      if (menuRect && menuRect.left && systemInfo.windowWidth) {
        this.rightSafeWidth = Math.max(88, systemInfo.windowWidth - menuRect.left + 10);
      }
    }
  },
  methods: {
    goBack() {
      if (!this.showBack) return;
      const pages = getCurrentPages();
      if (pages.length > 1) uni.navigateBack();
      else uni.switchTab({ url: this.fallbackUrl });
    }
  }
};
</script>

<style lang="scss" scoped>
.page-header { width: 100%; }
.status-space { width: 100%; }
.nav-row { display: flex; align-items: center; height: 44px; box-sizing: border-box; }
.left-space { position: relative; display: flex; flex: 0 0 auto; align-items: center; justify-content: flex-start; height: 100%; box-sizing: border-box; }
.back-arrow { position: absolute; left: 8px; display: flex; align-items: center; justify-content: center; width: 32px; height: 40px; color: inherit; font-size: 38px; line-height: 1; }
.nav-title { flex: 1; min-width: 0; overflow: hidden; color: inherit; font-size: 17px; font-weight: 600; text-align: center; text-overflow: ellipsis; white-space: nowrap; }
.right-space { flex: 0 0 auto; height: 100%; }
</style>

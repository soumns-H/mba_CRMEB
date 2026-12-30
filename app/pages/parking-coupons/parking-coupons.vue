<template>
  <view class="page parking-coupons-page">
    <PageHeader title="停车券" background-color="#FFFDFA" fallback-url="/pages/parking/parking" />
    <view class="status-tabs">
      <view v-for="tab in tabs" :key="tab.key" class="status-tab" :class="{ active: selectedTab === tab.key }" @tap="selectedTab = tab.key">{{ tab.label }}</view>
    </view>

    <view class="empty-state" :class="selectedTab !== 'unused' ? 'enter-right' : 'enter-left'">
      <view class="empty-art">
        <view class="skyline building-one"></view><view class="skyline building-two"></view><view class="skyline building-three"></view>
        <view class="ticket-back"></view>
        <view class="parking-ticket"><view class="ticket-loop"></view><text>★</text></view>
        <view class="ticket-spark spark-one">＋</view><view class="ticket-spark spark-two">○</view><view class="ticket-shadow"></view>
      </view>
      <text class="empty-title">{{ emptyTitle }}</text>
      <text class="empty-hint">停车优惠会在领取后显示在这里</text>
      <view class="browse-button" @tap="goCoupons">去领停车券</view>
    </view>
    <page-loading />
  </view>
</template>

<script>
import { openCoupons } from '../../services/couponNavigation';
import PageHeader from '../../components/page-header/page-header.vue';

export default {
  components: { PageHeader },
  data() {
    return {
      selectedTab: 'unused',
      tabs: [
        { key: 'unused', label: '未使用' },
        { key: 'used', label: '已使用' },
        { key: 'expired', label: '已过期' }
      ]
    };
  },
  computed: {
    emptyTitle() {
      return this.selectedTab === 'unused' ? '更多停车礼遇在路上' : this.selectedTab === 'used' ? '还没有使用记录' : '暂无已过期停车券';
    }
  },
  methods: {
    goCoupons() {
      openCoupons();
    }
  }
};
</script>

<style lang="scss" scoped>
.parking-coupons-page { min-height: 100vh; background: #fff; }
.status-tabs { display: flex; align-items: center; justify-content: space-around; height: 96rpx; padding: 0 20rpx; background: #fff; }
.status-tab { position: relative; display: flex; align-items: center; justify-content: center; height: 100%; min-width: 150rpx; color: #3e3934; font-size: 26rpx; }
.status-tab.active { color: #b48a51; font-weight: 600; }
.status-tab.active::after { position: absolute; bottom: 20rpx; width: 44rpx; height: 5rpx; border-radius: 99rpx; background: #c5a46b; content: ''; }
.empty-state { display: flex; flex-direction: column; align-items: center; padding-top: 350rpx; }
.empty-art { position: relative; width: 350rpx; height: 300rpx; }
.skyline { position: absolute; bottom: 34rpx; background: #f6f2eb; }
.building-one { left: 28rpx; width: 62rpx; height: 150rpx; }.building-two { left: 108rpx; width: 54rpx; height: 136rpx; }.building-three { right: 38rpx; width: 82rpx; height: 190rpx; clip-path: polygon(50% 0,100% 24%,100% 100%,0 100%,0 24%); }
.ticket-back { position: absolute; left: 106rpx; bottom: 57rpx; width: 120rpx; height: 150rpx; transform: rotate(-18deg); border-radius: 18rpx; background: #f7e7c8; }
.parking-ticket { position: absolute; z-index: 2; left: 112rpx; bottom: 72rpx; display: flex; align-items: center; justify-content: center; width: 116rpx; height: 154rpx; transform: rotate(5deg); border: 7rpx solid #c3a164; border-radius: 18rpx; background: #c3a164; color: #fff7e8; font-size: 44rpx; box-shadow: 0 8rpx 12rpx rgba(104,81,43,.11); }
.ticket-loop { position: absolute; top: -26rpx; left: 43rpx; width: 30rpx; height: 44rpx; border: 5rpx solid #c3a164; border-bottom-color: transparent; border-radius: 50%; }
.ticket-spark { position: absolute; z-index: 3; color: #bf9c5d; font-size: 29rpx; font-weight: 600; }.spark-one { left: 20rpx; bottom: 66rpx; }.spark-two { right: 18rpx; bottom: 112rpx; }
.ticket-shadow { position: absolute; bottom: 23rpx; left: 105rpx; width: 142rpx; height: 27rpx; border-radius: 50%; background: #f0eade; }
.empty-title { margin-top: 22rpx; color: #b1aaa1; font-size: 25rpx; }
.empty-hint { margin-top: 10rpx; color: #c0b9af; font-size: 20rpx; }
.browse-button { margin-top: 28rpx; padding: 12rpx 30rpx; border: 1rpx solid #d6c29d; border-radius: 999rpx; color: #a0804e; font-size: 21rpx; }
</style>

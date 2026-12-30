<template>
  <view class="page invoice-page">
    <PageHeader title="停车开票" background-color="#E9D5B0" fallback-url="/pages/parking/parking" />
    <view class="invoice-header">
      <view class="location-pill"><text class="pin">●</text><text>云汇广场停车场</text></view>
      <view class="invoice-action" @tap="startInvoice">开发票</view>
      <text class="invoice-hint">开具停车费电子发票，信息可保存下次使用</text>
      <view class="title-entry" @tap="editTitle">
        <text>{{ invoiceTitle || '添加发票抬头' }}</text><text class="chevron"><text class="nav-next"></text></text>
      </view>
    </view>

    <view class="tab-row">
      <view class="invoice-tab" :class="{ active: activeTab === 'available' }" @tap="activeTab = 'available'">可开票订单</view>
      <view class="invoice-tab" :class="{ active: activeTab === 'issued' }" @tap="activeTab = 'issued'">已开票订单</view>
    </view>

    <view class="empty-wrap" :class="activeTab === 'issued' ? 'enter-right' : 'enter-left'">
      <view class="empty-art">
        <view class="building building-left"></view><view class="building building-mid"></view><view class="building building-right"></view>
        <view class="art-plus plus-one">＋</view><view class="art-plus plus-two">＋</view>
        <view class="clipboard">
          <view class="clip-top"></view>
          <view class="paper-line"><view class="paper-box"></view><view class="paper-stroke"></view></view>
          <view class="paper-line"><view class="paper-box"></view><view class="paper-stroke"></view></view>
          <view class="paper-line"><view class="paper-box"></view><view class="paper-stroke"></view></view>
        </view>
        <view class="art-shadow"></view>
      </view>
      <text class="empty-title">{{ activeTab === 'available' ? '暂无可开票记录' : '暂无已开票记录' }}</text>
      <text class="empty-desc">完成停车缴费后，可在这里申请开票</text>
    </view>
    <page-loading />
  </view>
</template>

<script>
import PageHeader from '../../components/page-header/page-header.vue';

export default {
  components: { PageHeader },
  data() {
    return { activeTab: 'available', invoiceTitle: '' };
  },
  onShow() {
    this.invoiceTitle = uni.getStorageSync('mall_invoice_title') || '';
  },
  methods: {
    editTitle() {
      uni.showModal({
        title: '发票抬头',
        editable: true,
        placeholderText: '请输入个人或单位名称',
        content: this.invoiceTitle,
        success: (res) => {
          if (res.confirm && res.content && res.content.trim()) {
            this.invoiceTitle = res.content.trim();
            uni.setStorageSync('mall_invoice_title', this.invoiceTitle);
          }
        }
      });
    },
    startInvoice() {
      if (!this.invoiceTitle) {
        this.editTitle();
        return;
      }
      uni.showToast({ title: '暂无可开票订单', icon: 'none' });
    }
  }
};
</script>

<style lang="scss" scoped>
.invoice-page { min-height: 100vh; background: #f5f4f1; }
.invoice-header { position: relative; padding: 18rpx 34rpx 28rpx; background: linear-gradient(155deg, #e9d8b9 0%, #d9c093 58%, #f5ead7 100%); }
.location-pill { display: inline-flex; align-items: center; padding: 12rpx 20rpx; border-radius: 999rpx; background: rgba(255,255,255,.78); color: #514334; font-size: 22rpx; }
.pin { margin-right: 10rpx; color: #96734d; font-size: 19rpx; }
.invoice-action { position: absolute; top: 20rpx; right: 34rpx; padding: 10rpx 24rpx; border-radius: 999rpx; background: #c4a368; color: #fff; font-size: 22rpx; font-weight: 600; }
.invoice-hint { display: block; margin: 18rpx 18rpx 16rpx; color: #4c4033; font-size: 23rpx; }
.title-entry { display: flex; align-items: center; justify-content: space-between; height: 88rpx; padding: 0 28rpx; border-radius: 20rpx; background: #fff; color: #493f34; font-size: 25rpx; }
.chevron { color: #9b8d7d; font-size: 38rpx; }
.tab-row { display: flex; justify-content: center; height: 88rpx; background: #fff; }
.invoice-tab { position: relative; display: flex; align-items: center; justify-content: center; width: 42%; color: #554a3f; font-size: 26rpx; }
.invoice-tab.active { color: #b58a50; font-weight: 700; }
.invoice-tab.active::after { position: absolute; bottom: 8rpx; width: 76rpx; height: 6rpx; border-radius: 999rpx; background: #c6a56b; content: ''; }
.empty-wrap { display: flex; flex-direction: column; align-items: center; padding-top: 185rpx; }
.empty-art { position: relative; width: 360rpx; height: 390rpx; }
.building { position: absolute; bottom: 32rpx; background: #ede9e2; opacity: .88; }
.building-left { left: 42rpx; width: 62rpx; height: 215rpx; }
.building-mid { left: 126rpx; width: 56rpx; height: 190rpx; }
.building-right { right: 38rpx; width: 88rpx; height: 255rpx; clip-path: polygon(50% 0, 100% 18%, 100% 100%, 0 100%, 0 18%); }
.clipboard { position: absolute; z-index: 2; left: 100rpx; bottom: 70rpx; width: 162rpx; height: 218rpx; padding: 38rpx 20rpx 20rpx; border: 12rpx solid #c1a061; border-radius: 18rpx; background: #fffdf8; box-shadow: 0 12rpx 18rpx rgba(128,103,60,.09); }
.clip-top { position: absolute; top: -22rpx; left: 45rpx; width: 54rpx; height: 28rpx; border-radius: 8rpx 8rpx 2rpx 2rpx; background: #c1a061; }
.paper-line { display: flex; align-items: center; margin-bottom: 23rpx; }
.paper-box { width: 24rpx; height: 24rpx; border-radius: 6rpx; background: #f2eadb; }
.paper-stroke { width: 68rpx; height: 9rpx; margin-left: 14rpx; border-radius: 99rpx; background: #efe8dc; }
.art-plus { position: absolute; z-index: 3; color: #c1a061; font-size: 38rpx; font-weight: 700; }
.plus-one { left: 30rpx; bottom: 108rpx; }.plus-two { right: 16rpx; bottom: 196rpx; font-size: 28rpx; }
.art-shadow { position: absolute; bottom: 18rpx; left: 105rpx; width: 158rpx; height: 34rpx; border-radius: 50%; background: #eae3d7; }
.empty-title { margin-top: 20rpx; color: #908477; font-size: 26rpx; }
.empty-desc { margin-top: 10rpx; color: #b0a69b; font-size: 21rpx; }
</style>

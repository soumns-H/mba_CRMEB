<template>
  <view class="page parking-page">
    <PageHeader title="停车缴费" background-color="#E9D5B0" :show-back="false" />
    <view class="parking-backdrop">
      <view class="gold-line line-a"></view><view class="gold-line line-b"></view>
      <view class="parking-location-row">
        <view class="location-pill"><text class="pin">●</text><text>云汇广场 · 停车场</text></view>
        <text class="rules-link" @tap="showRules">收费规则</text>
      </view>
    </view>

    <view class="tab-body" :class="[motion, { 'motion-pending': !motionReady }]">
      <view class="parking-card">
        <text class="space-label">剩余车位</text>
        <text class="space-count">{{ remainingSpaces }}</text>
        <view class="plate-heading">
          <text>我的车牌</text>
          <text class="manage-link" @tap="managePlates">{{ plateNo ? '切换车牌' : '绑定车牌' }} <text class="nav-next"></text></text>
        </view>
        <view class="plate-input-wrap">
          <input v-model="plateNo" class="plate-input" placeholder="输入车牌号查询" placeholder-class="plate-placeholder" maxlength="10" @confirm="queryParkingFee" />
          <view v-if="plateNo" class="clear-input" @tap="plateNo = ''" aria-label="关闭"><mall-icon name="close" size="36" /></view>
        </view>
      </view>

      <view class="query-button" @tap="queryParkingFee">查询缴费</view>
      <view class="parking-note">
        <text>使用会员权益、积分或停车券优惠，请先绑定车牌</text>
        <text class="note-small">绑定车牌后可查询本人支付的停车缴费记录</text>
      </view>

      <view class="service-section">
        <text class="service-heading">其他服务</text>
        <view class="service-row">
          <view class="service-item" @tap="openInvoices">
            <view class="service-icon"><mall-icon name="invoice" size="44" /></view>
            <text>停车开票</text>
          </view>
          <view class="service-item" @tap="openParkingCoupons">
            <view class="service-icon"><mall-icon name="parking-coupon" size="44" /></view>
            <text>停车券</text>
          </view>
        </view>
      </view>

      <view class="benefit-banner" @tap="goMemberBenefits">
        <view class="banner-shine shine-a"></view><view class="banner-shine shine-b"></view>
        <text class="banner-title">会员权益 · 停车礼遇</text>
        <text class="banner-subtitle">绑定车牌，查看可用优惠</text>
        <view class="tier-row"><text>银卡会员 · 专属停车优惠</text><text>金卡会员 · 更多礼遇</text></view>
        <view class="banner-foot">优惠次数及规则以会员中心展示为准　查看权益 <text class="nav-next"></text></view>
      </view>

      <view v-if="showResult" class="fee-panel">
        <view class="fee-head"><text>待缴账单</text><text class="demo-tag">演示数据</text></view>
        <view class="fee-line"><text>{{ plateNo }} · B2 停车场</text><text>¥{{ baseFee.toFixed(2) }}</text></view>
        <view class="fee-line" @tap="toggle('member')">
          <text>会员停车礼遇</text>
          <view class="fee-right"><text class="minus">-¥6.00</text><view class="check" :class="{ on: discounts.member }"></view></view>
        </view>
        <view class="fee-line" @tap="toggle('coupon')">
          <text>停车优惠券</text>
          <view class="fee-right"><text class="minus">-¥5.00</text><view class="check" :class="{ on: discounts.coupon }"></view></view>
        </view>
        <view class="fee-line total"><text>应付金额</text><text class="total-amount">¥{{ payable.toFixed(2) }}</text></view>
      </view>
    </view>
    <view v-if="showResult" class="pay-bar">
      <view class="pay-meta"><text class="pay-label">应付金额</text><text class="pay-amount">¥{{ payable.toFixed(2) }}</text></view>
      <view class="pay-button" @tap="pay">确认支付</view>
    </view>
    <page-loading />
  </view>
</template>

<script>
import { startTabMotion, tabMotion } from '../../services/pageFeedback';
import { parkingApi } from '../../services/api';
import PageHeader from '../../components/page-header/page-header.vue';

export default {
  components: { PageHeader },
  data() {
    return {
      motion: '',
      motionReady: false,
      remainingSpaces: 2585,
      plateNo: '',
      baseFee: 15,
      showResult: false,
      discounts: { member: true, coupon: true }
    };
  },
  computed: {
    payable() {
      return Math.max(0, this.baseFee - (this.discounts.member ? 6 : 0) - (this.discounts.coupon ? 5 : 0));
    }
  },
  onReady: startTabMotion,
  onHide() { this.motion = ''; },
  onShow() {
    this.motion = tabMotion(1);
    const selected = uni.getStorageSync('parking_selected_plate');
    if (selected !== this.plateNo) this.showResult = false;
    this.plateNo = selected || '';
  },
  onLoad() {
    console.info('[parking] 停车页面使用静态示例数据；接口定义见 services/api.js', parkingApi);
  },
  methods: {
    managePlates() {
      uni.navigateTo({ url: '/pages/bind-plate/bind-plate' });
    },
    queryParkingFee() {
      this.plateNo = this.plateNo.trim().toUpperCase();
      if (!this.plateNo) {
        this.managePlates();
        return;
      }
      this.showResult = true;
    },
    toggle(key) {
      this.discounts[key] = !this.discounts[key];
    },
    openInvoices() {
      uni.navigateTo({ url: '/pages/invoices/invoices' });
    },
    openParkingCoupons() {
      uni.navigateTo({ url: '/pages/parking-coupons/parking-coupons' });
    },
    goMember() {
      uni.navigateTo({ url: '/pages/member/member' });
    },
    goMemberBenefits() {
      uni.navigateTo({ url: '/pages/member-benefits/member-benefits' });
    },
    showRules() {
      uni.showModal({ title: '停车收费规则', content: '收费标准、免费时长及会员优惠以停车场现场公示为准。', showCancel: false });
    },
    pay() {
      uni.showModal({
        title: '确认支付',
        content: `当前为账单演示，金额 ¥${this.payable.toFixed(2)}，暂不支持在线支付。`,
        confirmText: '知道了',
        showCancel: false
      });
    }
  }
};
</script>

<style lang="scss" scoped>
.parking-page { min-height: 100vh; padding: 0 0 180rpx; background: #f5f4f1; }
.parking-backdrop { position: relative; height: 110rpx; padding: 14rpx 24rpx 0; background: linear-gradient(145deg, #e5cfaa, #d4b77f 58%, #efe1c8); overflow: hidden; }
.gold-line { position: absolute; right: -100rpx; width: 900rpx; height: 60rpx; transform: rotate(-12deg); border-top: 2rpx solid rgba(255,255,255,.56); border-radius: 50%; }
.line-a { top: 12rpx; }.line-b { top: 42rpx; right: -140rpx; opacity: .65; }
.parking-location-row { position: relative; z-index: 1; display: flex; align-items: center; justify-content: space-between; }
.location-pill, .rules-link { display: flex; align-items: center; padding: 12rpx 20rpx; border-radius: 999rpx; background: rgba(255,255,255,.78); color: #45382a; font-size: 23rpx; }
.pin { margin-right: 10rpx; color: #9a7448; font-size: 19rpx; }
.rules-link { padding: 12rpx 24rpx; color: #87653f; }
.parking-card { position: relative; z-index: 2; margin: -4rpx 24rpx 0; padding: 32rpx 30rpx 30rpx; border: 1rpx solid rgba(255,255,255,.9); border-radius: 30rpx; background: linear-gradient(180deg, #fffdf9 0%, #fff 48%); box-shadow: 0 8rpx 26rpx rgba(91,70,43,.08); }
.space-label { color: #51483f; font-size: 28rpx; font-weight: 600; }
.space-count { display: block; margin: 20rpx 0 54rpx; color: #c68143; font-size: 76rpx; font-weight: 700; line-height: 1; text-align: center; }
.plate-heading { display: flex; align-items: center; justify-content: space-between; color: #51483f; font-size: 28rpx; font-weight: 600; }
.manage-link { color: #a87445; font-size: 25rpx; font-weight: 500; }
.plate-input-wrap { display: flex; align-items: center; height: 92rpx; margin-top: 22rpx; padding: 0 20rpx; border: 1rpx solid #c99467; border-radius: 10rpx; background: #fcfaf7; }
.plate-input { flex: 1; height: 100%; color: #362c23; font-size: 30rpx; letter-spacing: 2rpx; }
.plate-placeholder { color: #b2a69a; font-size: 25rpx; letter-spacing: 0; }
.clear-input { padding: 10rpx; color: #a99c8e; font-size: 36rpx; }
.query-button { display: flex; align-items: center; justify-content: center; height: 80rpx; margin: 38rpx 54rpx 0; border-radius: 999rpx; background: linear-gradient(135deg, #cba968, #b99455); color: #fff; font-size: 30rpx; font-weight: 700; box-shadow: 0 8rpx 20rpx rgba(165,128,66,.18); }
.parking-note { display: flex; flex-direction: column; align-items: center; margin: 28rpx 24rpx 0; color: #786c60; font-size: 23rpx; text-align: center; }
.note-small { margin-top: 8rpx; color: #a1968a; font-size: 20rpx; }
.service-section { margin: 54rpx 54rpx 0; }
.service-heading { color: #44392e; font-size: 28rpx; font-weight: 600; }
.service-row { display: flex; margin-top: 26rpx; }
.service-item { display: flex; flex-direction: column; align-items: center; width: 130rpx; margin-right: 82rpx; color: #51483f; font-size: 22rpx; }
.service-icon { position: relative; display: flex; align-items: center; justify-content: center; width: 78rpx; height: 78rpx; margin-bottom: 10rpx; border-radius: 50%; background: #fff; color: #9b7750; box-shadow: 0 4rpx 12rpx rgba(91,70,43,.06); }
.benefit-banner { position: relative; display: flex; flex-direction: column; margin: 62rpx 24rpx 0; padding: 24rpx 24rpx 0; border: 1rpx solid #e9d3af; border-radius: 22rpx; background: linear-gradient(110deg, #fffaf2, #f2e1c7 50%, #fff9ee); overflow: hidden; color: #a96436; }
.banner-shine { position: absolute; top: -30rpx; width: 3rpx; height: 220rpx; transform: rotate(32deg); background: rgba(205,161,97,.45); }
.shine-a { right: 50rpx; }.shine-b { right: 92rpx; opacity: .5; }
.banner-title { position: relative; font-size: 29rpx; font-weight: 700; letter-spacing: 1rpx; }
.banner-subtitle { position: relative; margin-top: 8rpx; color: #8d765c; font-size: 21rpx; }
.tier-row { position: relative; display: flex; justify-content: space-between; margin-top: 18rpx; padding: 12rpx 8rpx; border: 1rpx solid #d4b68b; border-radius: 999rpx; color: #946a43; font-size: 18rpx; }
.banner-foot { position: relative; margin: 18rpx -24rpx 0; padding: 10rpx; background: rgba(177,128,81,.56); color: #fffdf8; font-size: 18rpx; text-align: center; }
.fee-panel { margin: 28rpx 24rpx 0; padding: 8rpx 28rpx; border-radius: 24rpx; background: #fff; box-shadow: 0 8rpx 22rpx rgba(91,70,43,.06); }
.fee-head { display: flex; align-items: center; justify-content: space-between; padding: 20rpx 0; color: #45392e; font-size: 28rpx; font-weight: 600; }
.demo-tag { padding: 5rpx 12rpx; border-radius: 8rpx; background: #f5eee3; color: #9a7955; font-size: 18rpx; font-weight: 400; }
.fee-line { display: flex; align-items: center; justify-content: space-between; padding: 20rpx 0; border-top: 1rpx solid #f0ebe4; color: #63574b; font-size: 23rpx; }
.fee-right { display: flex; align-items: center; }.minus { margin-right: 12rpx; color: #9b805e; }
.check { width: 28rpx; height: 28rpx; border: 2rpx solid #cbbda9; border-radius: 50%; }.check.on { border-color: #b99455; background: #b99455; }
.fee-line.total { color: #45392e; font-size: 27rpx; font-weight: 600; }.total-amount { color: #a76e39; font-size: 34rpx; }
.pay-bar { position: fixed; right: 0; bottom: 100rpx; left: 0; z-index: 5; display: flex; align-items: center; justify-content: space-between; padding: 18rpx 30rpx; border-top: 1rpx solid #eee7dc; background: #fffdf9; }
.pay-meta { display: flex; flex-direction: column; }.pay-label { color: #9b8d7c; font-size: 19rpx; }.pay-amount { color: #a76e39; font-size: 38rpx; font-weight: 700; }
.pay-button { padding: 20rpx 66rpx; border-radius: 999rpx; background: linear-gradient(135deg, #cba968, #b99455); color: #fff; font-size: 26rpx; font-weight: 700; }
</style>

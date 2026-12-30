<template>
  <view class="page">
    <view class="hero">
      <view class="status-bar" :style="{ height: statusBarHeight + 'px' }"></view>
      <view class="hero-top">
        <view class="back-button" @tap="goBack" aria-label="返回"><mall-icon name="back" size="48" /></view>
        <text class="hero-title">会员中心</text>
      </view>
      <view class="profile">
        <image v-if="member.avatar" class="avatar" mode="aspectFill" :src="member.avatar" />
        <view v-else class="avatar">{{ member.nickname.slice(0, 1) || '会' }}</view>
        <view class="profile-meta">
          <view class="name-row">
            <text class="name">{{ member.nickname }}</text>
            <text class="level"><text v-if="member.levelCode" class="lv-prefix">LV</text>{{ member.levelId }} {{ member.levelName }}</text>
          </view>
          <text class="sub">会员号 {{ member.memberNo }}</text>
        </view>
        <view class="sign-btn" @tap="goMemberBenefits">查看权益</view>
      </view>
    </view>

    <view class="member-card">
      <view class="card-top">
        <text class="card-brand">云汇广场 <text class="gold">MEMBER</text></text>
        <text class="card-tag">{{ cardOpened ? member.progressHint : '会员卡未开通' }}</text>
      </view>
      <text class="card-no">{{ cardOpened ? member.cardNo : '开通会员卡，领取专属权益' }}</text>
      <view class="card-actions">
        <view v-if="cardOpened" class="card-btn gold" @tap="showCode">出示会员码</view>
        <view v-else class="card-btn gold" @tap="openCard">立即开卡</view>
        <view class="card-btn ghost" :class="{ disabled: signedToday || signInLoading }" @tap="signIn">{{ signedToday ? '今日已签到' : reward ? '签到 +' + reward : '每日签到' }}</view>
        <view v-if="cardOpened" class="card-btn ghost" @tap="copyCardNo">复制会员号</view>
      </view>
      <text class="card-hint">{{ cardOpened ? '会员码每 60 秒更新，请在商户核销时出示' : '开卡后可查看会员码和等级权益' }}</text>
    </view>

    <!-- 资产入口 -->
    <view class="assets">
      <view class="asset" @tap="goPointsRecords">
        <text class="asset-value">{{ member.points }}</text><text class="asset-label">可用积分 <text class="nav-next"></text></text>
      </view>
      <view class="asset" @tap="goCoupons">
        <text class="asset-value">{{ member.couponCount }}</text><text class="asset-label">优惠券 <text class="nav-next"></text></text>
      </view>
      <view class="asset" @tap="goParking">
        <text class="asset-value">{{ member.parkingPendingCount }}</text><text class="asset-label">停车记录 <text class="nav-next"></text></text>
      </view>
    </view>

    <view class="section-title"><text>{{ member.levelName }}权益</text><text class="muted more" @tap="goMemberBenefits">查看全部 <text class="nav-next"></text></text></view>
    <view class="benefit-list">
      <view class="benefit" @tap="goMemberBenefits">
        <view class="benefit-icon"><mall-icon name="membership" size="40" /></view>
        <view class="benefit-body">
          <text class="benefit-name">签到 {{ member.rateText }} 积分 · {{ member.discountText }}</text>
          <text class="benefit-desc perk-summary">{{ member.benefits[0] || '查看各等级门槛与专属权益' }}</text>
        </view>
        <text class="benefit-tag">详情 <text class="nav-next"></text></text>
      </view>
      <view class="benefit" @tap="signIn">
        <view class="benefit-icon"><mall-icon name="signin" size="40" /></view>
        <view class="benefit-body"><text class="benefit-name">每日签到</text>
          <text class="benefit-desc">{{ reward ? '每日可获得 ' + reward + ' 积分，计入升级进度' : '签到积分计入升级进度' }}</text></view>
        <text class="benefit-tag">{{ signedToday ? '已签到' : '去签到' }}</text>
      </view>
      <view class="benefit" @tap="goOffers">
        <view class="benefit-icon"><mall-icon name="coupon" size="40" /></view>
        <view class="benefit-body"><text class="benefit-name">领券中心</text>
          <text class="benefit-desc">查看可领取的会员优惠券</text></view>
        <text class="benefit-tag">去领券 <text class="nav-next"></text></text>
      </view>
    </view>

    <view class="cell-group">
      <view class="cell" @tap="goPointsRecords"><text>积分明细</text><text class="muted">累计获得 {{ member.totalEarned }} <text class="nav-next"></text></text></view>
      <view class="cell" @tap="goCoupons"><text>我的优惠券</text><text class="muted">{{ member.couponCount }} 张可用 <text class="nav-next"></text></text></view>
      <view class="cell" @tap="goParking"><text>停车记录</text><text class="muted">{{ member.parkingPendingCount }} 笔待缴 <text class="nav-next"></text></text></view>
      <view class="cell" @tap="goMallOrders"><text>我的兑换</text><text class="muted">查看积分商城订单 <text class="nav-next"></text></text></view>
    </view>

    <page-loading :active="loading" />
  </view>
</template>

<script>
import { membership } from '../../services/membership';
import { openCoupons } from '../../services/couponNavigation';
import { couponApi, memberApi, pointsApi } from '../../services/api';
import { ensureAppLogin } from '../../services/auth';

export default {
  data() {
    return {
      statusBarHeight: 20,
      loading: false,
      signInLoading: false,
      signedToday: false,
      reward: 0,
      cardOpened: false,
      member: {
        nickname: '会员',
        memberNo: '',
        cardNo: '',
        points: 0,
        ...membership(),
        couponCount: 0,
        parkingPendingCount: 0
      }
    };
  },
  onLoad() {
    const systemInfo = uni.getSystemInfoSync();
    this.statusBarHeight = systemInfo.statusBarHeight || 20;
  },
  onShow() {
    this.loadMember();
  },
  methods: {
    async loadMember() {
      if (this.loading) return;
      this.loading = true;
      try {
        await ensureAppLogin();
        const [profile, summary, card, points, wallet] = await Promise.all([
          memberApi.getInfo(),
          memberApi.getMineSummary(),
          memberApi.getCard(),
          pointsApi.getAccount(),
          couponApi.getMine({ state: 'available', page_size: 1 }).catch(() => null)
        ]);
        this.signedToday = points.signedToday;
        this.reward = points.signInPoints;
        this.member = {
          ...this.member,
          nickname: profile.nickname || '会员',
          avatar: profile.avatar || '',
          memberNo: profile.memberNo || '',
          cardNo: card && card.cardNo ? card.cardNo : profile.memberNo || '',
          ...membership(points),
          points: Number(points.balance || 0),
          couponCount: wallet?.total ?? '—',
          parkingPendingCount: Number(summary.parkingPendingCount || 0)
        };
        this.cardOpened = Boolean(summary.cardOpened && card);
      } catch (error) {
        uni.showToast({ title: error.message || '会员信息加载失败', icon: 'none' });
      } finally {
        this.loading = false;
      }
    },
    goBack() {
      const pages = getCurrentPages();
      if (pages.length > 1) uni.navigateBack();
      else uni.switchTab({ url: '/pages/mine/mine' });
    },
    async openCard() {
      try {
        const card = await memberApi.openCard();
        this.cardOpened = true;
        this.member.cardNo = card.cardNo;
        uni.showToast({ title: '会员卡开通成功', icon: 'success' });
      } catch (error) {
        uni.showToast({ title: error.message || '开卡失败', icon: 'none' });
      }
    },
    async showCode() {
      try {
        const code = await memberApi.getCardQrcode(true);
        uni.showModal({
          title: '会员动态码',
          content: `动态码：${code.code}\n备用码：${code.displayCode}\n有效期：${code.expireSeconds} 秒`,
          showCancel: false,
          confirmText: '知道了'
        });
      } catch (error) {
        uni.showToast({ title: error.message || '会员码加载失败', icon: 'none' });
      }
    },
    copyCardNo() {
      uni.setClipboardData({ data: this.member.cardNo.replace(/\s/g, '') });
    },
    async signIn() {
      if (this.signInLoading || this.signedToday || this.loading) return;
      this.signInLoading = true;
      try {
        const result = await pointsApi.signIn();
        this.signedToday = true;
        this.member.points = result.balance;
        this.reward = result.signInPoints ?? this.reward;
        Object.assign(this.member, membership(result));
        uni.showToast({ title: result.pointsAmount ? '签到成功 +' + result.pointsAmount : '今日已签到', icon: 'none' });
      } catch (error) {
        uni.showToast({ title: error.message || '签到失败', icon: 'none' });
      } finally {
        this.signInLoading = false;
      }
    },
    goParking() {
      uni.switchTab({ url: '/pages/parking/parking' });
    },
    goOffers() {
      openCoupons();
    },
    goCoupons() {
      openCoupons('available');
    },
    goParkingCoupons() {
      uni.navigateTo({ url: '/pages/parking-coupons/parking-coupons' });
    },
    goMemberBenefits() {
      uni.navigateTo({ url: '/pages/member-benefits/member-benefits' });
    },
    goMallOrders() {
      uni.navigateTo({ url: '/pages/mall/mall?tab=orders' });
    },
    goPointsRecords() {
      uni.navigateTo({ url: '/pages/points-records/points-records' });
    },
    todo(name) {
      uni.showToast({ title: `${name}（Sprint 1 实现）`, icon: 'none' });
    }
  }
};
</script>

<style lang="scss" scoped>
.hero {
  padding: 0 32rpx 80rpx;
  border-radius: 0 0 48rpx 48rpx;
  background: linear-gradient(135deg, #fbf7f0 0%, #f3e8d8 58%, #ead5b7 100%);
  color: #352b22;
}
.status-bar { width: 100%; }
.hero-top { position: relative; display: flex; align-items: center; justify-content: center; padding: 16rpx 0; }
.back-button { position: absolute; left: 0; color: #715a42; font-size: 48rpx; line-height: 1; }
.hero-title { font-size: 34rpx; font-weight: 600; }
.profile { display: flex; align-items: center; margin-top: 16rpx; }
.avatar {
  display: flex; align-items: center; justify-content: center;
  width: 104rpx; height: 104rpx; border-radius: 50%;
  background: linear-gradient(135deg, #f0d9b5, #d0a36e);
  color: #684522; font-size: 36rpx; font-weight: 700;
}
.profile-meta { flex: 1; margin-left: 24rpx; min-width: 0; }
.name-row { display: flex; align-items: center; }
.name { text-overflow: ellipsis; white-space: nowrap; overflow: hidden; font-size: 40rpx; font-weight: 600; margin-right: 16rpx; }
.level {
  flex-shrink: 0; white-space: nowrap;
  padding: 4rpx 16rpx; border-radius: 999rpx;
  background: linear-gradient(135deg, #f6e2ad, #e8b23a);
  color: #5a3c05; font-size: 20rpx; font-weight: 700;
}
.sub { display: block; margin-top: 8rpx; font-size: 22rpx; color: #8a7b6a; }
.sign-btn {
  padding: 12rpx 24rpx; border-radius: 999rpx;
  background: #ead9c2; color: #795838; font-size: 24rpx;
}
.growth { margin-top: 32rpx; }
.growth-labels { display: flex; justify-content: space-between; font-size: 20rpx; color: #907f6b; }
.growth-bar { height: 12rpx; margin-top: 12rpx; border-radius: 999rpx; background: #e7d6c0; overflow: hidden; }
.growth-fill { width: 62%; height: 100%; border-radius: 999rpx; background: linear-gradient(135deg, #d8b17b, #b9854e); }
.member-card {
  display: flex; flex-direction: column;
  margin: -48rpx 32rpx 0; padding: 40rpx;
  border-radius: 32rpx;
  border: 1rpx solid #ecdfcd;
  background: linear-gradient(140deg, #fffdf9 0%, #f7eddf 58%, #efe0cb 100%);
  color: #44372b;
  box-shadow: 0 12rpx 28rpx rgba(82, 62, 40, 0.1);
}
.card-top { display: flex; align-items: center; justify-content: space-between; }
.card-brand { font-size: 26rpx; font-weight: 600; letter-spacing: 2rpx; }
.gold { color: #f2c95b; }
.card-tag { padding: 4rpx 16rpx; border-radius: 12rpx; background: #efe2cf; color: #956b43; font-size: 20rpx; }
.card-no { margin-top: 32rpx; font-size: 36rpx; letter-spacing: 4rpx; }
.card-actions { display: flex; margin-top: 28rpx; }
.card-btn {
  padding: 14rpx 32rpx; border-radius: 999rpx; font-size: 24rpx; font-weight: 600;
}
.card-btn.gold { background: linear-gradient(135deg, #d8b17b, #b9854e); color: #fffaf2; }
.card-btn.ghost { margin-left: 20rpx; background: #eadcc9; color: #795838; }
.card-btn.disabled { opacity: 0.6; }
.card-hint { margin-top: 20rpx; font-size: 20rpx; color: #8c7b68; }
.assets {
  display: flex; margin: 24rpx 32rpx 0; padding: 24rpx 0;
  border-radius: 24rpx; background: #ffffff;
  box-shadow: 0 4rpx 12rpx rgba(82, 62, 40, 0.06);
}
.asset { flex: 1; display: flex; flex-direction: column; align-items: center; }
.asset-value { font-size: 44rpx; font-weight: 700; }
.asset-label { margin-top: 4rpx; font-size: 22rpx; color: #5d6877; }
.benefit-list { margin: 0 32rpx; }
.benefit {
  display: flex; align-items: center; padding: 24rpx;
  margin-bottom: 16rpx; border-radius: 20rpx; background: #ffffff;
}
.benefit-icon {
  display: flex; align-items: center; justify-content: center;
  width: 68rpx; height: 68rpx; border-radius: 16rpx; background: #f5eee5; color: #9b7044; font-size: 32rpx;
}
.benefit-body { flex: 1; margin-left: 20rpx; min-width: 0; }
.benefit-name { font-size: 28rpx; font-weight: 500; }
.benefit-desc { display: block; margin-top: 4rpx; font-size: 22rpx; color: #7c8797; }
.perk-summary { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
.benefit-tag { font-size: 20rpx; color: #a76e39; }
.cell-group { margin: 24rpx 32rpx 0; border-radius: 24rpx; background: #ffffff; overflow: hidden; }
.cell { display: flex; align-items: center; justify-content: space-between; padding: 28rpx 32rpx; font-size: 28rpx; border-bottom: 1rpx solid #f1ede7; }
.cell:last-child { border-bottom: 0; }
.more { font-size: 24rpx; }
</style>

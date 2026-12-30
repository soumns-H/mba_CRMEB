<template>
  <view class="page mine-page">
    <view class="mine-hero">
      <view class="status-bar" :style="{ height: statusBarHeight + 'px' }"></view>
      <view class="topbar"><text class="page-title">个人中心</text></view>
      <view class="profile-row" @tap="goProfile">
        <image v-if="member.avatar" class="avatar" mode="aspectFill" :src="member.avatar" />
        <view v-else class="avatar">{{ member.nickname.slice(0, 1) || '会' }}</view>
        <view class="profile-copy"><text class="nickname">{{ member.nickname }}</text><view class="profile-hint">会员资料与账号设置　<mall-icon name="edit" size="24" /></view></view>
        <view class="notice-icon" @tap.stop="todo('消息通知')"><mall-icon name="bell" size="42" /></view>
      </view>
    </view>

    <view class="tab-body" :class="[motion, { 'motion-pending': !motionReady }]">
      <view class="member-card" @tap="goMember">
        <view class="card-glow"></view>
        <view class="card-topline"><text class="card-kicker">MEMBERSHIP</text><text class="card-rule" @tap.stop="goMemberBenefits">会员规则 <text class="nav-next"></text></text></view>
        <view class="member-card-main">
          <view class="member-card-copy">
            <text class="tier-label">当前等级</text>
            <text class="tier-name">{{ member.levelName }}</text>
            <view class="points-copy" @tap.stop="goPoints"><text class="points-caption">我的积分</text><text class="points-number">{{ member.points }}</text></view>
          </view>
          <view class="tier-mark-box"><text class="tier-mark"><text v-if="member.levelCode" class="lv-prefix">LV</text>{{ member.levelId }}</text><text class="mark-caption">MEMBER</text></view>
        </view>
        <view class="spend-track"><view class="spend-fill" :style="{ width: member.progress + '%' }"></view></view>
        <view class="spend-labels"><text>可用积分 {{ member.points }}</text><text>{{ member.progressHint }}</text></view>
        <view class="benefit-link" @tap.stop="goMemberBenefits">查看等级与权益 <text><text class="nav-next"></text></text></view>
      </view>

      <view class="mine-content">
        <view class="content-panel">
          <view class="panel-heading"><text>我的卡券</text><text class="panel-more" @tap="goCoupons">全部优惠券 <text class="nav-next"></text></text></view>
          <view class="icon-grid four-cols">
            <view v-for="item in couponLinks" :key="item.label" class="function-item" @tap="openFunction(item.key)">
              <view class="function-icon"><MallIcon :name="item.icon" /></view><text>{{ item.label }}</text>
            </view>
          </view>
        </view>

        <view class="content-panel">
          <view class="panel-heading"><text>我的订单</text><text class="panel-more" @tap="goMallOrders">我的兑换 <text class="nav-next"></text></text></view>
          <view class="icon-grid four-cols">
            <view v-for="item in orderLinks" :key="item.label" class="function-item" @tap="openFunction(item.key)">
              <view class="function-icon"><MallIcon :name="item.icon" /></view><text>{{ item.label }}</text>
            </view>
          </view>
        </view>

        <view class="content-panel common-panel">
          <view class="panel-heading"><text>常用功能</text></view>
          <view class="icon-grid four-cols common-grid">
            <view v-for="item in commonLinks" :key="item.label" class="function-item" @tap="openFunction(item.key)">
              <view class="function-icon"><MallIcon :name="item.icon" /></view><text>{{ item.label }}</text>
            </view>
          </view>
        </view>

        <view class="benefit-banner" @tap="goMemberBenefits">
          <view class="banner-rays"></view>
          <text class="banner-kicker">YUNHUI MEMBER BENEFITS</text>
          <text class="banner-title">云汇广场会员专属礼遇</text>
          <text class="banner-subtitle">好逛、好玩、好礼常相伴</text>
          <view class="banner-gift"><mall-icon name="gift" size="52" /></view>
        </view>
        <text class="version">云汇广场会员 · 让每次到访都更值得</text>
      </view>
    </view>
    <page-loading :active="loading" />
  </view>
</template>

<script>
import { membership } from '../../services/membership';
import { startTabMotion, tabMotion } from '../../services/pageFeedback';
import { openCoupons } from '../../services/couponNavigation';
import { getSessionVersion } from '../../services/request';
import { getProfileRevision, memberApi } from '../../services/api';
import { ensureAppLogin } from '../../services/auth';
import MallIcon from '../../components/mall-icon/mall-icon.vue';

export default {
  components: { MallIcon },
  data() {
    return {
      motion: '',
      motionReady: false,
      statusBarHeight: 20,
      member: { nickname: '会员', ...membership(), points: 0 },
      session: getSessionVersion(), profileRevision: -1, refreshedAt: 0,
      loading: false,
      couponLinks: [
        { icon: 'coupon', label: '待使用', key: 'available' },
        { icon: 'coupon-check', label: '已核销', key: 'used' },
        { icon: 'coupon-idle', label: '已过期', key: 'expired' },
        { icon: 'parking-coupon', label: '停车券', key: 'parkingCoupons' }
      ],
      orderLinks: [
        { icon: 'receipt', label: '停车订单', key: 'parking' },
        { icon: 'coupon', label: '优惠券订单', key: 'coupons' },
        { icon: 'membership', label: '权益卡订单', key: 'member' },
        { icon: 'exchange', label: '积分订单', key: 'pointsOrders' }
      ],
      commonLinks: [
        { icon: 'signin', label: '积分签到', key: 'points' },
        { icon: 'mall', label: '积分商城', key: 'mall' },
        { icon: 'gift', label: '领取福利', key: 'offers' },
        { icon: 'parking', label: '停车缴费', key: 'parking' },
        { icon: 'invoice', label: '停车开票', key: 'invoices' },
        { icon: 'parking-coupon', label: '停车券', key: 'parkingCoupons' },
        { icon: 'search', label: '品牌导览', key: 'brandGuide' },
        { icon: 'service', label: '广场客服', key: 'service' },
        { icon: 'activity', label: '我的活动', key: 'activity' },
        { icon: 'settings', label: '设置', key: 'settings' }
      ]
    };
  },
  onLoad() {
    const systemInfo = uni.getSystemInfoSync();
    this.statusBarHeight = systemInfo.statusBarHeight || 20;
  },
  onReady: startTabMotion,
  onHide() { this.motion = ''; },
  onShow() {
    this.motion = tabMotion(3);
    const session = getSessionVersion();
    if (this.session !== session) {
      this.session = session;
      this.refreshedAt = 0;
      this.member = { nickname: '会员', avatar: '', ...membership(), points: 0 };
      this.loading = false;
    }
    // 短时间往返标签页复用会员摘要，资料修改后立即更新。
    if (this.profileRevision !== getProfileRevision() || Date.now() - this.refreshedAt > 15000) return this.loadMine();
  },
  methods: {
    async loadMine() {
      if (this.loading) return;
      this.loading = true;
      const session = this.session;
      const revision = getProfileRevision();
      try {
        await ensureAppLogin();
        const profile = await memberApi.getInfo();
        if (session !== getSessionVersion() || revision !== getProfileRevision()) return;
        this.profileRevision = revision;
        this.refreshedAt = Date.now();
        this.member = {
          ...this.member,
          nickname: profile.nickname || '会员',
          avatar: profile.avatar || '',
          ...membership(profile),
          points: Number(profile.pointsBalance ?? 0)
        };
      } catch (error) {
        uni.showToast({ title: error.message || '会员信息加载失败', icon: 'none' });
      } finally {
        if (session === this.session) this.loading = false;
      }
    },
    goPoints() {
      uni.navigateTo({ url: '/pages/points-records/points-records' });
    },
    goMember() {
      uni.navigateTo({ url: '/pages/member/member' });
    },
    goProfile() {
      uni.navigateTo({ url: '/pages/profile/profile' });
    },
    goMallOrders() {
      uni.navigateTo({ url: '/pages/mall/mall?tab=orders' });
    },
    goMemberBenefits() {
      uni.navigateTo({
        url: '/pages/member-benefits/member-benefits',
        fail: (error) => {
          console.error('[mine] 打开会员权益页失败', error);
          uni.showToast({ title: '会员权益页暂不可用', icon: 'none' });
        }
      });
    },
    goCoupons() {
      openCoupons('available');
    },
    openFunction(key) {
      if (['offers', 'available', 'used', 'expired'].includes(key)) return openCoupons(key);
      const routes = {
        parking: () => uni.switchTab({ url: '/pages/parking/parking' }),
        coupons: () => this.goCoupons(),
        parkingCoupons: () => uni.navigateTo({ url: '/pages/parking-coupons/parking-coupons' }),
        invoices: () => uni.navigateTo({ url: '/pages/invoices/invoices' }),
        member: () => this.goMember(),
        mall: () => uni.navigateTo({ url: '/pages/mall/mall' }),
        points: () => this.goPoints(),
        pointsOrders: () => this.goMallOrders(),
        activity: () => uni.navigateTo({ url: '/pages/activity/activity' }),
        brandGuide: () => uni.navigateTo({ url: '/pages/brand-guide/brand-guide' }),
        settings: () => this.goProfile(),
        home: () => uni.switchTab({ url: '/pages/home/home' })
      };
      if (routes[key]) return routes[key]();
      const labels = { points: '积分服务', service: '广场客服', activity: '我的活动', settings: '设置' };
      this.todo(labels[key] || '功能');
    },
    todo(name) {
      uni.showToast({ title: `${name}即将开放`, icon: 'none' });
    }
  }
};
</script>

<style lang="scss" scoped>
.mine-page { min-height: 100vh; padding-bottom: 36rpx; background: #f2f3f7; }
.mine-hero { padding: 0 34rpx 64rpx; border-radius: 0 0 40rpx 40rpx; background: linear-gradient(145deg,#f4eee3,#e6d6bd 72%,#d9c29b); color: #332b23; }
.status-bar { width: 100%; }
.topbar { display: flex; align-items: center; justify-content: center; height: 76rpx; position: relative; }
.page-title { font-size: 33rpx; font-weight: 700; }
.notice-icon { display: flex; align-items: center; justify-content: center; width: 58rpx; height: 58rpx; margin-left: auto; }
.profile-row { display: flex; align-items: center; margin-top: 20rpx; }
.avatar { display: flex; align-items: center; justify-content: center; width: 90rpx; height: 90rpx; border: 4rpx solid rgba(255,255,255,.75); border-radius: 50%; background: linear-gradient(140deg,#e8d1ae,#b98955); color: #634628; font-size: 34rpx; font-weight: 700; }
.profile-copy { display: flex; flex: 1; min-width: 0; flex-direction: column; margin-left: 20rpx; }.nickname { text-overflow: ellipsis; white-space: nowrap; overflow: hidden; color: #3c3024; font-size: 31rpx; font-weight: 700; }.profile-hint { margin-top: 6rpx; color: #806c53; font-size: 20rpx; }
.member-card { position: relative; margin: -34rpx 28rpx 0; padding: 26rpx 28rpx 18rpx; border: 1rpx solid #e5d3b6; border-radius: 25rpx; background: linear-gradient(115deg,#fffdf8 0%,#f7eddb 65%,#e9d4ae 100%); box-shadow: 0 12rpx 28rpx rgba(93,69,39,.12); overflow: hidden; }
.card-glow { position: absolute; top: -130rpx; right: -50rpx; width: 280rpx; height: 340rpx; transform: rotate(32deg); border-left: 3rpx solid rgba(192,150,91,.2); border-right: 2rpx solid rgba(255,255,255,.8); }
.card-topline { position: relative; z-index: 1; display: flex; align-items: center; justify-content: space-between; }.card-kicker { color: #a98960; font-size: 15rpx; letter-spacing: 2rpx; }.card-rule { color: #9a764c; font-size: 19rpx; }
.member-card-main { position: relative; z-index: 1; display: flex; align-items: center; justify-content: space-between; min-height: 168rpx; margin-top: 10rpx; }
.member-card-copy { display: flex; flex: 1; flex-direction: column; min-width: 0; }
.tier-label { color: #9b8263; font-size: 19rpx; }
.tier-name { margin-top: 3rpx; color: #684a2c; font-family: 'Songti SC',serif; font-size: 34rpx; font-weight: 700; }
.points-copy { align-self: flex-start; min-width: 104rpx; display: flex; flex-direction: column; margin-top: 10rpx; }
.points-caption { color: #967b59; font-size: 19rpx; }
.points-number { margin-top: 1rpx; color: #80613d; font-family: Georgia,serif; font-size: 38rpx; line-height: 1.1; }
.tier-mark-box { position: relative; z-index: 1; display: flex; flex: 0 0 150rpx; flex-direction: column; align-items: center; justify-content: center; height: 150rpx; }
.tier-mark { color: rgba(149,101,39,.7); font-family: Georgia,serif; font-size: 72rpx; font-style: italic; font-weight: 700; line-height: .9; text-shadow: 2rpx 3rpx 0 rgba(255,255,255,.58); }
.mark-caption { margin-top: 10rpx; color: #887052; font-size: 15rpx; letter-spacing: 2rpx; }
.spend-track { position: relative; z-index: 1; height: 6rpx; margin-top: 8rpx; border-radius: 99rpx; background: #e5d3b9; overflow: hidden; }.spend-fill { height: 100%; border-radius: inherit; background: linear-gradient(90deg,#c8a36d,#a97d48); }
.spend-labels { position: relative; z-index: 1; display: flex; justify-content: space-between; margin-top: 8rpx; color: #795c3b; font-size: 20rpx; }
.benefit-link { position: relative; z-index: 1; margin-top: 13rpx; color: #8f6b43; font-size: 21rpx; text-align: center; }.benefit-link text { margin-left: 5rpx; font-size: 27rpx; }
.mine-content { margin-top: 16rpx; padding: 0 20rpx; }
.content-panel { margin-bottom: 18rpx; padding: 24rpx 22rpx 22rpx; border-radius: 22rpx; background: #fff; box-shadow: 0 5rpx 18rpx rgba(67,54,40,.045); }
.panel-heading { display: flex; align-items: center; justify-content: space-between; margin-bottom: 22rpx; color: #332c25; font-size: 26rpx; font-weight: 700; }.panel-more { color: #9c8a76; font-size: 19rpx; font-weight: 400; }
.icon-grid { display: flex; flex-wrap: wrap; }.four-cols .function-item { width: 25%; }
.function-item { display: flex; flex-direction: column; align-items: center; margin: 4rpx 0 15rpx; color: #51473d; font-size: 19rpx; }
.function-icon { display: flex; align-items: center; justify-content: center; width: 72rpx; height: 72rpx; margin-bottom: 9rpx; border: 1rpx solid #ebe4da; border-radius: 50%; background: linear-gradient(145deg,#fff,#fbf6ef); box-shadow: 0 5rpx 12rpx rgba(82,62,40,.07); }
.common-grid .function-item { margin-bottom: 22rpx; }
.benefit-banner { position: relative; display: flex; flex-direction: column; min-height: 210rpx; margin: 8rpx 2rpx 20rpx; padding: 28rpx 26rpx; border: 1rpx solid #ead9bc; border-radius: 22rpx; background: linear-gradient(115deg,#f9eed8,#fffaf0 55%,#e7d0a7); overflow: hidden; }
.banner-rays { position: absolute; top: -100rpx; right: 20rpx; width: 280rpx; height: 440rpx; transform: rotate(35deg); border-left: 3rpx solid rgba(190,143,75,.28); border-right: 2rpx solid rgba(255,255,255,.85); }.banner-kicker { position: relative; color: #a2845b; font-size: 14rpx; letter-spacing: 2rpx; }.banner-title { position: relative; margin-top: 20rpx; color: #75492a; font-family: 'Songti SC',serif; font-size: 33rpx; font-weight: 700; }.banner-subtitle { position: relative; margin-top: 7rpx; color: #997b59; font-size: 20rpx; }.banner-gift { position: absolute; top: 54rpx; right: 42rpx; display: flex; align-items: center; justify-content: center; width: 74rpx; height: 74rpx; border: 2rpx solid #c7a26b; border-radius: 15rpx; color: #b3844a; font-size: 32rpx; }
.version { display: block; margin: 28rpx 0 12rpx; color: #a79b8e; font-size: 18rpx; text-align: center; }
</style>

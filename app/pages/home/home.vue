<template>
  <view class="page home-page">
    <view class="top-shell">
      <view class="status-bar" :style="{ height: statusBarHeight + 'px' }"></view>
      <view class="topbar">
        <view class="location-pill" @tap="changeMall">
          <text class="location-pin">●</text>
          <text>{{ mallName }}</text>
          <view class="location-arrow"><mall-icon name="down" size="28" /></view>
        </view>
      </view>
      <view class="search-box">
        <view class="search-icon"><mall-icon name="search" size="34" /></view>
        <input
          v-model="searchKeyword"
          class="search-input"
          placeholder="搜索商户、品牌、活动"
          placeholder-class="search-placeholder"
          confirm-type="search"
          @confirm="applySearch"
        />
        <view v-if="searchKeyword" class="search-clear" @tap="clearSearch" aria-label="关闭"><mall-icon name="close" size="36" /></view>
      </view>
    </view>

    <view class="tab-body" :class="[motion, { 'motion-pending': !motionReady }]">
      <swiper class="hero-swiper" circular autoplay :interval="5000" :duration="450" indicator-dots indicator-color="rgba(164,132,91,.35)" indicator-active-color="#fff">
        <swiper-item v-for="banner in banners" :key="banner.key">
          <view class="hero">
            <view class="hero-ribbon ribbon-one"></view>
            <view class="hero-ribbon ribbon-two"></view>
            <view class="hero-ribbon ribbon-three"></view>
            <view class="hero-content">
              <text class="hero-kicker">{{ banner.kicker }}</text>
              <text class="hero-title">{{ banner.title }}</text>
              <text class="hero-subtitle">{{ banner.subtitle }}</text>
              <view class="hero-underline"></view>
              <view class="survey-link" @tap.stop="openBanner(banner)">
                <text>{{ banner.action }}</text><text class="survey-arrow"><text class="nav-next"></text></text>
              </view>
            </view>
          </view>
        </swiper-item>
      </swiper>

      <view class="member-summary" @tap="goMemberBenefits">
        <view class="summary-top">
          <image v-if="member.avatar" class="avatar" mode="aspectFill" :src="member.avatar" />
          <view v-else class="avatar">{{ member.nickname.slice(0, 1) || '会' }}</view>
          <view class="member-copy">
            <view class="member-name-row">
              <text class="member-name">{{ member.nickname }}</text>
              <text class="member-level"><text v-if="member.levelId" class="lv-prefix">LV</text>{{ member.levelId }} {{ member.tierName || member.levelName }}</text>
            </view>
            <text class="member-prompt" @tap.stop="goMemberBenefits">查看会员权益 <text class="nav-next"></text></text>
          </view>
          <view class="points-total" @tap.stop="goPoints">
            <text class="points-value">{{ member.points }}</text>
            <text class="points-label">可用积分</text>
          </view>
        </view>
        <view class="member-status-row">
          <text>会员编号 {{ member.memberNo || '—' }}</text>
          <text>{{ member.progressHint }}</text>
        </view>
      </view>

      <view class="quick-panel">
        <view v-for="item in shortcuts" :key="item.key" class="quick-item" @tap="openShortcut(item)">
          <view class="quick-icon"><mall-icon :name="item.icon" /></view>
          <text class="quick-label">{{ item.label }}</text>
        </view>
      </view>

      <view class="merchant-section">
        <view class="category-row">
          <view
            v-for="item in categories"
            :key="item.name"
            class="category-tab"
            :class="{ selected: selectedCategory === item.name }"
            @tap="selectCategory(item.name)"
          >
            <text>{{ item.name }}</text><text class="category-count">({{ item.count }})</text>
          </view>
        </view>

        <scroll-view class="floor-scroll" scroll-x :show-scrollbar="false">
          <view class="floor-row">
            <view
              v-for="floor in floors"
              :key="floor"
              class="floor-chip"
              :class="{ selected: selectedFloor === floor }"
              @tap="selectFloor(floor)"
            >{{ floor }}</view>
          </view>
        </scroll-view>

        <view class="shop-grid">
          <view v-for="shop in filteredShops" :key="shop.storeId" class="shop-card" @tap="openShop(shop)">
            <view class="shop-cover" :class="'cover-' + (shop.tone || 'fashion')">
              <text class="shop-brand">{{ shop.brandName }}</text>
              <text class="shop-season">{{ shop.categoryName }}</text>
              <view class="cover-sun"></view>
            </view>
            <view class="shop-info">
              <view class="shop-title-line"><text class="shop-name">{{ shop.storeName }}</text><text class="shop-floor">{{ shop.floor }}</text></view>
              <text class="shop-offer">{{ shop.businessHours || shop.address || '门店信息待完善' }}</text>
            </view>
          </view>
          <view v-if="loaded && filteredShops.length === 0" class="empty-state">暂无营业门店</view>
        </view>
        <view v-if="shopTotal > 0" class="more-shops-button" @tap="goBrandGuide">
          <text>查看更多</text><text class="more-arrow"><text class="nav-next"></text></text>
        </view>
      </view>

      <view class="weekend-card" @tap="todo('周末精选')">
        <view class="weekend-copy">
          <text class="weekend-kicker">THIS WEEK AT THE MALL</text>
          <text class="weekend-title">发现本周好去处</text>
          <text class="weekend-desc">美食、好物与会员专属礼遇</text>
        </view>
        <view class="weekend-mark">云<br />汇</view>
      </view>
    </view>
    <page-loading />
  </view>
</template>

<script>
import { membership } from '../../services/membership';
import { startTabMotion, tabMotion } from '../../services/pageFeedback';
import { openCoupons } from '../../services/couponNavigation';
import { getToken, getRefreshToken } from '../../services/request';
import { WECHAT_MINI } from '../../services/config';
import { getProfileRevision, peekProfile, memberApi, merchantApi, pageApi } from '../../services/api';

export default {
  data() {
    const profile = peekProfile();
    const grade = membership(profile || {});
    return {
      motion: '',
      motionReady: false,
      statusBarHeight: 20,
      mallName: '云汇广场',
      searchKeyword: '',
      appliedKeyword: '',
      selectedCategory: '全部',
      selectedFloor: '全部楼层',
      member: {
        nickname: profile?.nickname || '会员',
        avatar: profile?.avatar || '',
        memberNo: profile?.memberNo || '',
        levelName: grade.levelLabel, levelId: grade.levelId, tierName: grade.levelName,
        points: profile?.pointsBalance ?? 0,
        progressHint: grade.progressHint
      },
      banners: [
        { key: 'member-day', kicker: 'MEMBERS DAY · EVERY MONTH', title: '会员日 · 积分双倍', subtitle: '好逛好玩，享受专属礼遇', action: '查看活动', target: 'coupons' },
        { key: 'weekend', kicker: 'WEEKEND AT YUNHUI', title: '周末礼遇季', subtitle: '好店好礼，等你来发现', action: '逛逛好券', target: 'coupons' },
        { key: 'parking', kicker: 'A BETTER MALL DAY', title: '停车也有专属礼遇', subtitle: '绑定车牌，查看停车优惠', action: '停车服务', target: 'parking' }
      ],
      categories: [
        { name: '全部', category: null, count: 0 },
        { name: '餐饮', category: 1, count: 0 },
        { name: '购物', category: 2, count: 0 },
        { name: '生活', category: 4, count: 0 },
        { name: '娱乐', category: 3, count: 0 }
      ],
      floors: ['全部楼层', '7F', '6F', '5F', '4F', '3F', '2F', '1F', 'B1', 'B2'],
      shortcuts: [
        { key: 'parking', label: '停车缴费', icon: 'parking' },
        { key: 'points', label: '积分签到', icon: 'signin' },
        { key: 'coupons', label: '超值好券', icon: 'coupon' },
        { key: 'mall', label: '积分商城', icon: 'mall' },
        { key: 'member', label: '会员中心', icon: 'member' }
      ],
      shops: [],
      shopTotal: 0,
      loaded: false,
      profileRevision: -1, refreshedAt: Date.now(), refreshingMember: false,
      storeRequestSeq: 0
    };
  },
  computed: {
    filteredShops() {
      return this.shops.slice(0, 6);
    }
  },
  onLoad() {
    const systemInfo = uni.getSystemInfoSync();
    this.statusBarHeight = systemInfo.statusBarHeight || 20;
    const app = getApp();
    this.mallName = app.globalData.mallName || this.mallName;
    this.loadPageConfig();
    this.loadStores();
    this.loadCategoryCounts();
  },
  onReady: startTabMotion,
  onHide() { this.motion = ''; },
  onShow() {
    this.motion = tabMotion(0);
    if (WECHAT_MINI && !getToken() && !getRefreshToken()) {
      this.member = { nickname: '游客', avatar: '', levelName: '未登录', points: 0, memberNo: '', progressHint: '' };
      return;
    }
    // 资料变更与签到立即刷新，短时间切换复用已展示的摘要。
    if (this.profileRevision !== getProfileRevision() || Date.now() - this.refreshedAt > 15000) this.loadMemberSummary();
  },
  methods: {
    async loadPageConfig() {
      try {
        const result = await pageApi.getPublishedConfig('home');
        const config = result && result.config ? result.config : {};
        if (typeof config.mallName === 'string' && config.mallName.trim()) this.mallName = config.mallName.trim();
        if (Array.isArray(config.banners) && config.banners.length) this.banners = config.banners;
        if (Array.isArray(config.shortcuts) && config.shortcuts.length) this.shortcuts = config.shortcuts;
        if (Array.isArray(config.floors) && config.floors.length) this.floors = config.floors.map(String);
      } catch (error) {
        // The static defaults remain usable when the first page configuration has not been published.
        console.warn('[home] 页面装修配置暂不可用，使用默认内容', error.message);
      }
    },
    async loadMemberSummary() {
      if (this.refreshingMember) return;
      this.refreshingMember = true;
      try {
        const revision = getProfileRevision();
        const profile = await memberApi.getInfo();
        const grade = membership(profile);
        if (revision !== getProfileRevision()) return;
        this.profileRevision = revision;
        this.refreshedAt = Date.now();
        this.member = {
          nickname: profile.nickname || '会员',
          avatar: profile.avatar || '',
          memberNo: profile.memberNo || '',
          levelName: grade.levelLabel, levelId: grade.levelId, tierName: grade.levelName,
          points: Number(profile.pointsBalance ?? 0),
          progressHint: grade.progressHint
        };
      } catch (error) {
        console.warn('[home] 会员摘要暂不可用', error.message);
      } finally {
        this.refreshingMember = false;
      }
    },
    applySearch() {
      this.appliedKeyword = this.searchKeyword.trim();
      this.loadStores();
    },
    clearSearch() {
      this.searchKeyword = '';
      this.appliedKeyword = '';
      this.loadStores();
    },
    selectCategory(name) {
      this.selectedCategory = name;
      this.loadStores();
    },
    selectFloor(floor) {
      this.selectedFloor = floor;
      this.loadStores();
    },
    async loadStores() {
      const requestSeq = ++this.storeRequestSeq;
      const selected = this.categories.find((item) => item.name === this.selectedCategory);
      const params = { pageNo: 1, pageSize: 6 };
      if (selected && selected.category !== null) params.category = selected.category;
      if (this.selectedFloor !== '全部楼层') params.floor = this.selectedFloor;
      if (this.appliedKeyword) params.keyword = this.appliedKeyword;
      try {
        const result = await merchantApi.getStores(params);
        if (requestSeq !== this.storeRequestSeq) return;
        this.shops = (result && result.list) || [];
        this.shopTotal = Number((result && result.total) || 0);
      } catch (error) {
        if (requestSeq !== this.storeRequestSeq) return;
        uni.showToast({ title: error.message || '商户加载失败', icon: 'none' });
      } finally {
        if (requestSeq === this.storeRequestSeq) this.loaded = true;
      }
    },
    async loadCategoryCounts() {
      try {
        const counts = await merchantApi.getCategoryCounts();
        const byCategory = new Map((counts || []).map((item) => [Number(item.category), Number(item.storeCount || 0)]));
        this.categories = this.categories.map((item) => ({
          ...item,
          count: item.category === null
            ? Array.from(byCategory.values()).reduce((sum, count) => sum + count, 0)
            : (byCategory.get(item.category) || 0)
        }));
      } catch (error) {
        console.warn('[home] 商户分类统计暂不可用', error);
      }
    },
    openShop(shop) {
      const location = [shop.floor, shop.address].filter(Boolean).join(' · ');
      uni.showToast({ title: location || shop.storeName, icon: 'none' });
    },
    openBanner(banner) {
      if (banner.target === 'parking') return this.goParking();
      if (banner.target === 'member') return this.goMember();
      this.goCoupons();
    },
    goPoints() {
      uni.navigateTo({ url: '/pages/points-records/points-records' });
    },
    openShortcut(item) {
      if (item.key === 'points') return this.goPoints();
      if (item.key === 'parking') return this.goParking();
      if (item.key === 'member') return this.goMember();
      if (item.key === 'coupons') return this.goCoupons();
      if (item.key === 'mall') return this.goMall();
      this.todo(item.label);
    },
    goCoupons() {
      openCoupons();
    },
    goMember() {
      uni.navigateTo({ url: '/pages/member/member' });
    },
    goMall() {
      uni.navigateTo({ url: '/pages/mall/mall' });
    },
    goMemberBenefits() {
      uni.navigateTo({ url: '/pages/member-benefits/member-benefits' });
    },
    goBrandGuide() {
      const filters = [];
      const selected = this.categories.find((item) => item.name === this.selectedCategory);
      if (selected && selected.category !== null) filters.push(`category=${selected.category}`);
      if (this.selectedFloor !== '全部楼层') filters.push(`floor=${encodeURIComponent(this.selectedFloor)}`);
      if (this.appliedKeyword) filters.push(`keyword=${encodeURIComponent(this.appliedKeyword)}`);
      const query = filters.length ? `?${filters.join('&')}` : '';
      uni.navigateTo({ url: `/pages/brand-guide/brand-guide${query}` });
    },
    goParking() {
      uni.switchTab({ url: '/pages/parking/parking' });
    },
    changeMall() {
      uni.showToast({ title: '商场切换功能即将开放', icon: 'none' });
    },
    todo(name) {
      uni.showToast({ title: `${name}即将开放`, icon: 'none' });
    }
  }
};
</script>

<style lang="scss" scoped>
.home-page { padding-bottom: 48rpx; }
.top-shell { padding: 0 32rpx 22rpx; background: #faf7f0; }
.status-bar { width: 100%; }
.topbar { display: flex; align-items: center; justify-content: space-between; padding-top: 8rpx; }
.location-pill {
  display: flex; align-items: center; max-width: 72%; padding: 12rpx 22rpx;
  border-radius: 999rpx; background: #f1eee8; color: #29231d; font-size: 25rpx; font-weight: 600;
}
.location-pin { margin-right: 12rpx; color: #a56a32; font-size: 20rpx; }
.location-arrow { margin-left: 14rpx; color: #8b8175; font-size: 22rpx; }
.search-box {
  display: flex; align-items: center; height: 76rpx; margin-top: 18rpx; padding: 0 24rpx;
  border: 1rpx solid #eee7dc; border-radius: 18rpx; background: rgba(255, 255, 255, .9);
}
.search-icon { margin-right: 14rpx; color: #9b8b77; font-size: 40rpx; line-height: 1; }
.search-input { flex: 1; min-width: 0; height: 100%; color: #332b23; font-size: 25rpx; }
.search-placeholder { color: #a69b8f; }
.search-clear { padding: 8rpx 4rpx 8rpx 16rpx; color: #9b8b77; font-size: 34rpx; }
.hero-swiper { width: 100%; height: 410rpx; background: #f8f0e3; }
.hero {
  position: relative; width: 100%; height: 410rpx; overflow: hidden;
  background: radial-gradient(ellipse at 85% 2%, rgba(255, 255, 255, .98), transparent 47%),
    linear-gradient(125deg, #fbf7f0 0%, #f8f0e3 58%, #f5e4c9 100%);
}
.hero::before, .hero::after { position: absolute; content: ''; pointer-events: none; }
.hero::before {
  top: -120rpx; right: -390rpx; width: 930rpx; height: 500rpx; transform: rotate(38deg);
  border-top: 3rpx solid rgba(197, 145, 78, .46); border-bottom: 1rpx solid rgba(226, 190, 132, .75);
  background: linear-gradient(180deg, transparent 0%, rgba(255, 255, 255, .48) 48%, transparent 55%);
}
.hero::after {
  top: 42rpx; right: -470rpx; width: 980rpx; height: 450rpx; transform: rotate(38deg);
  border-top: 2rpx solid rgba(222, 181, 116, .56);
  box-shadow: 0 -22rpx 0 -20rpx rgba(192, 136, 61, .7), 0 28rpx 0 -27rpx rgba(255, 255, 255, .92);
}
.hero-ribbon { position: absolute; z-index: 1; height: 20rpx; transform: rotate(-34deg); pointer-events: none; }
.ribbon-one { top: 150rpx; right: -210rpx; width: 700rpx; background: linear-gradient(90deg, transparent, rgba(226, 184, 116, .5), rgba(255, 255, 255, .85)); }
.ribbon-two { top: 275rpx; right: -340rpx; width: 900rpx; height: 56rpx; background: linear-gradient(180deg, rgba(255,255,255,.42), rgba(201,151,83,.34), rgba(255,255,255,.28)); }
.ribbon-three { top: 355rpx; right: -280rpx; width: 800rpx; height: 4rpx; background: #dfbd83; }
.hero-content { position: relative; z-index: 2; display: flex; flex-direction: column; padding: 100rpx 36rpx 0; }
.hero-kicker { color: #b1844d; font-size: 18rpx; font-weight: 600; letter-spacing: 3rpx; }
.hero-title { margin-top: 14rpx; color: #85431f; font-family: Georgia, 'Songti SC', serif; font-size: 42rpx; font-weight: 700; line-height: 1.25; }
.hero-subtitle { margin-top: 8rpx; color: #44372e; font-family: 'Songti SC', serif; font-size: 34rpx; }
.hero-underline { width: 104rpx; height: 6rpx; margin-top: 22rpx; background: linear-gradient(90deg, #c58646, #e5c48f); }
.survey-link { display: flex; align-items: center; align-self: flex-start; margin-top: 22rpx; color: #9a6030; font-size: 23rpx; font-weight: 600; }
.survey-arrow { margin-left: 10rpx; font-size: 32rpx; line-height: 1; }
.member-summary {
  position: relative; z-index: 3; margin: -36rpx 32rpx 0; padding: 24rpx 26rpx 20rpx;
  border-radius: 28rpx; background: #fffdf9; box-shadow: 0 10rpx 30rpx rgba(82, 62, 40, .1);
}
.summary-top { display: flex; align-items: center; }
.avatar { display: flex; align-items: center; justify-content: center; width: 76rpx; height: 76rpx; flex: 0 0 76rpx; border: 4rpx solid #f0dfc6; border-radius: 50%; background: linear-gradient(140deg, #f8e3c8, #d9a66e); color: #70421f; font-size: 30rpx; font-weight: 700; }
.member-copy { flex: 1; min-width: 0; margin-left: 18rpx; }
.member-name-row { display: flex; align-items: center; }
.member-name { overflow: hidden; max-width: 180rpx; color: #352b22; font-size: 25rpx; font-weight: 700; text-overflow: ellipsis; white-space: nowrap; }
.member-level { flex-shrink: 0; white-space: nowrap; margin-left: 10rpx; padding: 3rpx 12rpx; border-radius: 999rpx; background: #f2e4d0; color: #98704b; font-size: 18rpx; }
.member-prompt { display: block; margin-top: 6rpx; color: #b17c4c; font-size: 20rpx; }
.points-total { display: flex; flex-direction: column; align-items: flex-end; margin-left: 12rpx; }
.points-value { color: #3a3027; font-size: 29rpx; font-weight: 700; line-height: 1.15; }
.points-label { margin-top: 4rpx; color: #a09587; font-size: 18rpx; }
.growth-row { display: flex; align-items: center; margin-top: 18rpx; color: #a67b52; font-size: 18rpx; }
.growth-current { flex: 0 0 auto; }
.growth-track { flex: 1; height: 5rpx; margin: 0 12rpx; border-radius: 999rpx; background: #ead9c2; overflow: hidden; }
.growth-fill { height: 100%; border-radius: inherit; background: linear-gradient(90deg, #cb9a64, #e8c997); }
.member-status-row { display: flex; align-items: center; justify-content: space-between; margin-top: 18rpx; padding-top: 14rpx; border-top: 1rpx solid #f1e8dc; color: #9a846a; font-size: 18rpx; }
.growth-next { flex: 0 0 auto; color: #82776c; }
.quick-panel { display: flex; align-items: flex-start; justify-content: space-around; margin: 20rpx 32rpx 0; padding: 26rpx 8rpx 22rpx; border-radius: 28rpx; background: #fff; box-shadow: 0 6rpx 22rpx rgba(82, 62, 40, .055); }
.quick-item { display: flex; flex: 1; flex-direction: column; align-items: center; min-width: 0; }
.quick-icon { display: flex; align-items: center; justify-content: center; width: 72rpx; height: 72rpx; border: 1rpx solid #ebdfce; border-radius: 50%; background: #fdf8ef; }
.quick-label { margin-top: 11rpx; color: #37312b; font-size: 21rpx; white-space: nowrap; }
.merchant-section { margin-top: 26rpx; }
.category-row { display: flex; align-items: center; padding: 0 20rpx; }
.category-tab { position: relative; display: flex; flex: 1; align-items: baseline; justify-content: center; min-width: 0; padding: 8rpx 0 16rpx; color: #7c7064; font-size: 25rpx; white-space: nowrap; }
.category-tab.selected { color: #342a21; font-size: 28rpx; font-weight: 700; }
.category-tab.selected::after { position: absolute; right: 25%; bottom: 2rpx; left: 25%; height: 5rpx; border-radius: 99rpx; background: #c58c55; content: ''; }
.category-count { margin-left: 5rpx; color: #a69a8d; font-size: 19rpx; font-weight: 400; }
.floor-scroll { margin-top: 12rpx; white-space: nowrap; }
.floor-row { display: inline-flex; align-items: center; padding: 0 32rpx 4rpx; }
.floor-chip { min-width: 72rpx; margin-right: 10rpx; padding: 11rpx 16rpx; border: 1rpx solid #eee7df; border-radius: 10rpx; background: #fff; color: #685d51; font-size: 21rpx; text-align: center; }
.floor-chip.selected { border-color: #d1a477; background: #fbf6ef; color: #a46b3a; font-weight: 600; }
.shop-grid { display: flex; flex-wrap: wrap; justify-content: flex-start; padding: 18rpx 32rpx 0; }
.shop-card { box-sizing: border-box; width: calc((100% - 20rpx) / 3); margin: 0 10rpx 18rpx 0; border-radius: 14rpx; background: #fff; box-shadow: 0 5rpx 16rpx rgba(67, 51, 35, .08); overflow: hidden; }
.shop-card:nth-child(3n) { margin-right: 0; }
.shop-cover { position: relative; display: flex; flex-direction: column; justify-content: flex-end; height: 188rpx; padding: 12rpx; overflow: hidden; color: #fff; }
.shop-cover::before { position: absolute; top: -30rpx; right: -12rpx; width: 170rpx; height: 260rpx; border: 1rpx solid rgba(255,255,255,.5); border-radius: 48% 48% 5% 5%; transform: rotate(20deg); content: ''; }
.shop-cover::after { position: absolute; top: 0; right: 54rpx; width: 78rpx; height: 100%; border-left: 1rpx solid rgba(255,255,255,.34); border-right: 1rpx solid rgba(255,255,255,.18); transform: skewX(-18deg); content: ''; }
.cover-sun { position: absolute; top: 24rpx; right: 28rpx; width: 80rpx; height: 80rpx; border-radius: 50%; background: rgba(255,255,255,.18); filter: blur(1rpx); }
.cover-fashion { background: linear-gradient(135deg, #283a36 0%, #51645a 47%, #b79265 100%); }
.cover-jewelry { background: linear-gradient(135deg, #4d171b 0%, #8f3931 55%, #d09b57 100%); }
.cover-boutique { background: linear-gradient(135deg, #72634e 0%, #b09b7f 48%, #e7d4b6 100%); }
.cover-menswear { background: linear-gradient(135deg, #34404a 0%, #6e7a7d 48%, #b8a78b 100%); }
.cover-dining { background: linear-gradient(135deg, #482a20 0%, #9b5c36 50%, #d7aa73 100%); }
.cover-coffee { background: linear-gradient(135deg, #44362b 0%, #927254 52%, #d5bd94 100%); }
.cover-cinema { background: linear-gradient(135deg, #1e263b 0%, #534a66 50%, #ac8062 100%); }
.shop-brand, .shop-season { position: relative; z-index: 1; }
.shop-brand { font-family: Georgia, 'Times New Roman', serif; font-size: 24rpx; font-weight: 700; letter-spacing: 1rpx; text-shadow: 0 2rpx 6rpx rgba(0,0,0,.2); }
.shop-season { margin-top: 6rpx; font-size: 11rpx; letter-spacing: 1rpx; opacity: .82; }
.shop-info { padding: 12rpx 12rpx 14rpx; }
.shop-title-line { display: flex; align-items: center; justify-content: space-between; }
.shop-name { overflow: hidden; color: #382f27; font-size: 22rpx; text-overflow: ellipsis; white-space: nowrap; }
.shop-floor { flex: 0 0 auto; margin-left: 6rpx; color: #9b7653; font-size: 18rpx; }
.shop-offer { display: block; margin-top: 6rpx; overflow: hidden; color: #9a8b7a; font-size: 17rpx; text-overflow: ellipsis; white-space: nowrap; }
.empty-state { width: 100%; padding: 70rpx 20rpx; color: #9a8b7a; font-size: 24rpx; text-align: center; }
.more-shops-button { display: flex; align-items: center; justify-content: center; width: 230rpx; height: 70rpx; margin: 0 auto 18rpx; border: 1rpx solid #d8c19e; border-radius: 999rpx; background: #fffdf9; color: #967149; font-size: 22rpx; }
.more-arrow { margin-left: 9rpx; font-size: 30rpx; line-height: 1; }
.weekend-card { display: flex; align-items: center; justify-content: space-between; margin: 8rpx 32rpx 0; padding: 26rpx 30rpx; border: 1rpx solid #f0e5d6; border-radius: 22rpx; background: linear-gradient(115deg, #fffaf2, #f4e5d0); }
.weekend-copy { display: flex; flex-direction: column; }
.weekend-kicker { color: #ac8458; font-size: 15rpx; letter-spacing: 2rpx; }
.weekend-title { margin-top: 7rpx; color: #5c3f28; font-family: 'Songti SC', serif; font-size: 29rpx; font-weight: 700; }
.weekend-desc { margin-top: 5rpx; color: #8d7a65; font-size: 19rpx; }
.weekend-mark { display: flex; align-items: center; justify-content: center; width: 74rpx; height: 74rpx; border: 1rpx solid rgba(175, 126, 73, .45); border-radius: 50%; color: #ac7942; font-family: 'Songti SC', serif; font-size: 23rpx; line-height: 1.15; text-align: center; }
</style>

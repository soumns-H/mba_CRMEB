<template>
  <view class="brand-guide-page">
    <view class="guide-header">
      <view class="status-bar" :style="{ height: statusBarHeight + 'px' }"></view>
      <view class="nav-bar">
        <view class="back-button" @tap="goBack" aria-label="返回"><mall-icon name="back" size="48" /></view>
        <text class="nav-title">品牌导览</text>
        <view class="nav-placeholder"></view>
      </view>
      <view class="search-box">
        <MallIcon name="search" />
        <input v-model="keyword" class="search-input" placeholder="请输入要搜索的店铺名" placeholder-class="search-placeholder" confirm-type="search" @confirm="search" />
        <view v-if="keyword" class="search-clear" @tap="clearSearch" aria-label="关闭"><mall-icon name="close" size="36" /></view>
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
    </view>

    <view class="guide-content">
      <scroll-view class="category-list" scroll-y :show-scrollbar="false">
        <view
          v-for="category in categoryOptions"
          :key="category.name"
          class="category-item"
          :class="{ selected: selectedCategory === category.name }"
          @tap="selectCategory(category)"
        >
          <text>{{ category.name }}</text><text class="category-count">{{ category.count }}</text>
        </view>
      </scroll-view>

      <scroll-view class="brand-list" scroll-y :show-scrollbar="false" @scrolltolower="loadMore">
        <view v-for="shop in shops" :key="shop.storeId" class="brand-card" @tap="openShop(shop)">
          <view class="brand-cover" :class="'cover-' + (shop.tone || 'fashion')">
            <image v-if="shop.logoUrl" class="cover-logo" :src="shop.logoUrl" mode="aspectFill" />
            <view v-else class="cover-sun"></view>
            <text class="cover-brand">{{ shop.brandName }}</text>
            <text class="cover-edition">{{ shop.categoryName }}</text>
          </view>
          <view class="brand-info">
            <view class="brand-heading">
              <text class="brand-name">{{ shop.brandName }}</text>
              <text class="brand-category">{{ shop.categoryName }}</text>
            </view>
            <text class="shop-name">{{ shop.storeName }}</text>
            <text class="shop-location">位置：{{ shop.floor || '楼层待完善' }} · 云汇广场</text>
            <text class="shop-hours">{{ shop.businessHours || '营业时间暂无信息' }}</text>
            <text v-if="shop.address" class="shop-address">{{ shop.address }}</text>
          </view>
        </view>
        <view v-if="loaded && shops.length === 0" class="empty-state">
          <view class="empty-mark"><mall-icon name="search" size="48" /></view>
          <text>没有找到相关店铺</text>
          <text class="empty-hint">试试更换分类、楼层或关键词</text>
        </view>
        <view v-if="shops.length && shops.length < total" class="load-more-hint">上拉加载更多门店</view>
        <view v-else-if="shops.length" class="load-more-hint">已显示全部门店</view>
      </scroll-view>
    </view>
    <page-loading />
  </view>
</template>

<script>
import MallIcon from '../../components/mall-icon/mall-icon.vue';
import { merchantApi } from '../../services/api';

const guideCategories = [
  { name: '全部', category: null },
  { name: '餐饮', category: 1 },
  { name: '购物', category: 2 },
  { name: '娱乐', category: 3 },
  { name: '生活', category: 4 },
  { name: '停车', category: 5 },
  { name: '其他', category: 0 }
];
const guideFloors = ['全部楼层', '7F', '6F', '5F', '4F', '3F', '2F', '1F', 'B1', 'B2'];

export default {
  components: { MallIcon },
  data() {
    return {
      statusBarHeight: 20,
      shops: [],
      total: 0,
      pageNo: 1,
      pageSize: 20,
      loading: false,
      loaded: false,
      requestSeq: 0,
      categories: guideCategories.map((item) => ({ ...item, count: 0 })),
      floors: guideFloors,
      selectedCategory: '全部',
      selectedFloor: '全部楼层',
      keyword: '',
      appliedKeyword: ''
    };
  },
  computed: {
    categoryOptions() {
      return this.categories;
    }
  },
  onLoad(options) {
    const systemInfo = uni.getSystemInfoSync();
    this.statusBarHeight = systemInfo.statusBarHeight || 20;
    if (options && options.category !== undefined && options.category !== '') {
      const selected = this.categories.find((item) => String(item.category) === String(options.category));
      if (selected) this.selectedCategory = selected.name;
    }
    if (options && options.floor && this.floors.includes(options.floor)) this.selectedFloor = options.floor;
    if (options && options.keyword) {
      this.keyword = options.keyword;
      this.appliedKeyword = options.keyword;
    }
    this.loadCategoryCounts();
    this.loadStores(true);
  },
  methods: {
    goBack() {
      const pages = getCurrentPages();
      if (pages.length > 1) uni.navigateBack();
      else uni.switchTab({ url: '/pages/home/home' });
    },
    selectCategory(category) {
      this.selectedCategory = category.name;
      this.loadStores(true);
    },
    selectFloor(floor) {
      this.selectedFloor = floor;
      this.loadStores(true);
    },
    search() {
      this.appliedKeyword = this.keyword.trim();
      this.loadStores(true);
    },
    clearSearch() {
      this.keyword = '';
      this.appliedKeyword = '';
      this.loadStores(true);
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
        console.warn('[brand-guide] 商户分类统计暂不可用', error);
      }
    },
    async loadStores(reset) {
      if (!reset && this.loading) return;
      if (reset) {
        this.requestSeq += 1;
      } else if (this.shops.length >= this.total) {
        return;
      }
      const selected = this.categories.find((item) => item.name === this.selectedCategory);
      const params = { pageNo: reset ? 1 : this.pageNo, pageSize: this.pageSize };
      if (selected && selected.category !== null) params.category = selected.category;
      if (this.selectedFloor !== '全部楼层') params.floor = this.selectedFloor;
      if (this.appliedKeyword) params.keyword = this.appliedKeyword;
      const requestSeq = this.requestSeq;
      this.loading = true;
      try {
        const result = await merchantApi.getStores(params);
        if (requestSeq !== this.requestSeq) return;
        const list = (result && result.list) || [];
        this.shops = reset ? list : this.shops.concat(list);
        this.total = Number((result && result.total) || 0);
        this.pageNo = params.pageNo + 1;
      } catch (error) {
        if (requestSeq !== this.requestSeq) return;
        uni.showToast({ title: error.message || '门店加载失败', icon: 'none' });
      } finally {
        if (requestSeq === this.requestSeq) {
          this.loading = false;
          this.loaded = true;
        }
      }
    },
    loadMore() {
      this.loadStores(false);
    },
    openShop(shop) {
      const details = [shop.storeName, shop.floor, shop.businessHours].filter(Boolean).join(' · ');
      uni.showToast({ title: details || shop.brandName, icon: 'none' });
    }
  }
};
</script>

<style lang="scss" scoped>
.brand-guide-page { display: flex; flex-direction: column; height: 100vh; color: $ink-900; background: $bg; overflow: hidden; }
.guide-header { flex: 0 0 auto; padding: 0 28rpx 14rpx; background: #fffdfa; box-shadow: 0 4rpx 14rpx rgba(82,62,40,.04); }
.status-bar { width: 100%; }
.nav-bar { position: relative; display: flex; align-items: center; justify-content: center; height: 80rpx; }
.back-button { position: absolute; left: 0; width: 60rpx; color: $ink-700; font-size: 58rpx; line-height: 1; }
.nav-title { color: $ink-900; font-size: 34rpx; font-weight: 700; }
.nav-placeholder { position: absolute; right: 0; width: 52rpx; height: 52rpx; }
.search-box { display: flex; align-items: center; height: 74rpx; padding: 0 18rpx; border: 1rpx solid $ink-100; border-radius: 16rpx; background: #f4f3f1; }
.search-box :deep(.mall-icon) { margin-right: 12rpx; transform: scale(.76); transform-origin: center; }
.search-input { flex: 1; min-width: 0; color: $ink-700; font-size: 24rpx; }
.search-placeholder { color: #aaa197; }
.search-clear { padding: 0 10rpx; color: $ink-400; font-size: 34rpx; }
.floor-scroll { margin-top: 14rpx; white-space: nowrap; }
.floor-row { display: inline-flex; align-items: center; }
.floor-chip { margin-right: 10rpx; padding: 8rpx 15rpx; border: 1rpx solid $ink-100; border-radius: 10rpx; background: #fff; color: $ink-500; font-size: 20rpx; }
.floor-chip.selected { border-color: $gold-400; background: $brand-50; color: $brand-600; font-weight: 600; }
.guide-content { display: flex; flex: 1; min-height: 0; overflow: hidden; }
.category-list { flex: 0 0 150rpx; width: 150rpx; height: 100%; background: #f0f1f3; }
.category-item { position: relative; display: flex; align-items: baseline; justify-content: center; min-height: 86rpx; padding: 25rpx 8rpx; color: $ink-700; font-size: 24rpx; }
.category-item.selected { background: #fff; color: $brand-600; font-weight: 700; }
.category-item.selected::before { position: absolute; top: 24rpx; bottom: 24rpx; left: 0; width: 5rpx; border-radius: 0 5rpx 5rpx 0; background: $brand-500; content: ''; }
.category-count { margin-left: 5rpx; color: $ink-400; font-size: 17rpx; font-weight: 400; }
.brand-list { flex: 1; width: 0; height: 100%; padding: 15rpx 15rpx 24rpx; box-sizing: border-box; }
.brand-card { display: flex; align-items: center; margin-bottom: 14rpx; padding: 18rpx; border: 1rpx solid rgba(235,228,218,.8); border-radius: 18rpx; background: #fff; box-shadow: 0 5rpx 14rpx rgba(82,62,40,.045); }
.brand-cover { position: relative; display: flex; flex: 0 0 166rpx; flex-direction: column; justify-content: flex-end; width: 166rpx; height: 166rpx; padding: 11rpx; border-radius: 12rpx; color: #fff; overflow: hidden; box-sizing: border-box; }
.cover-logo { position: absolute; inset: 0; width: 100%; height: 100%; opacity: .76; }
.brand-cover::before { position: absolute; top: -25rpx; right: -12rpx; width: 145rpx; height: 210rpx; transform: rotate(20deg); border: 1rpx solid rgba(255,255,255,.5); border-radius: 50% 50% 4% 4%; content: ''; }
.brand-cover::after { position: absolute; top: 0; right: 38rpx; width: 55rpx; height: 100%; transform: skewX(-18deg); border-left: 1rpx solid rgba(255,255,255,.28); border-right: 1rpx solid rgba(255,255,255,.18); content: ''; }
.cover-sun { position: absolute; top: 19rpx; right: 19rpx; width: 58rpx; height: 58rpx; border-radius: 50%; background: rgba(255,255,255,.18); }
.cover-brand,.cover-edition { position: relative; z-index: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cover-brand { font-family: Georgia,'Times New Roman',serif; font-size: 21rpx; font-weight: 700; letter-spacing: .5rpx; }
.cover-edition { margin-top: 5rpx; font-size: 10rpx; letter-spacing: .5rpx; opacity: .82; }
.cover-fashion { background: linear-gradient(135deg,#283a36,#51645a 50%,#b79265); }.cover-jewelry { background: linear-gradient(135deg,#4d171b,#8f3931 55%,#d09b57); }.cover-boutique { background: linear-gradient(135deg,#72634e,#b09b7f 48%,#e7d4b6); }.cover-menswear { background: linear-gradient(135deg,#34404a,#6e7a7d 48%,#b8a78b); }.cover-dining { background: linear-gradient(135deg,#482a20,#9b5c36 50%,#d7aa73); }.cover-coffee { background: linear-gradient(135deg,#44362b,#927254 52%,#d5bd94); }.cover-cinema { background: linear-gradient(135deg,#1e263b,#534a66 50%,#ac8062); }
.brand-info { flex: 1; min-width: 0; margin-left: 16rpx; }
.brand-heading { display: flex; align-items: center; justify-content: flex-start; min-width: 0; }
.brand-name { flex: 0 1 auto; max-width: calc(100% - 100rpx); min-width: 0; overflow: hidden; color: $ink-900; font-size: 26rpx; font-weight: 700; text-overflow: ellipsis; white-space: nowrap; }
.brand-category { flex: 0 0 auto; margin-left: 10rpx; padding: 4rpx 10rpx; border-radius: 8rpx 0 8rpx 8rpx; background: #f4e0b6; color: #8b6337; font-size: 17rpx; }
.shop-name { display: block; margin-top: 7rpx; overflow: hidden; color: $ink-700; font-size: 22rpx; text-overflow: ellipsis; white-space: nowrap; }
.shop-location,.shop-hours,.shop-address { display: block; margin-top: 6rpx; overflow: hidden; color: $ink-400; font-size: 18rpx; text-overflow: ellipsis; white-space: nowrap; }
.shop-hours { color: #8a6842; }
.load-more-hint { padding: 22rpx 0 30rpx; color: $ink-400; font-size: 20rpx; text-align: center; }
.empty-state { display: flex; flex-direction: column; align-items: center; padding: 180rpx 15rpx 0; color: $ink-400; font-size: 23rpx; }
.empty-mark { display: flex; align-items: center; justify-content: center; width: 90rpx; height: 90rpx; margin-bottom: 18rpx; border: 2rpx solid $ink-200; border-radius: 50%; color: $gold-600; font-size: 50rpx; }
.empty-hint { margin-top: 8rpx; color: #aaa197; font-size: 18rpx; }
</style>

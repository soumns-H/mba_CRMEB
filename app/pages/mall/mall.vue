<template>
  <view class="page mall-page">
    <PageHeader title="积分商城" background-color="#FAF7F0" fallback-url="/pages/home/home" />

    <view class="points-card">
      <view>
        <text class="eyebrow">YUNHUI POINTS MALL</text>
        <text class="points-label">可用积分</text>
        <text class="points-value">{{ pointsBalance.toLocaleString() }}</text>
      </view>
      <view class="points-mark"><mall-icon name="points" size="54" /></view>
    </view>

    <view v-if="demo" class="demo-note">商城为演示模式，兑换不会扣除会员积分</view>
    <view class="tabs">
      <view :class="['tab', { active: activeTab === 'goods' }]" @tap="switchTab('goods')">兑换好物</view>
      <view :class="['tab', { active: activeTab === 'orders' }]" @tap="switchTab('orders')">我的兑换</view>
    </view>

    <view v-if="pageError[activeTab]" class="demo-note" @tap="switchTab(activeTab)">加载失败，点击重试</view>
    <view v-if="visibleTab === 'goods'" class="enter-left">
      <view v-if="!goodsLoading && !goods.length && !pageError.goods" class="state">暂无可兑换商品</view>
      <view v-else class="goods-grid">
        <view v-for="item in goods" :key="item.id" class="goods-card" @tap="openGoods(item)">
          <image v-if="item.coverUrl" @error="item.coverUrl = ''" class="goods-cover" :src="item.coverUrl" mode="aspectFill" />
          <view v-else class="goods-cover goods-cover-placeholder"><text>云汇好礼</text></view>
          <view class="goods-info">
            <text class="goods-name">{{ item.name }}</text>
            <text class="goods-subtitle">{{ item.subTitle || '会员积分专享' }}</text>
            <view class="goods-price-row">
              <text class="goods-price">{{ Number(item.pointsPrice || 0).toLocaleString() }} 积分</text>
              <text class="goods-stock">{{ item.stock ? '余 ' + item.stock : '已兑完' }}</text>
            </view>
          </view>
        </view>
      </view>
      <view v-if="goods.length && goods.length < goodsTotal" class="load-more" @tap="loadMoreGoods">
        继续上滑加载
      </view>
      <view v-else-if="goods.length" class="load-more">已经到底了</view>
    </view>

    <view v-else class="enter-right">
      <view v-if="!ordersLoading && !orders.length && !pageError.orders" class="state">还没有兑换记录</view>
      <view v-else class="order-list">
        <view v-for="order in orders" :key="order.orderNo" class="order-card">
          <view class="order-head">
            <text class="order-no">{{ order.orderNo }}</text>
            <text class="order-status">{{ order.statusName || statusLabel(order.status) }}</text>
          </view>
          <view v-for="item in (order.items || [])" :key="item.goodsId" class="order-item">
            <image v-if="item.goodsCover" @error="item.goodsCover = ''" class="order-cover" :src="item.goodsCover" mode="aspectFill" />
            <view v-else class="order-cover order-cover-placeholder"><mall-icon name="gift" size="48" /></view>
            <view class="order-copy">
              <text class="order-goods-name">{{ item.goodsName }}</text>
              <text class="order-meta">{{ item.specification }} {{ item.quantity }} 件 · {{ Number(item.totalPoints || 0).toLocaleString() }} 积分</text>
            </view>
          </view>
          <text v-if="order.pickupLocation" class="modal-subtitle">提货地点 · {{ order.pickupLocation }}</text>
          <view class="order-footer">
            <text>{{ order.createTime || '' }}</text>
            <view v-if="order.status === 2" class="cancel-button" @tap="cancelOrder(order)">取消兑换</view>
            <view v-if="order.status === 2" class="cancel-button show-code" @tap="showCode(order)">查看核销码</view>
            <text v-else-if="order.verifiedAt">{{ order.verifiedAt }} 已核销</text>
            <text v-else-if="order.cancelledAt">积分已退回</text>
          </view>
        </view>
      </view>
      <view v-if="orders.length < ordersTotal" class="load-more" @tap="loadOrders(false)">加载更多记录</view>
    </view>

    <view v-if="ticket" class="modal-mask">
      <view class="goods-modal ticket">
        <view class="modal-close" aria-label="关闭" @tap="closeTicket"><mall-icon name="close" size="44" /></view>
        <text class="modal-name">到店核销码</text>
        <text class="modal-detail">{{ ticket.items[0].goodsName }} × {{ ticket.items[0].quantity }}</text>
        <image v-if="qr" class="ticket-image" :src="qr" mode="aspectFit" />
        <text class="verify-value">{{ ticket.verifyCode }}</text>
        <text class="modal-detail">{{ ticket.pickupLocation || '到店后向工作人员出示' }}</text>
        <text class="modal-subtitle">仅限本人使用，请勿转发核销码</text>
        <view class="redeem-button" @tap="showCode(ticket)">刷新核销状态</view>
      </view>
    </view>

    <view v-if="selectedGoods" class="modal-mask">
      <view class="goods-modal" @tap.stop>
        <view class="modal-close" aria-label="关闭" @tap="closeDetail"><mall-icon name="close" size="44" /></view>
        <image v-if="selectedGoods.imageUrl || selectedGoods.coverUrl" class="modal-cover" :src="selectedGoods.imageUrl || selectedGoods.coverUrl" @error="imageFailed" mode="aspectFill" />
        <view v-else class="modal-cover goods-cover-placeholder"><text>云汇好礼</text></view>
        <text class="modal-name">{{ selectedGoods.name }}</text>
        <text class="modal-subtitle">{{ selectedGoods.subTitle || '会员积分专享' }}</text>
        <text class="modal-detail">{{ selectedGoods.detail || '会员积分专享好礼' }}</text>
        <view class="modal-meta">
          <text v-if="selectedGoods.specification">规格 · {{ selectedGoods.specification }}</text>
          <text>提货地点 · {{ selectedGoods.pickupLocation || '到店自提' }}</text>
          <text class="goods-price">{{ Number(selectedGoods.pointsPrice || 0).toLocaleString() }} 积分 / 件</text>
          <text>剩余 {{ selectedGoods.stock }} 件 <text v-if="selectedGoods.perMemberLimit">· 每人限兑 {{ selectedGoods.perMemberLimit }} 件，已兑 {{ selectedGoods.exchanged || 0 }} 件</text></text>
        </view>
        <view class="quantity-row">
          <text>兑换数量</text>
          <view class="stepper">
            <view @tap="changeQuantity(-1)"><mall-icon name="minus" size="28" /></view><text>{{ quantity }}</text><view @tap="changeQuantity(1)"><mall-icon name="plus" size="28" /></view>
          </view>
        </view>
        <view class="redeem-button" :class="{ disabled: redeeming || !!blocked }" @tap="confirmRedeem">
          {{ redeeming ? '处理中…' : blocked || `确认兑换 · ${Number(selectedGoods.pointsPrice * quantity).toLocaleString()} 积分` }}
        </view>
      </view>
    </view>
    <page-loading :active="goodsLoading || ordersLoading || redeeming || checking" />
  </view>
</template>

<script>
import qrcode from 'qrcode-generator';
import { getSessionVersion, createIdempotencyKey } from '../../services/request';
import PageHeader from '../../components/page-header/page-header.vue';
import { WECHAT_MINI } from '../../services/config';
import { ensureAppLogin } from '../../services/auth';
import { MOCK_MODE } from '../../services/mock';
import { mallApi, pointsApi } from '../../services/api';

export default {
  components: { PageHeader },
  data() {
    return {
      demo: MOCK_MODE && !WECHAT_MINI,
      session: getSessionVersion(),
      pageError: { goods: false, orders: false },
      ticket: null,
      ticketVersion: 0,
      qr: '',
      checking: false,
      pending: null,
      ordersPageNo: 1,
      ordersTotal: 0,
      activeTab: 'goods',
      pointsBalance: 0,
      goods: [],
      goodsTotal: 0,
      goodsPageNo: 1,
      goodsLoading: false,
      orders: [],
      ordersLoading: false,
      selectedGoods: null,
      quantity: 1,
      redeeming: false
    };
  },
  computed: {
    blocked() {
      const item = this.selectedGoods;
      if (!item) return '';
      if (item.stock < this.quantity) return '库存不足';
      if (item.perMemberLimit && this.quantity + (item.exchanged || 0) > item.perMemberLimit) return '已达限兑数量';
      if (!this.demo && item.pointsPrice * this.quantity > this.pointsBalance) return '可用积分不足';
      return '';
    },
    visibleTab() {
      // 首次切换时旧内容保留到目标数据就绪，失败后允许用户重试。
      if (this.activeTab === 'orders' && this.ordersLoading && !this.orders.length && this.goods.length) return 'goods';
      if (this.activeTab === 'goods' && this.goodsLoading && !this.goods.length && this.orders.length) return 'orders';
      return this.activeTab;
    }
  },
  onLoad(options) {
    if (options && options.tab === 'orders') this.activeTab = 'orders';
  },
  async onShow() {
    this.clearTicket();
    if (this.session !== getSessionVersion()) this.resetSession();
    try {
      if (WECHAT_MINI) await ensureAppLogin();
      if (this.session !== getSessionVersion()) this.resetSession();
      if (!this.redeeming) await Promise.all([this.loadBalance(), this.loadPage(this.activeTab, true)]);
    } catch (error) {
      this.resetSession();
      this.warn(error);
    }
  },
  onHide() {
    this.clearTicket();
  },
  onReachBottom() {
    this.loadPage(this.activeTab, false);
  },
  methods: {
    warn(error) {
      uni.showToast({ title: error.message || '请求失败，请重试', icon: 'none' });
    },
    resetSession() {
      this.session = getSessionVersion();
      this.selectedGoods = this.pending = null;
      this.pointsBalance = this.goodsTotal = this.ordersTotal = 0;
      this.pageError = { goods: false, orders: false };
      this.goods = [];
      this.orders = [];
      this.goodsLoading = this.ordersLoading = this.redeeming = this.checking = false;
      this.clearTicket();
    },
    async loadBalance() {
      const version = this.session;
      try {
        const account = await pointsApi.getAccount();
        if (version === getSessionVersion()) this.pointsBalance = Number(account.balance);
      } catch (error) {
        this.warn(error);
      }
    },
    async loadPage(tab, reset) {
      const loading = tab + 'Loading';
      if (this[loading] || (!reset && this[tab].length >= this[tab + 'Total'])) return;
      const version = this.session;
      const pageNo = reset ? 1 : this[tab + 'PageNo'] + 1;
      this[loading] = true;
      this.pageError[tab] = false;
      try {
        const query = tab === 'goods' ? mallApi.getGoodsPage : mallApi.getOrders;
        const result = await query({ pageNo, pageSize: 12 });
        if (version !== getSessionVersion()) return;
        this[tab + 'PageNo'] = pageNo;
        this[tab] = reset ? result.list : this[tab].concat(result.list);
        this[tab + 'Total'] = Number(result.total);
      } catch (error) {
        if (version !== getSessionVersion()) return;
        this.pageError[tab] = true;
        this.warn(error);
      } finally {
        if (version === this.session) this[loading] = false;
      }
    },
    loadMoreGoods() { return this.loadPage('goods', false); },
    loadOrders(reset = true) { return this.loadPage('orders', reset); },
    switchTab(tab) {
      if (this.redeeming || this.checking || this.goodsLoading || this.ordersLoading) return;
      this.activeTab = tab;
      this.loadPage(tab, true);
    },
    openGoods(item) {
      if (this.redeeming || this.goodsLoading || this.ordersLoading) return;
      this.selectedGoods = item;
      this.quantity = 1;
    },
    imageFailed() {
      const item = this.selectedGoods;
      if (!item) return;
      if (item.imageUrl && item.imageUrl !== item.coverUrl) item.imageUrl = '';
      else item.coverUrl = item.imageUrl = '';
    },
    closeDetail() {
      if (!this.redeeming) this.selectedGoods = null;
    },
    changeQuantity(delta) {
      const item = this.selectedGoods;
      if (!item || this.redeeming) return;
      const limit = item.perMemberLimit ? item.perMemberLimit - (item.exchanged || 0) : 99;
      this.quantity = Math.max(1, Math.min(99, limit, item.stock, this.quantity + delta));
    },
    confirmRedeem() {
      const item = this.selectedGoods;
      if (!item || this.blocked || this.redeeming) return;
      const needed = item.pointsPrice * this.quantity;
      uni.showModal({
        title: '确认兑换',
        content: this.demo ? '本次仅演示商品兑换，不扣除会员积分。' :
          item.name + ' × ' + this.quantity + '，将扣除 ' + needed + ' 积分，剩余 ' + (this.pointsBalance - needed) + ' 积分。到店请出示核销码。',
        success: result => {
          if (result.confirm && this.selectedGoods === item) this.submitOrder(item);
        }
      });
    },
    async submitOrder(item) {
      const version = this.session;
      if (this.redeeming || this.blocked || version !== getSessionVersion()) return;
      const payload = { goodsId: item.id, quantity: this.quantity, unitPoints: item.pointsPrice };
      // 超时后重复提交相同商品、数量及价格时复用请求号，避免重复扣分。
      const signature = JSON.stringify(payload);
      if (this.pending?.signature !== signature) this.pending = { signature, key: createIdempotencyKey() };
      this.redeeming = true;
      try {
        const order = await mallApi.createOrder(payload, this.pending.key);
        if (version !== getSessionVersion()) return;
        this.pending = null;
        this.selectedGoods = null;
        this.activeTab = 'orders';
        if (!this.demo) this.pointsBalance = order.balance;
        this.presentTicket(order);
        await this.loadOrders();
      } catch (error) {
        if (version !== getSessionVersion()) return;
        if (error.statusCode === 409 || error.statusCode === 404) {
          this.selectedGoods = this.pending = null;
          await Promise.all([this.loadBalance(), this.loadPage('goods', true)]);
        }
        if (!error.statusCode || error.statusCode >= 500) {
          uni.showToast({ title: '结果未确认，请查兑换记录或原样重试', icon: 'none' });
        } else this.warn(error);
      } finally {
        if (version === this.session) this.redeeming = false;
      }
    },
    clearTicket() {
      this.ticket = null;
      this.qr = '';
      this.ticketVersion = (this.ticketVersion || 0) + 1;
    },
    closeTicket() {
      this.clearTicket();
      this.loadOrders();
    },
    presentTicket(order) {
      this.clearTicket();
      if (order.status !== 2 || !order.verifyCode) return;
      this.ticket = order;
      const qr = qrcode(0, 'M');
      qr.addData(order.verifyCode);
      qr.make();
      this.qr = qr.createDataURL(7, 28);
    },
    async showCode(order) {
      if (this.checking || this.redeeming || this.ordersLoading) return;
      this.checking = true;
      const version = this.session;
      const view = this.ticketVersion;
      try {
        const current = await mallApi.getOrder(order.orderNo);
        if (version !== getSessionVersion() || view !== this.ticketVersion) return;
        this.presentTicket(current);
        if (!this.ticket) {
          await this.loadOrders();
          uni.showToast({ title: current.statusName || '核销码不可用', icon: 'none' });
        }
      } catch (error) {
        this.clearTicket();
        this.warn(error);
      } finally {
        if (version === this.session) this.checking = false;
      }
    },
    cancelOrder(order) {
      if (this.redeeming || this.ordersLoading || this.checking || order.status !== 2) return;
      uni.showModal({
        title: '取消兑换',
        content: '取消后将退回 ' + order.totalPoints + ' 积分，核销码同时失效。确定取消吗？',
        success: result => { if (result.confirm) this.refund(order); }
      });
    },
    async refund(order) {
      const version = this.session;
      if (version !== getSessionVersion() || this.redeeming) return;
      this.redeeming = true;
      try {
        const result = await mallApi.cancelOrder(order.orderNo);
        if (version !== getSessionVersion()) return;
        this.pending = null;
        this.clearTicket();
        if (!this.demo) this.pointsBalance = result.balance;
        uni.showToast({ title: '已取消并退回积分', icon: 'none' });
      } catch (error) {
        this.warn(error);
      } finally {
        if (version === this.session) {
          await this.loadOrders();
          this.redeeming = false;
        }
      }
    },
    statusLabel(status) {
      return ({ 2: '待核销', 3: '已核销', 4: '已取消' })[status] || '未知状态';
    }
  }
};
</script>

<style lang="scss" scoped>
.mall-page { min-height: 100vh; padding: 20rpx 24rpx 56rpx; background: #f5f3ef; }
.demo-note { margin: 18rpx 0; color: #866744; font-size: 23rpx; text-align: center; }
.points-card { display: flex; align-items: center; justify-content: space-between; margin-bottom: 20rpx; padding: 28rpx 32rpx; border-radius: 22rpx; background: linear-gradient(125deg, #f4e6cc, #d8bd8f); color: #493927; }
.eyebrow, .points-label, .points-value { display: block; }
.eyebrow { color: #8b6844; font-size: 17rpx; letter-spacing: 2rpx; }
.points-label { margin-top: 14rpx; font-size: 23rpx; }
.points-value { margin-top: 4rpx; font-size: 42rpx; font-weight: 700; }
.points-mark { display: flex; align-items: center; justify-content: center; width: 86rpx; height: 86rpx; border: 2rpx solid rgba(255,255,255,.7); border-radius: 50%; color: #a87b44; font-size: 36rpx; }
.tabs { display: flex; margin-bottom: 18rpx; border-radius: 16rpx; background: #fff; }
.tab { position: relative; flex: 1; padding: 22rpx 0; color: #7f7469; font-size: 27rpx; text-align: center; }
.tab.active { color: #9a6d3d; font-weight: 700; }
.tab.active::after { position: absolute; right: 35%; bottom: 8rpx; left: 35%; height: 5rpx; border-radius: 10rpx; background: #c39b61; content: ''; }
.state { padding: 180rpx 20rpx; color: #9a9188; font-size: 26rpx; text-align: center; }
.goods-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16rpx; }
.goods-card { overflow: hidden; border-radius: 18rpx; background: #fff; box-shadow: 0 4rpx 16rpx rgba(62,48,33,.05); }
.goods-cover { display: block; width: 100%; height: 250rpx; background: #eee8df; }
.goods-cover-placeholder { display: flex; align-items: center; justify-content: center; background: linear-gradient(145deg, #f1e1c3, #e4d0aa); color: #956c3f; font-size: 24rpx; }
.goods-info { padding: 16rpx; }
.goods-name, .goods-subtitle { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.goods-name { color: #352d25; font-size: 25rpx; font-weight: 600; }
.goods-subtitle { margin-top: 8rpx; color: #958a7e; font-size: 20rpx; }
.goods-price-row { display: flex; align-items: baseline; justify-content: space-between; margin-top: 16rpx; }
.goods-price { color: #b36632; font-size: 24rpx; font-weight: 700; }
.goods-stock { color: #a69d92; font-size: 18rpx; }
.load-more { padding: 24rpx 0; color: #a1988d; font-size: 21rpx; text-align: center; }
.order-list { display: flex; flex-direction: column; gap: 16rpx; }
.order-card { padding: 22rpx; border-radius: 18rpx; background: #fff; box-shadow: 0 4rpx 16rpx rgba(62,48,33,.04); }
.order-head, .order-footer { display: flex; align-items: center; justify-content: space-between; gap: 12rpx; }
.order-head { padding-bottom: 18rpx; border-bottom: 1rpx solid #f0ece6; }
.order-no { overflow: hidden; color: #8d8378; font-size: 19rpx; text-overflow: ellipsis; white-space: nowrap; }
.order-status { color: #a46f38; font-size: 21rpx; }
.order-item { display: flex; align-items: center; padding: 18rpx 0; }
.order-cover { width: 94rpx; height: 94rpx; margin-right: 18rpx; border-radius: 12rpx; background: #eee8df; }
.order-cover-placeholder { display: flex; align-items: center; justify-content: center; color: #a27748; font-size: 30rpx; }
.order-copy { display: flex; flex: 1; flex-direction: column; min-width: 0; }
.order-goods-name { overflow: hidden; color: #392f26; font-size: 25rpx; text-overflow: ellipsis; white-space: nowrap; }
.order-meta { margin-top: 10rpx; color: #9a8f83; font-size: 21rpx; }
.ticket { text-align: center; }
.ticket-image { display: block; width: 376rpx; height: 376rpx; margin: 16rpx auto; }
.show-code { background: #966535; color: white; }
.order-footer { margin-top: 16rpx; flex-wrap: wrap; }
.order-footer text:first-child { margin-right: auto; }
.modal-meta { overflow-wrap: anywhere; }
.verify-value { color: #a26031; font-size: 28rpx; font-weight: 700; letter-spacing: 2rpx; }
.order-footer { color: #aaa197; font-size: 19rpx; }
.cancel-button { padding: 10rpx 20rpx; border: 1rpx solid #d6c5aa; border-radius: 99rpx; color: #8e6741; }
.modal-mask { position: fixed; z-index: 30; inset: 0; display: flex; align-items: flex-end; background: rgba(25,20,15,.46); }
.goods-modal { position: relative; width: 100%; max-height: 88vh; overflow-y: auto; padding: 26rpx 30rpx 40rpx; border-radius: 28rpx 28rpx 0 0; background: #fffdf9; }
.modal-close { position: absolute; z-index: 1; top: 28rpx; right: 30rpx; color: #72665a; font-size: 44rpx; line-height: 1; }
.modal-cover { display: block; width: 100%; height: 330rpx; margin-bottom: 24rpx; border-radius: 18rpx; background: #eee8df; }
.modal-name, .modal-subtitle, .modal-detail { display: block; overflow-wrap: anywhere; word-break: break-all; }
.modal-name { color: #342b23; font-size: 32rpx; font-weight: 700; }
.modal-subtitle { margin-top: 8rpx; color: #968a7e; font-size: 22rpx; }
.modal-detail { white-space: pre-wrap; margin-top: 20rpx; color: #6f655b; font-size: 23rpx; line-height: 1.6; }
.modal-meta { display: flex; flex-direction: column; gap: 10rpx; margin-top: 20rpx; color: #95897d; font-size: 20rpx; }
.quantity-row { display: flex; align-items: center; justify-content: space-between; margin-top: 24rpx; color: #51483e; font-size: 24rpx; }
.stepper { display: flex; align-items: center; gap: 22rpx; color: #493b2d; }
.stepper view:first-child, .stepper view:last-child { display: flex; align-items: center; justify-content: center; width: 48rpx; height: 48rpx; border-radius: 50%; background: #f3ece1; font-size: 30rpx; }
.redeem-button { margin-top: 28rpx; padding: 23rpx 18rpx; border-radius: 99rpx; background: linear-gradient(110deg, #c7a56d, #ad8952); color: #fff; font-size: 27rpx; font-weight: 700; text-align: center; }
.redeem-button.disabled { opacity: .55; }
</style>

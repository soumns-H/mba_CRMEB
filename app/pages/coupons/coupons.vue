<template>
  <view class="page coupons-page">
    <view class="coupons-page-header"><PageHeader title="超值好券" background-color="#FAF7F0" :show-back="false" /></view>
    <view class="tab-body" :class="[motion, { 'motion-pending': !motionReady }]">
      <view class="promo-banner">
        <view class="promo-copy">
          <text class="promo-kicker">YUNHUI MEMBER BENEFITS</text>
          <text class="promo-title">精选福利</text>
          <text class="promo-subtitle">到店出示 · 即享优惠</text>
          <view class="promo-tag">每人每款限领一张</view>
        </view>
        <view class="gift-scene">
          <view class="gift-box box-large"><view class="gift-ribbon"></view></view>
          <view class="gift-box box-small"><view class="gift-ribbon"></view></view>
          <view class="coupon-ticket"><mall-icon name="gift" size="48" /></view>
          <view class="sparkle sparkle-one">✦</view><view class="sparkle sparkle-two">✧</view>
        </view>
      </view>

      <view class="tabs">
        <view v-for="tab in tabs" :key="tab.key" :class="{ active: (target || current) === tab.key }"
          @tap="select(tab.key)">{{ tab.label }}</view>
      </view>
      <view v-if="demo" class="hint">演示模式 · 仅微信小程序支持真实领券和核销</view>
      <view v-for="row in rows" :key="current + row.id" class="voucher" :class="{ past: row.state && row.state !== 'available' }">
        <view class="value">
          <text class="price">¥{{ money(row.amount) }}</text>
          <text>{{ condition(row) }}</text>
        </view>
        <view class="info">
          <text class="name">{{ row.name }}</text>
          <text>{{ row.starts_on }} 至 {{ row.ends_on }}</text>
          <text v-if="row.description" class="description">{{ row.description }}</text>
          <view class="actions">
            <text v-if="current === 'offers'">{{ row.ticket_id ? '已领取' : '剩余 ' + row.remaining + ' 张' }}</text>
            <text v-else>{{ stateLabel(row.state) }}</text>
            <button class="primary action" hover-class="none" :disabled="soldOut(row)" @tap="act(row)">
              {{ actionLabel(row) }}
            </button>
          </view>
        </view>
      </view>
      <view v-if="error" class="hint" @tap="reload(false, retryView)">{{ error }} · 点击重试</view>
      <view v-else-if="ready && !rows.length" class="hint">
        {{ current === 'offers' ? '暂时没有可领取的优惠券' : '暂无' + stateLabel(current) + '的优惠券' }}
        <view v-if="current !== 'offers'" class="link" @tap="select('offers')">去领券 <text class="nav-next"></text></view>
      </view>
      <view v-else-if="rows.length < total" class="hint" @tap="reload(true)">加载更多</view>
    </view>
    <view v-if="ticket" class="shade">
      <view class="sheet">
        <view class="content">
          <view class="heading">
            <text>{{ notice || stateLabel(ticket.state) }}</text>
            <button class="close" hover-class="none" @tap="closeTicket">关闭</button>
          </view>
          <text class="name">{{ ticket.name }}</text>
          <text class="price">¥{{ money(ticket.amount) }} · {{ condition(ticket) }}</text>
          <text>{{ ticket.starts_on }} 至 {{ ticket.ends_on }}</text>
          <text v-if="ticket.description">{{ ticket.description }}</text>
          <template v-if="ticket.state === 'available' && ticket.code">
            <image v-if="qr" :src="qr" mode="aspectFit" class="qr" />
            <text class="code">{{ formatCode(ticket.code) }}</text>
            <text>请向店员出示核销码，请勿转发</text>
            <button class="primary refresh" hover-class="none" @tap="refreshTicket">刷新核销结果</button>
          </template>
          <text v-if="ticket.issued_at">到账时间 {{ ticket.issued_at }}</text>
          <template v-if="ticket.state === 'used'">
            <text>核销时间 {{ ticket.redeemed_at }}</text>
            <text>消费 ¥{{ money(ticket.spend) }} · 已抵扣 ¥{{ money(Math.min(ticket.spend, ticket.amount)) }}</text>
          </template>
          <text v-if="demo">演示券不可核销</text>
        </view>
      </view>
    </view>
    <page-loading :active="loading || !!busy" />
  </view>
</template>

<script>
import { startTabMotion, tabMotion } from '../../services/pageFeedback';
import qrcode from 'qrcode-generator';
import PageHeader from '../../components/page-header/page-header.vue';
import { couponApi } from '../../services/api';
import { ensureAppLogin } from '../../services/auth';
import { getSessionVersion } from '../../services/request';
import { takeCouponView } from '../../services/couponNavigation';
import { WECHAT_MINI } from '../../services/config';
import { MOCK_MODE } from '../../services/mock';

export default {
  components: { PageHeader },
  data() {
    return {
      motion: '',
      motionReady: false,
      tabs: [
        { key: 'offers', label: '领券中心' }, { key: 'available', label: '待使用' },
        { key: 'used', label: '已核销' }, { key: 'expired', label: '已过期' }
      ],
      demo: MOCK_MODE && !WECHAT_MINI,
      session: getSessionVersion(), target: '', retryView: '', ready: false,
      current: 'offers', rows: [], page: 0, total: 0, loading: false, error: '',
      ticket: null, qr: '', notice: '', busy: '', listVersion: 0, detailVersion: 0
    };
  },
  onShow() {
    this.motion = tabMotion(2);
    const session = getSessionVersion();
    if (session !== this.session) {
      this.session = session;
      this.rows = [];
      this.ready = false;
      this.page = this.total = 0;
      this.current = 'offers';
      this.closeTicket();
    }
    return this.reload(false, takeCouponView() || this.current);
  },
  onReady: startTabMotion,
  onHide() {
    this.motion = '';
    this.listVersion++;
    this.loading = false;
    this.target = '';
    // 仅保留本次登录的无券码列表，详情与核销凭证必须立即清理。
    this.closeTicket();
  },
  methods: {
    money(fen) { return Number((fen / 100).toFixed(2)); },
    condition(row) { return Number(row.min_spend) ? '满 ' + this.money(row.min_spend) + ' 元可用' : '无门槛'; },
    stateLabel(state) { return this.tabs.find(tab => tab.key === state)?.label || ''; },
    formatCode(code) { return code.match(/.{1,4}/g).join(' '); },
    soldOut(row) { return this.current === 'offers' && !row.ticket_id && row.remaining <= 0; },
    actionLabel(row) {
      if (this.current !== 'offers') return row.state === 'available' && !this.demo ? '出示券码' : '查看详情';
      return row.ticket_id ? '查看券' : this.soldOut(row) ? '已领完' : '立即领取';
    },
    select(key) {
      if ((this.target || this.current) === key) return;
      this.closeTicket();
      return this.reload(false, key);
    },
    async reload(more = false, view = this.current) {
      if (more && this.loading) return;
      const version = ++this.listVersion;
      this.target = view;
      this.loading = true;
      this.error = '';
      try {
        await ensureAppLogin();
        if (version !== this.listVersion) return;
        const params = { page: more ? this.page + 1 : 1, page_size: 20 };
        const result = view === 'offers' ? await couponApi.getTemplates(params)
          : await couponApi.getMine({ ...params, state: view });
        if (version !== this.listVersion || this.session !== getSessionVersion()) return;
        // 分类和对应列表同时提交，等待时不卸载当前内容。
        this.current = view;
        this.ready = true;
        this.page = params.page;
        this.total = result.total;
        this.rows = more ? this.rows.concat(result.list) : result.list;
      } catch (e) {
        if (version !== this.listVersion) return;
        this.retryView = view;
        this.error = e.message || '获取优惠券失败';
      } finally {
        if (version === this.listVersion) {
          this.target = '';
          this.loading = false;
        }
      }
    },
    closeTicket() {
      this.detailVersion++;
      this.busy = '';
      this.notice = '';
      this.ticket = null;
      this.qr = '';
    },
    refreshTicket() { return this.act(this.ticket, true); },
    async act(row, refresh = false) {
      if (!row || this.busy || (!refresh && (this.ticket || this.soldOut(row)))) return;
      if (this.loading) {
        if (this.target !== this.current) return;
        // 切回时可以直接操作原列表，较早发出的列表请求不能覆盖本次领券结果。
        this.listVersion++;
        this.loading = false;
        this.target = '';
      }
      const version = ++this.detailVersion;
      const claim = !refresh && this.current === 'offers' && !row.ticket_id;
      this.busy = row.id;
      try {
        const ticket = claim ? await couponApi.receive(row.id) : await couponApi.getDetail(row.ticket_id || row.id);
        if (version !== this.detailVersion || this.session !== getSessionVersion()) return;
        if (claim) {
          row.ticket_id = ticket.id;
          row.remaining = Math.max(0, row.remaining - 1);
        }
        const canShowCode = ticket.state === 'available' && ticket.code;
        if (!canShowCode) {
          this.qr = '';
        } else if (!this.qr || ticket.code !== this.ticket?.code) {
          try {
            const qr = qrcode(0, 'M');
            qr.addData(ticket.code);
            qr.make();
            this.qr = qr.createDataURL(7, 28);
          } catch {
            // 设备不支持二维码时仍可凭下方文字码核销。
            this.qr = '';
          }
        }
        this.notice = claim && canShowCode ? '领取成功 · 待使用' : refresh && canShowCode ? '尚未核销' : '';
        this.ticket = ticket;
        if (this.current !== 'offers' && ticket.state !== this.current) {
          // 保持列表位置，核销后直接移除该券，多页列表需重新对齐分页。
          if (this.rows.length < this.total) {
            await this.reload();
          } else {
            this.rows = this.rows.filter(item => item.id !== ticket.id);
            this.total = this.rows.length;
          }
        }
      } catch (e) {
        if (version !== this.detailVersion || this.session !== getSessionVersion()) return;
        if (refresh) this.notice = '刷新失败，请重试';
        else uni.showToast({ title: e.message || '操作失败，请重试', icon: 'none' });
      } finally {
        if (version === this.detailVersion) this.busy = '';
      }
    }
  }
};
</script>

<style lang="scss" scoped>
.coupons-page { min-height: 100vh; padding: 20rpx 14rpx 48rpx; background: #f5f4f1; }
.coupons-page-header { width: calc(100% + 28rpx); margin: -20rpx -14rpx 0; }
.promo-banner { position: relative; display: flex; height: 314rpx; margin-top: 20rpx; overflow: hidden; border-radius: 18rpx; background: linear-gradient(115deg, #fff8e9 0%, #f4e3bf 48%, #d7b574 100%); box-shadow: 0 8rpx 20rpx rgba(135,104,53,.12); }
.promo-banner::before { position: absolute; top: -100rpx; right: -90rpx; width: 390rpx; height: 500rpx; border-left: 2rpx solid rgba(255,255,255,.7); border-radius: 50%; transform: rotate(28deg); content: ''; }
.promo-copy { position: relative; z-index: 2; display: flex; flex-direction: column; width: 56%; padding: 40rpx 0 24rpx 52rpx; }
.promo-kicker { color: #99764a; font-size: 13rpx; letter-spacing: 1rpx; }
.promo-title { margin-top: 18rpx; color: #9e5f28; font-family: 'Songti SC', serif; font-size: 56rpx; font-weight: 700; line-height: 1; }
.promo-subtitle { margin-top: 14rpx; color: #684a2c; font-family: 'Songti SC', serif; font-size: 31rpx; font-weight: 600; }
.promo-tag { align-self: flex-start; margin-top: 23rpx; padding: 7rpx 16rpx; border-radius: 999rpx; background: #b28a51; color: #fffaf1; font-size: 16rpx; }
.gift-scene { position: absolute; top: 0; right: 0; width: 48%; height: 100%; }
.gift-box { position: absolute; bottom: 38rpx; border: 2rpx solid rgba(180,135,67,.32); background: linear-gradient(135deg,#fffefb,#f1dfbd); box-shadow: 0 8rpx 14rpx rgba(120,83,37,.1); }
.box-large { right: 38rpx; width: 130rpx; height: 116rpx; transform: rotate(4deg); }
.box-small { right: 154rpx; bottom: 30rpx; width: 96rpx; height: 82rpx; transform: rotate(-8deg); }
.gift-ribbon { position: absolute; top: 0; left: 45%; width: 16rpx; height: 100%; background: rgba(192,141,66,.64); }
.gift-ribbon::before { position: absolute; top: -24rpx; left: -27rpx; width: 56rpx; height: 28rpx; border: 5rpx solid #c69b5b; border-radius: 50% 50% 10% 50%; content: ''; }
.coupon-ticket { position: absolute; right: 22rpx; bottom: 174rpx; display: flex; align-items: center; justify-content: center; width: 92rpx; height: 58rpx; transform: rotate(14deg); border-radius: 9rpx; background: #a95735; color: #ffe7bc; font-size: 26rpx; box-shadow: 0 8rpx 12rpx rgba(91,52,32,.16); }
.sparkle { position: absolute; color: #fff7d7; }.sparkle-one { top: 56rpx; right: 62rpx; font-size: 30rpx; }.sparkle-two { top: 126rpx; right: 168rpx; font-size: 23rpx; }
.tabs, .actions, .heading { display: flex; align-items: center; justify-content: space-between; }
.tabs { margin: 18rpx 20rpx; color: #77726b; font-size: 27rpx; }
.tabs > view { transition: color .18s, border-color .18s; padding: 24rpx 8rpx 16rpx; border-bottom: 5rpx solid transparent; }
.tabs .active { border-color: #aa763e; color: #885321; font-weight: 600; }
.voucher { display: flex; align-items: stretch; margin: 20rpx 8rpx; background: white; border-radius: 20rpx; overflow: hidden; }
.value, .info, .content { display: flex; flex-direction: column; gap: 12rpx; font-size: 23rpx; }
.value { width: 214rpx; justify-content: center; align-items: center; text-align: center; color: #a65b20; background: #fff5e4; border-right: 2rpx dashed #e5cba5; }
.price { font-size: 36rpx; font-weight: 700; color: #a65b20; overflow-wrap: anywhere; }
.info { flex: 1; min-width: 0; padding: 26rpx; color: #736e67; overflow-wrap: anywhere; }
.name { font-size: 31rpx; font-weight: 600; color: #362a20; }
.description { white-space: pre-wrap; }
.actions { margin-top: 10rpx; }
.primary, .close { margin: 0; padding: 0 26rpx; line-height: 62rpx; font-size: 25rpx; border-radius: 50rpx; }
.primary { color: #fff; background: #995d29; }
.action { flex: 0 0 162rpx; height: 62rpx; padding: 0; white-space: nowrap; }
.close { color: #614327; background: #f7f3ec; }
.primary::after, .close::after { border: 0; }
.past .value, .past .price { color: #777; background: #f0eeea; }
.past .primary { background: #766e64; }
.hint { padding: 32rpx 0; text-align: center; font-size: 25rpx; color: #716858; }
.link { color: #995d29; margin-top: 30rpx; }
.shade { position: fixed; z-index: 999; inset: 0; display: flex; align-items: center; justify-content: center; background: rgba(31,23,13,.5); }
.sheet { width: 650rpx; max-height: 80vh; overflow-y: auto; overscroll-behavior: contain; background: white; border-radius: 30rpx; }
.content { align-items: center; text-align: center; padding: 28rpx 34rpx 42rpx; font-size: 26rpx; color: #706555; gap: 19rpx; overflow-wrap: anywhere; }
.heading { width: 100%; font-weight: 600; color: #8d5726; }
.qr { width: 350rpx; height: 350rpx; }
.code { font: bold 32rpx monospace; letter-spacing: 2rpx; color: #352c23; }
.refresh { margin-top: 10rpx; width: 100%; line-height: 80rpx; }
</style>

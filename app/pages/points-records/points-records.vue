<template>
  <view class="page points-page">
    <PageHeader title="积分明细" background-color="#FAF7F0" fallback-url="/pages/member/member" />

    <view class="balance-card">
      <view class="balance-top">
        <text class="balance-label">当前可用积分</text>
        <button class="daily" hover-class="none" :disabled="!account.signInPoints || account.signedToday || signing || loading" @tap="signIn">
          {{ account.signedToday ? '今日已签到' : account.signInPoints ? '签到 +' + account.signInPoints : '每日签到' }}
        </button>
      </view>
      <text class="balance-value">{{ Number(account.balance || 0).toLocaleString() }}</text>
      <view class="balance-meta">
        <text>累计获得 {{ Number(account.totalEarned || 0).toLocaleString() }}</text>
        <text>累计使用 {{ Number(account.totalUsed || 0).toLocaleString() }}</text>
      </view>
    </view>

    <view class="list-heading"><text>积分流水</text><text class="list-total">共 {{ total }} 条</text></view>
    <view v-if="!loading && !records.length" class="state">暂无积分记录</view>
    <view v-else class="record-list">
      <view v-for="item in records" :key="item.recordNo" class="record-card">
        <view class="record-main">
          <view class="record-copy">
            <text class="record-name">{{ item.changeTypeName }}{{ item.reversed ? ' · 已回退' : '' }}</text>
            <text class="record-time">{{ item.createTime || '—' }}</text>
            <text v-if="item.bizNo" class="record-biz">原流水 #{{ item.bizNo }}</text>
            <text v-if="item.remark && item.remark !== item.changeTypeName" class="record-remark">{{ item.remark }}</text>
          </view>
          <text class="record-amount" :class="{ income: Number(item.changeAmount) > 0, expense: Number(item.changeAmount) < 0 }">
            {{ Number(item.changeAmount) > 0 ? '+' : '' }}{{ Number(item.changeAmount || 0).toLocaleString() }}
          </text>
        </view>
        <view class="record-footer">
          <text>变动后余额 {{ Number(item.balanceAfter || 0).toLocaleString() }}</text>
          <text>流水 #{{ item.recordNo }}</text>
        </view>
      </view>
    </view>
    <view v-if="records.length && records.length < total" class="load-more" @tap="loadRecords()">
      加载更多
    </view>
    <view v-else-if="records.length" class="load-more reached">已显示全部记录</view>
    <page-loading />
  </view>
</template>

<script>
import PageHeader from '../../components/page-header/page-header.vue';
import { pointsApi } from '../../services/api';
import { ensureAppLogin } from '../../services/auth';

export default {
  components: { PageHeader },
  data() {
    return {
      account: { balance: 0, totalEarned: 0, totalUsed: 0 },
      records: [],
      total: 0,
      pageNo: 1,
      pageSize: 20,
      signing: false,
      loading: false
    };
  },
  onShow() {
    this.loadAccount();
    this.loadRecords(true);
  },
  onReachBottom() {
    this.loadRecords();
  },
  onPullDownRefresh() {
    this.loadRecords(true).finally(() => uni.stopPullDownRefresh());
    this.loadAccount();
  },
  methods: {
    async signIn() {
      if (this.signing || this.account.signedToday || this.loading || !this.account.signInPoints) return;
      this.signing = true;
      try {
        const result = await pointsApi.signIn();
        this.account = { ...this.account, ...result, signedToday: true };
        uni.showToast({ title: result.pointsAmount ? '签到成功 +' + result.pointsAmount : '今日已签到', icon: 'none' });
        await this.loadRecords(true);
      } catch (error) {
        uni.showToast({ title: error.message || '签到失败，请重试', icon: 'none' });
      } finally {
        this.signing = false;
      }
    },
    async loadAccount() {
      try {
        await ensureAppLogin();
        this.account = await pointsApi.getAccount();
      } catch (error) {
        uni.showToast({ title: error.message || '积分账户暂不可用', icon: 'none' });
      }
    },
    async loadRecords(reset = false) {
      if (this.loading || (!reset && this.records.length >= this.total && this.total > 0)) return;
      this.loading = true;
      try {
        await ensureAppLogin();
        const result = await pointsApi.getRecords({ pageNo: reset ? 1 : this.pageNo, pageSize: this.pageSize });
        const rows = result && result.list ? result.list : [];
        this.records = reset ? rows : this.records.concat(rows);
        this.total = Number(result && result.total || 0);
        this.pageNo = (reset ? 1 : this.pageNo) + (rows.length ? 1 : 0);
      } catch (error) {
        uni.showToast({ title: error.message || '积分明细加载失败', icon: 'none' });
      } finally {
        this.loading = false;
      }
    }
  }
};
</script>

<style lang="scss" scoped>
.points-page { min-height: 100vh; padding: 0 24rpx 50rpx; background: #f4f2ee; }
.balance-card { display: flex; flex-direction: column; margin-top: 24rpx; padding: 30rpx 32rpx 25rpx; border-radius: 26rpx; background: linear-gradient(125deg, #fffdf8, #f0dfc3); box-shadow: 0 10rpx 26rpx rgba(82, 62, 40, .08); }
.balance-top { display: flex; align-items: center; justify-content: space-between; }
.daily, .daily[disabled] { margin: 0; padding: 0 26rpx; font-size: 24rpx; line-height: 60rpx; color: white; background: #955b29; border-radius: 40rpx; }
.daily[disabled] { background: #f6ead6; color: #855d39; }
.daily::after { border: 0; }
.balance-label { color: #917750; font-size: 22rpx; }
.balance-value { margin-top: 5rpx; color: #684b2d; font-family: Georgia, serif; font-size: 60rpx; font-weight: 700; line-height: 1.2; }
.balance-meta { display: flex; justify-content: space-between; margin-top: 18rpx; padding-top: 16rpx; border-top: 1rpx solid rgba(156, 124, 78, .2); color: #917f68; font-size: 20rpx; }
.list-heading { display: flex; align-items: center; justify-content: space-between; margin: 34rpx 6rpx 18rpx; color: #382f26; font-size: 27rpx; font-weight: 700; }
.list-total { color: #a09484; font-size: 20rpx; font-weight: 400; }
.record-list { display: flex; flex-direction: column; gap: 16rpx; }
.record-card { padding: 24rpx 24rpx 18rpx; border-radius: 20rpx; background: #fff; box-shadow: 0 5rpx 16rpx rgba(66, 52, 36, .045); }
.record-main { display: flex; align-items: flex-start; justify-content: space-between; }
.record-copy { display: flex; flex: 1; flex-direction: column; min-width: 0; }
.record-name { color: #40362c; font-size: 25rpx; font-weight: 600; }
.record-time, .record-biz, .record-remark { margin-top: 7rpx; color: #9d9182; font-size: 19rpx; overflow-wrap: anywhere; }
.record-amount { margin-left: 18rpx; color: #6d6256; font-family: Georgia, serif; font-size: 31rpx; font-weight: 700; white-space: nowrap; }
.record-amount.income { color: #7c985f; }
.record-amount.expense { color: #b7784c; }
.record-footer { display: flex; justify-content: space-between; gap: 12rpx; margin-top: 16rpx; padding-top: 13rpx; border-top: 1rpx solid #f1ece5; color: #a69a8b; font-size: 18rpx; }
.state { padding: 110rpx 20rpx; color: #988b7b; font-size: 24rpx; text-align: center; }
.load-more { padding: 28rpx; color: #9c805d; font-size: 21rpx; text-align: center; }
.load-more.reached { color: #b3aaa0; }
</style>

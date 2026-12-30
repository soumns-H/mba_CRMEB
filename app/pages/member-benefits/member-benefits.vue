<template>
  <view class="benefits-page">
    <PageHeader title="会员等级与权益" background-color="#faf7f0" fallback-url="/pages/mine/mine" />
    <view v-if="failed && !levels.length" class="retry">
      <text>暂时无法获取会员等级</text>
      <button hover-class="none" :disabled="loading" @tap="loadLevels">重新获取</button>
    </view>
    <view v-else class="body">
      <view class="identity">
        <image v-if="profile.avatar" class="avatar" :src="profile.avatar" mode="aspectFill" />
        <view v-else class="avatar">{{ (profile.nickname || '会').slice(0, 1) }}</view>
        <view class="identity-name">
          <text class="nickname">{{ profile.nickname }}</text>
          <text class="caption">当前等级　<text v-if="account.levelId" class="lv-prefix">LV</text>{{ account.levelId }} {{ grade.levelName }}</text>
        </view>
        <view class="balance" @tap="goPoints">
          <text class="value">{{ account.balance ?? '—' }}</text>
          <text class="caption">可用积分 <text class="nav-next"></text></text>
        </view>
      </view>

      <view class="tier-card" :class="'theme-' + selected.id">
        <view class="orbit"></view>
        <view class="card-row">
          <view class="column">
            <text class="state">{{ !selected.id || selected.id === account.levelId ? '当前等级' : '等级预览' }}</text>
            <text class="title">{{ selected.name || '—' }}</text>
          </view>
          <text class="monogram"><text v-if="selected.id" class="lv-prefix">LV</text>{{ selected.id }}</text>
        </view>
        <view class="card-row threshold">
          <text v-if="selected.id">{{ selected.id === 1 ? '注册即可获得' : '升级门槛 ' + selected.upgradeThreshold + ' 分' }}</text>
          <text v-if="selected.id">{{ selected.id > account.levelId && selected.upgradeThreshold > grade.balance ? '还差 ' + (selected.upgradeThreshold - grade.balance) + ' 分' : '已达标' }}</text>
        </view>
      </view>

      <view class="tiers">
        <view v-for="tier in levels" :key="tier.id" class="tier" :class="{ active: selected.id === tier.id }"
          hover-class="none" @tap="selectLevel(tier)">
          <text class="code"><text class="lv-prefix">LV</text>{{ tier.id }}</text>
          <text>{{ tier.name }}</text>
          <view class="indicator"></view>
        </view>
      </view>

      <view class="panel tier-perks">
        <view class="row">
          <text class="heading">{{ selected.name }}权益</text>
          <text class="perk-state">{{ selected.id === account.levelId ? '当前享有' : '等级预览' }}</text>
        </view>
        <view class="perks">
          <view class="column"><text class="perk-value">{{ preview.rateText }}</text><text class="caption">签到积分倍率</text></view>
          <view class="column"><text class="perk-value">{{ preview.discountText }}</text><text class="caption">专属折扣</text></view>
        </view>
        <view v-for="(item, index) in preview.benefits" :key="index" class="perk-line">
          <view class="perk-check"><mall-icon name="check" size="30" /></view><text class="perk-copy">{{ item }}</text>
        </view>
      </view>

      <view class="panel">
        <view class="row">
          <text class="heading">我的升级进度</text>
          <text class="hint">{{ grade.progressHint }}</text>
        </view>
        <view class="track"><view class="fill" :style="{ width: grade.progress + '%' }"></view></view>
        <view class="row caption">
          <text>可用积分 {{ grade.balance }}</text>
          <text v-if="account.nextLevel"><text class="lv-prefix">LV</text>{{ account.nextLevel.id }} · {{ account.nextLevel.upgradeThreshold }} 分</text>
          <text v-else><text v-if="account.levelId" class="lv-prefix">LV</text>{{ account.levelId }} {{ grade.levelName }}</text>
        </view>
      </view>

      <view class="panel">
        <text class="heading">会员通用权益</text>
        <view class="entry" @tap="goPoints">
          <view class="icon"><mall-icon name="signin" size="40" /></view>
          <view class="column"><text>每日签到</text><text class="caption">{{ account.signInPoints ? '当前等级签到可得 ' + account.signInPoints + ' 积分' : '查看签到奖励与积分明细' }}</text></view>
          <text class="action">{{ account.signedToday ? '已签到 · 看明细' : '去签到' }} <text class="nav-next"></text></text>
        </view>
        <view class="entry" @tap="goOffers">
          <view class="icon"><mall-icon name="coupon" size="40" /></view>
          <view class="column"><text>会员好券</text><text class="caption">领取优惠券，到店出示使用</text></view>
          <text class="action">去领券 <text class="nav-next"></text></text>
        </view>
      </view>
      <view class="rules">
        <text class="heading">等级规则</text>
        <text>升级进度按当前可用积分显示。等级按累计有效积分认定，达到门槛自动升级。</text>
        <text>签到按签到前的等级倍率计算，不足 1 分的部分舍去。当天升级后，新倍率从下次签到起生效。</text>
        <text>折扣及其他礼遇以商户实际提供的服务为准，不自动抵扣线上订单金额。</text>
        <text>使用积分不会降级。已发放的积分被回退后，等级将按剩余有效积分重新计算。</text>
      </view>
    </view>
    <page-loading :active="loading" />
  </view>
</template>

<script>
import PageHeader from '../../components/page-header/page-header.vue';
import { memberApi, pointsApi } from '../../services/api';
import { ensureAppLogin } from '../../services/auth';
import { openCoupons } from '../../services/couponNavigation';
import { membership, tierBenefits } from '../../services/membership';

export default {
  components: { PageHeader },
  data() {
    return { loading: false, failed: false, levels: [], selected: {}, preview: tierBenefits(), profile: {}, account: {}, grade: membership() };
  },
  onShow() {
    return this.loadLevels();
  },
  methods: {
    async loadLevels() {
      if (this.loading) return;
      this.loading = true;
      try {
        await ensureAppLogin();
        const [levels, profile, account] = await Promise.all([
          memberApi.getLevels(), memberApi.getInfo(), pointsApi.getAccount()
        ]);
        if (!levels.length) throw new Error('会员等级暂不可用');
        this.failed = false;
        const changed = profile.id !== this.profile.id || account.levelId !== this.account.levelId;
        const target = changed ? account.levelId : this.selected.id;
        this.selectLevel(levels.find(tier => tier.id === target) || levels[0]);
        this.levels = levels;
        this.profile = profile;
        this.account = account;
        this.grade = membership(account);
      } catch (error) {
        this.failed = true;
        if (this.levels.length) uni.showToast({ title: error.message || '会员等级刷新失败', icon: 'none' });
      } finally {
        this.loading = false;
      }
    },
    selectLevel(tier) {
      this.selected = tier;
      this.preview = tierBenefits(tier);
    },
    goPoints() {
      uni.navigateTo({ url: '/pages/points-records/points-records' });
    },
    goOffers() {
      openCoupons();
    }
  }
};
</script>

<style lang="scss" scoped>
.benefits-page { min-height: 100vh; background: #faf7f0; color: #392e23; font-size: 26rpx; }
.retry { padding: 160rpx 32rpx; text-align: center; }
.retry button { width: 200rpx; margin-top: 32rpx; border-radius: 50rpx; background: #845824; color: white; font-size: 26rpx; }
.body { padding: 12rpx 32rpx calc(48rpx + env(safe-area-inset-bottom)); }
.identity, .row, .card-row, .tiers, .entry { display: flex; align-items: center; }
.row, .card-row { justify-content: space-between; }
.identity { margin: 8rpx 4rpx 32rpx; }
.avatar, .icon { display: flex; align-items: center; justify-content: center; width: 84rpx; height: 84rpx; border-radius: 50%; background: #f0dfc3; color: #875c2a; font-size: 34rpx; font-weight: 600; }
.identity-name { flex: 1; min-width: 0; margin: 0 18rpx; }
.nickname { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 31rpx; font-weight: 600; }
.caption { margin-top: 6rpx; font-size: 22rpx; color: #786b60; }
.column, .balance, .tier, .rules { display: flex; flex-direction: column; }
.balance { align-items: flex-end; }
.value { font-size: 34rpx; font-weight: 700; color: #845824; }
.tier-card { position: relative; overflow: hidden; padding: 36rpx 40rpx; border-radius: 30rpx; background: linear-gradient(120deg,#eef0df,#c2d4bc); color: #334c3a; box-shadow: 0 14rpx 28rpx rgba(67,44,20,.1); }
.theme-2 { background: linear-gradient(125deg,#f0f4f9,#c3d1df); color: #3d5067; }
.theme-3 { background: linear-gradient(125deg,#fff0c9,#e4b776); color: #684315; }
.theme-4 { background: linear-gradient(125deg,#efecfa,#c8bedc); color: #504460; }
.theme-5 { background: linear-gradient(125deg,#403b34,#181817); color: #f4d79e; }
.orbit { position: absolute; width: 490rpx; height: 490rpx; border: 2rpx solid currentColor; border-radius: 50%; right: -174rpx; top: -155rpx; opacity: .09; box-shadow: 0 0 0 24rpx currentColor, 0 0 0 28rpx rgba(255,255,255,.5); }
.card-row { position: relative; }
.state { font-size: 22rpx; letter-spacing: 3rpx; }
.title { margin-top: 12rpx; font-size: 46rpx; font-weight: 700; font-family: 'Songti SC', serif; }
.monogram { font: italic 700 88rpx Georgia, serif; opacity: .82; }
.threshold { margin-top: 44rpx; font-size: 23rpx; min-height: 34rpx; }
.tiers { margin: 30rpx 0 24rpx; min-height: 116rpx; }
.tier { width: 20%; align-items: center; font-size: 22rpx; color: #76695d; }
.code { margin-bottom: 8rpx; font: italic 700 38rpx Georgia, serif; }
.indicator { height: 5rpx; width: 38rpx; border-radius: 8rpx; margin-top: 14rpx; }
.active { color: #935c1f; font-weight: 700; }
.active .indicator { background: #bb8b50; }
.panel { padding: 30rpx; margin-top: 22rpx; border-radius: 24rpx; background: #fff; }
.heading { font-size: 29rpx; font-weight: 600; }
.perk-state { font-size: 21rpx; padding: 5rpx 16rpx; color: #805323; background: #faf0de; border-radius: 22rpx; }
.perks { display: flex; padding: 24rpx 0; margin-top: 22rpx; background: #fcf8f1; border-radius: 18rpx; }
.perks .column { flex: 1; text-align: center; }
.perks .column + .column { border-left: 1rpx solid #ecdfcd; }
.perk-value { font-size: 34rpx; font-weight: 700; color: #855422; }
.perk-line { display: flex; align-items: flex-start; margin-top: 18rpx; line-height: 1.6; }
.perk-check { flex-shrink: 0; margin-right: 16rpx; color: #a57536; }
.perk-copy { min-width: 0; word-break: break-all; }
.hint { flex: 1; text-align: right; margin-left: 12rpx; }
.action, .hint { color: #8a5a28; font-size: 23rpx; }
.track { height: 12rpx; margin: 26rpx 0 16rpx; background: #f4eee4; border-radius: 8rpx; overflow: hidden; }
.fill { height: 100%; background: linear-gradient(90deg,#e5c899,#ae7637); border-radius: inherit; transition: width .32s ease-out; }
.entry { padding: 26rpx 0 0; }
.entry + .entry { margin-top: 24rpx; border-top: 1rpx solid #f2eee9; }
.icon { width: 68rpx; height: 68rpx; margin-right: 20rpx; font-size: 28rpx; background: #fbf2e2; }
.action { margin-left: auto; }
.rules { padding: 36rpx 10rpx 0; font-size: 23rpx; line-height: 1.8; color: #746656; }
.rules text { margin-bottom: 10rpx; }
</style>

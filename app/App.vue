<script>
import { API_BASE_URL } from './services/config';

export default {
  globalData: {
    apiBaseUrl: API_BASE_URL,
    tenantId: '1',
    mallName: '云汇广场',
    version: '0.1.0'
  }
};
</script>

<style>
/* 全局基础样式：与 prototype/styles/tokens.css 保持同一套品牌色与字号 */
page {
  --brand-500: #bf874b;
  --brand-600: #a76e39;
  --gold-400: #d6ad76;
  --ink-900: #29231d;
  --ink-500: #6e6256;
  --ink-100: #ebe4da;
  --bg: #f8f6f2;
  background-color: #f8f6f2;
  color: #29231d;
  font-family: "PingFang SC", "Microsoft YaHei", "Helvetica Neue", sans-serif;
  font-size: 28rpx;
  line-height: 1.5;
}

view,
text,
scroll-view {
  box-sizing: border-box;
}

.page {
  min-height: 100vh;
  background-color: #f8f6f2;
  padding-bottom: 40rpx;
}

.section-title {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin: 32rpx 32rpx 20rpx;
  font-size: 32rpx;
  font-weight: 600;
}

.muted {
  color: #8e8276;
}

.btn-primary {
  display: flex;
  align-items: center;
  justify-content: center;
  height: 84rpx;
  border-radius: 999rpx;
  background: linear-gradient(135deg, #c89560, #a76e39);
  color: #ffffff;
  font-size: 30rpx;
  font-weight: 600;
}

.placeholder-note {
  margin: 32rpx;
  padding: 24rpx;
  border-radius: 16rpx;
  background-color: #fbf2e4;
  color: #9b7044;
  font-size: 24rpx;
  line-height: 1.6;
}
.floor-chip, .category-item, .status-tab, .invoice-tab, .tab, .tier-item, .plate-card {
  transition: background-color .16s ease-out, border-color .16s ease-out, color .16s ease-out;
}
/* 原生页面跳转沿用平台过渡，复用的标签页只移动一次内容区。 */
.home-page, .parking-page, .coupons-page, .mine-page, .mall-page, .invoice-page, .parking-coupons-page {
  overflow: hidden;
}
.tab-body { position: relative; }
.enter-right, .enter-left {
  animation-duration: 360ms;
  animation-timing-function: cubic-bezier(.37, 0, .52, 1);
  animation-fill-mode: backwards;
}
.tab-body.enter-right, .tab-body.enter-left { animation-duration: 460ms; }
.tab-body.motion-pending { animation-play-state: paused; }
.enter-right { animation-name: slide-next; }
.enter-left { animation-name: slide-prev; }
@keyframes slide-next {
  from { transform: translate3d(72rpx, 0, 0); }
  to { transform: translate3d(0, 0, 0); }
}
@keyframes slide-prev {
  from { transform: translate3d(-72rpx, 0, 0); }
  to { transform: translate3d(0, 0, 0); }
}
@media (prefers-reduced-motion: reduce) {
  .enter-right, .enter-left { animation-name: none; }
}
.nav-next { display: inline-block; width: .45em; height: .45em; border-top: .09em solid currentColor; border-right: .09em solid currentColor; transform: rotate(45deg); vertical-align: .08em; margin: 0 .2em; }
.lv-prefix { font-size: .62em; letter-spacing: .025em; margin-right: .08em; font-weight: 700; }
</style>

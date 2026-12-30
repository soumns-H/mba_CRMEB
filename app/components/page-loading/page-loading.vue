<template>
  <view v-if="visible" class="loading-layer" role="status" aria-label="正在加载">
    <view class="loading-badge">
      <view class="loading-ring"></view>
    </view>
  </view>
</template>

<script>
import { observeRequests, delayedIndicator } from '../../services/pageFeedback';

export default {
  options: { virtualHost: true },
  props: { active: { type: Boolean, default: false } },
  data() { return { visible: false }; },
  mounted() {
    const indicator = delayedIndicator(visible => { this.visible = visible; });
    let pending = false;
    const update = () => indicator.update(this.active || pending);
    const unsubscribe = observeRequests(value => {
      pending = value;
      update();
    });
    const unwatch = this.$watch('active', update, { immediate: true });
    this.dispose = () => {
      unwatch();
      unsubscribe();
      indicator.stop();
    };
  },
  beforeUnmount() { this.dispose?.(); }
};
</script>

<style scoped>
.loading-layer {
  position: fixed;
  z-index: 10000;
  top: 0;
  right: 0;
  bottom: 0;
  left: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  pointer-events: none;
}
.loading-badge {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 106rpx;
  height: 106rpx;
  border-radius: 28rpx;
  background: rgba(42, 35, 27, .84);
  box-shadow: 0 6rpx 22rpx rgba(54, 42, 32, .1);
  animation: badge-in .14s ease-out;
}
.loading-ring {
  width: 42rpx;
  height: 42rpx;
  border-radius: 50%;
  border: 5rpx solid rgba(255, 241, 212, .26);
  border-top-color: #ffedc6;
  animation: ring-turn .78s linear infinite;
}
@keyframes badge-in { from { opacity: 0; } to { opacity: 1; } }
@keyframes ring-turn { to { transform: rotate(360deg); } }
</style>

<template>
  <image class="mall-icon" mode="aspectFit" :src="'/static/icons/' + name + '.png'"
    :style="{ width: size + 'rpx', height: size + 'rpx' }" aria-hidden="true" />
</template>

<script>
export default {
  options: { virtualHost: true },
  props: {
    name: { type: String, default: 'points' },
    size: { type: [Number, String], default: 44 }
  }
};
</script>

<style scoped>
.mall-icon { display: inline-block; vertical-align: middle; flex-shrink: 0; }
</style>

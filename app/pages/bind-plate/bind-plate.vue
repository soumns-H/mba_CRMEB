<template>
  <view class="page bind-page">
    <PageHeader title="绑定车牌" background-color="#E9D5B0" fallback-url="/pages/parking/parking" />
    <view class="bind-header">
      <view class="add-car" @tap="addPlate"><view class="plus"><mall-icon name="plus" size="32" /></view><text>添加车牌</text></view>
    </view>

    <view v-if="plates.length" class="plate-list">
      <view v-for="plate in plates" :key="plate.id" class="plate-card" :class="{ selected: selectedPlate === plate.plateNo }" @tap="selectedPlate = plate.plateNo">
        <view class="radio" :class="{ checked: selectedPlate === plate.plateNo }"><mall-icon v-if="selectedPlate === plate.plateNo" name="check-light" size="27" /></view>
        <view class="plate-copy">
          <text class="plate-number">车牌号：{{ plate.plateNo }}</text>
          <text class="plate-time">绑定时间：{{ plate.bindTime }}</text>
        </view>
        <text class="delete-car" @tap.stop="removePlate(plate)">⌫</text>
      </view>
    </view>
    <view v-else-if="!loading" class="empty-plates">
      <view class="empty-car">P</view>
      <text>还没有绑定车牌</text>
      <text class="empty-tip">绑定后可查询停车费用和专属优惠</text>
      <view class="empty-add" @tap="addPlate">添加车牌</view>
    </view>

    <view class="bind-footer">
      <text class="bind-limit">每位会员最多绑定 3 个车牌，每月可解绑 1 次</text>
      <view class="confirm-button" @tap="confirmSelection">确定</view>
    </view>
    <page-loading />
  </view>
</template>

<script>
import PageHeader from '../../components/page-header/page-header.vue';
import { parkingApi } from '../../services/api';

export default {
  components: { PageHeader },
  data() {
    return { plates: [], selectedPlate: '', loading: false };
  },
  onShow() {
    this.loadCars();
  },
  methods: {
    async loadCars() {
      this.loading = true;
      try {
        const cars = await parkingApi.getCars();
        this.plates = Array.isArray(cars) ? cars : [];
        const saved = uni.getStorageSync('parking_selected_plate') || '';
        this.selectedPlate = this.plates.some((car) => car.plateNo === saved)
          ? saved
          : (this.plates[0] ? this.plates[0].plateNo : '');
      } catch (error) {
        uni.showToast({ title: error.message || '车牌列表加载失败', icon: 'none' });
      } finally {
        this.loading = false;
      }
    },
    addPlate() {
      if (this.plates.length >= 3) {
        uni.showToast({ title: '每位会员最多绑定 3 个车牌', icon: 'none' });
        return;
      }
      uni.showModal({
        title: '添加车牌',
        editable: true,
        placeholderText: '请输入车牌号',
        success: (res) => {
          if (!res.confirm || !res.content) return;
          const number = res.content.replace(/[\s·]/g, '').toUpperCase();
          if (number.length < 7 || number.length > 8) {
            uni.showToast({ title: '请检查车牌号格式', icon: 'none' });
            return;
          }
          parkingApi.bindCar(number).then(() => {
            this.selectedPlate = number;
            uni.setStorageSync('parking_selected_plate', number);
            this.loadCars();
          }).catch((error) => {
            uni.showToast({ title: error.message || '车牌绑定失败', icon: 'none' });
          });
        }
      });
    },
    removePlate(plate) {
      uni.showModal({
        title: '解除绑定',
        content: `确定解除 ${plate.plateNo} 的绑定吗？`,
        success: (res) => {
          if (!res.confirm) return;
          parkingApi.deleteCar(plate.id).then(() => {
            if (this.selectedPlate === plate.plateNo) this.selectedPlate = '';
            this.loadCars();
          }).catch((error) => {
            uni.showToast({ title: error.message || '车牌解绑失败', icon: 'none' });
          });
        }
      });
    },
    confirmSelection() {
      if (!this.selectedPlate) {
        uni.showToast({ title: '请先添加并选择车牌', icon: 'none' });
        return;
      }
      uni.setStorageSync('parking_selected_plate', this.selectedPlate);
      uni.navigateBack({ fail: () => uni.switchTab({ url: '/pages/parking/parking' }) });
    }
  }
};
</script>

<style lang="scss" scoped>
.bind-page { min-height: 100vh; padding-bottom: 190rpx; background: #f4f3f0; }
.bind-header { height: 126rpx; padding: 28rpx 32rpx 0; background: linear-gradient(145deg,#ead8b7,#d7bd8e); }
.add-car { display: flex; align-items: center; justify-content: flex-end; color: #4d3d2c; font-size: 26rpx; font-weight: 600; }
.plus { margin-right: 8rpx; color: #986b3d; font-size: 32rpx; }
.plate-list { display: flex; flex-direction: column; margin-top: -2rpx; padding: 0 24rpx; }
.plate-card { display: flex; align-items: center; margin-bottom: 14rpx; padding: 28rpx 24rpx; border: 2rpx solid transparent; border-radius: 22rpx; background: #fff; box-shadow: 0 6rpx 18rpx rgba(64,49,34,.05); }
.plate-card.selected { border-color: #d1b17c; background: #fffdf9; }
.radio { display: flex; align-items: center; justify-content: center; width: 38rpx; height: 38rpx; margin-right: 22rpx; border: 2rpx solid #d9d2c8; border-radius: 50%; color: #fff; font-size: 22rpx; }
.radio.checked { border-color: #b99455; background: #b99455; }
.plate-copy { display: flex; flex: 1; flex-direction: column; min-width: 0; }
.plate-number { color: #453a30; font-size: 27rpx; font-weight: 600; letter-spacing: 1rpx; }
.plate-time { margin-top: 12rpx; color: #a1988d; font-size: 21rpx; }
.delete-car { padding: 8rpx; color: #b2aaa0; font-size: 31rpx; }
.empty-plates { display: flex; flex-direction: column; align-items: center; padding: 155rpx 30rpx 0; color: #766b5f; font-size: 26rpx; }
.empty-car { display: flex; align-items: center; justify-content: center; width: 120rpx; height: 82rpx; margin-bottom: 24rpx; border: 3rpx solid #c6a76d; border-radius: 15rpx; color: #c6a76d; font-size: 36rpx; font-weight: 700; }
.empty-tip { margin-top: 10rpx; color: #a39a90; font-size: 21rpx; }
.empty-add { margin-top: 26rpx; padding: 13rpx 38rpx; border: 1rpx solid #c7a66b; border-radius: 999rpx; color: #9d7849; font-size: 22rpx; }
.bind-footer { position: fixed; right: 0; bottom: 0; left: 0; padding: 20rpx 54rpx calc(28rpx + env(safe-area-inset-bottom)); background: linear-gradient(180deg,rgba(244,243,240,.8),#f4f3f0 35%); }
.bind-limit { display: block; margin-bottom: 20rpx; color: #b87955; font-size: 21rpx; text-align: center; }
.confirm-button { display: flex; align-items: center; justify-content: center; height: 80rpx; border-radius: 999rpx; background: linear-gradient(135deg,#cba968,#b99455); color: #fff; font-size: 29rpx; font-weight: 700; }
</style>

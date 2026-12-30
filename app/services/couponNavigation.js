// switchTab 不支持查询参数，仅传递下一次打开时的目标分类。
let nextView;
export function openCoupons(view = 'offers') {
  nextView = view;
  uni.switchTab({ url: '/pages/coupons/coupons', fail: () => { nextView = undefined; } });
}

export function takeCouponView() {
  const view = nextView;
  nextView = undefined;
  return view;
}

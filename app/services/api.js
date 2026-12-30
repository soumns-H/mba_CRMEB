/**
 * C 端接口集合（前缀 /app-api）
 * 移动端会员接口由 ThinkPHP mobile 应用提供。
 * 页面只 import 这里的方法，不直连 URL（conventions.md 第 4 节）。
 * 注：字段名与枚举以 OpenAPI schema 为准；contract 使用统一响应 { code, msg, data, traceId }。
 */
import { getSessionVersion, getToken, http } from './request';

// 登录或保存资料后，仅让下一个页面复用当次响应，不持久化用户资料。
let nextProfile = null;
let profileRevision = 0;
export const getProfileRevision = () => profileRevision;
export function passProfile(profile) {
  profileRevision++;
  nextProfile = profile ? { token: getToken(), profile } : null;
}

// 页面初次渲染就能显示登录结果，避免先显示加载页或默认会员再替换。
export function peekProfile() {
  return nextProfile?.token && nextProfile.token === getToken() ? nextProfile.profile : null;
}

export function takeProfile() {
  const profile = peekProfile();
  nextProfile = null;
  return profile;
}

let pendingInfo = null;
function getInfo() {
  const profile = takeProfile();
  if (profile) return Promise.resolve(profile);
  const token = getToken();
  if (token && pendingInfo?.token === token) return pendingInfo.promise;
  const promise = http.get('/member/user/get').finally(() => {
    if (pendingInfo?.promise === promise) pendingInfo = null;
  });
  pendingInfo = { token, promise };
  return promise;
}

/* ---------- 认证（[认证]） ---------- */
export const authApi = {
  // 后端使用微信 code 识别会员，首次登录自动注册。
  wxLogin: (code) => http.post('/member/auth/login', { code }),
  sendSmsCode: (mobile, scene) => http.post('/member/auth/send-sms-code', { mobile, scene }),
  smsLogin: (mobile, code) => http.post('/member/auth/sms-login', { mobile, code }),
  refreshToken: (refreshToken) => http.post('/member/auth/refresh-token', { refreshToken }),
  logout: () => http.post('/member/auth/logout')
};

/* ---------- E1 会员中心（[会员]） ---------- */
export const memberApi = {
  // → MemberUser { id, memberNo, nickname, avatar, mobile(脱敏), birthday, levelId, levelName, status, registerTime }
  getInfo,
  // → MemberLevel[] { id, code, name, upgradeThreshold }
  getLevels: () => http.get('/member/level/list'),
  // 手机号选填，未修改时不回传脱敏值。头像文件和资料一次提交。
  uploadProfile: (fields, avatar) => http.upload('/member/user/profile', avatar, fields),
  updateProfile: (payload) => http.put('/member/user/update', payload),
  // body: { smsCode, reason? }
  cancelAccount: (payload) => http.postIdem('/member/user/cancel-account', payload),
  // → MineSummary { pointsBalance, frozenPoints, couponCount, parkingPendingCount, cardOpened }
  getMineSummary: () => http.get('/member/mine/summary'),
  // 开卡（幂等：已开卡返回已有卡） → MemberCard
  openCard: () => http.postIdem('/member/card/open', {}),
  // → MemberCard { id, cardNo, memberId, status, qrVersion, activateTime, expireTime }
  getCard: () => http.get('/member/card/get'),
  // 动态会员码：?refresh=true 强制刷新 → MemberCodeResp { code, qrVersion, expireSeconds, displayCode }
  getCardQrcode: (refresh = false) => http.get('/member/card/qrcode', { refresh })
};

/* ---------- E2 积分（[积分]） ---------- */
export const pointsApi = {
  getAccount: () => http.get('/points/account/get'),
  getRecords: params => http.get('/points/record/page', params),
  async signIn() {
    const session = getSessionVersion();
    const result = await http.postIdem('/points/sign-in', {});
    // 签到成功后首页与“我的”在下次显示时读取最新余额。
    if (session === getSessionVersion()) passProfile(null);
    return result;
  }
};

export const couponApi = {
  // 公开券分页，remaining 为余量，ticket_id 为本人已领的券 ID
  getTemplates: (params) => http.get('/promotion/coupon-template/page', params),
  // 幂等领券：body { templateId } → UserCoupon
  receive: (templateId) => http.postIdem('/promotion/coupon/receive', { templateId }),
  // 我的券：page, page_size, state (available / used / expired)
  getMine: (params) => http.get('/promotion/coupon/page', params),
  // 本人券详情，仅待使用的券包含核销码
  getDetail: (id) => http.get('/promotion/coupon/get', { id })
};

/* ---------- E5 品牌导览 / 商户门店 ---------- */
export const merchantApi = {
  // 仅返回正常营业且所属商户正常的门店；category 使用 merchant_info.category 枚举
  getStores: (params) => http.get('/merchant/store/page', params),
  getCategoryCounts: () => http.get('/merchant/store/category-counts')
};

export const activityApi = {
  // params: pageNo, pageSize, activityType(1签到 2抽奖 3报名 4积分活动 5停车活动)
  getPage: (params) => http.get('/promotion/activity/page', params),
  // ?activityNo= → ActivityDetail（含 config 与 myRecord）
  getDetail: (activityNo) => http.get('/promotion/activity/get', { activityNo }),
  lottery: (activityId) => http.postIdem('/promotion/activity/lottery', { activityId }),
  register: (activityId, formData) =>
    http.postIdem('/promotion/activity/register', { activityId, formData })
};

/* ---------- E4 积分商城（[积分商城]） ---------- */
async function mutateOrder(url, data, headers) {
  const session = getSessionVersion();
  const result = await http.post(url, data, headers);
  if (session === getSessionVersion()) passProfile(null);
  return result;
}

export const mallApi = {
  getGoodsPage: (params) => http.get('/trade/points-goods/page', params),
  createOrder: (payload, key) => mutateOrder('/trade/order/create', payload, { 'X-Idempotency-Key': key }),
  getOrders: (params) => http.get('/trade/order/page', params),
  getOrder: (orderNo) => http.get('/trade/order/get', { orderNo }),
  cancelOrder: (orderNo) => mutateOrder('/trade/order/cancel', { orderNo })
};

/* ---------- E6 停车（[停车]） ---------- */
export const parkingApi = {
  // → ParkingCar[] { id, plateNo(仅返回给登录车主), plateColor, status, bindTime }
  getCars: () => http.get('/parking/car/list'),
  bindCar: (plateNo, plateColor = 0) => http.postIdem('/parking/car/create', { plateNo, plateColor }),
  deleteCar: (id) => http.del(`/parking/car/delete?id=${encodeURIComponent(id)}`),
  // ?plateNo= → ParkingOrderResp | null（stale=true 表示厂商超时降级）
  getOrderByPlate: (plateNo) => http.get('/parking/order/get-by-plate', { plateNo }),
  // body { parkingNo, useCouponId?, usePoints? } → ParkingDiscountPreviewResp
  previewDiscount: (parkingNo, useCouponId, usePoints) =>
    http.post('/parking/discount/preview', { parkingNo, useCouponId, usePoints }),
  // 幂等：body { parkingNo, useCouponId?, usePoints?, payChannel } → ParkingPayResp
  pay: (payload) => http.postIdem('/parking/pay', payload),
  // params: pageNo, pageSize → ParkingOrderResp[]
  getRecords: (params) => http.get('/parking/order/page', params)
};

/* ---------- 页面装修（[基础]） ---------- */
export const pageApi = {
  // ?pageCode=home → PageConfigResp { pageCode, versionNo, config, publishTime }
  getPublishedConfig: (pageCode = 'home') => http.get('/infra/page-config/get', { pageCode })
};

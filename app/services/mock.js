/**
 * 演示模式（Mock）——用于无后端/未联调阶段的产品演示。
 *
 * 目标：
 * 1. 微信小程序的会员认证、个人资料、积分与优惠券始终请求后端，其他平台保留演示；
 * 2. 其他活动、商城、停车仍使用演示数据；
 * 3. 演示模式只改这一处开关，后续切真实后端时把 MOCK_MODE 改为 false。
 */
export const MOCK_MODE = true;

const USER_KEY = 'mall_mock_user';
const DEMO_CODE = '123456';

const sleep = (ms = 180) => new Promise((resolve) => setTimeout(resolve, ms));

const baseUser = {
  id: 1001,
  memberNo: 'M20261208001',
  nickname: '林小满',
  avatar: '',
  mobile: '138****8800',
  birthday: '1995-08-18',
  status: 0,
  registerTime: '2026-01-08 10:00:00'
};

function displayName(mobile) {
  const tail = String(mobile || '').slice(-4) || '8800';
  return `演示会员${tail}`;
}

function persistUser(user) {
  try {
    uni.setStorageSync(USER_KEY, user);
  } catch (error) {
    // storage may be unavailable in isolated previews
  }
  return user;
}

export function getMockUser() {
  try {
    const stored = uni.getStorageSync(USER_KEY);
    if (stored) return stored;
  } catch (error) {
    // ignore
  }
  return null;
}

export function clearMockUser() {
  try {
    uni.removeStorageSync(USER_KEY);
  } catch (error) {
    // ignore
  }
}

function makeLoginResult(user) {
  const token = `mock-token-${Date.now()}`;
  uni.setStorageSync('mall_app_token', token);
  uni.setStorageSync('mall_app_refresh_token', `mock-refresh-${Date.now()}`);
  persistUser(user);
  return {
    accessToken: token,
    refreshToken: `mock-refresh-${Date.now()}`,
    tokenName: 'Authorization',
    loginType: 'app',
    mock: true,
    user: demoProfile(user)
  };
}

/** 手机号验证码登录/注册（演示：任意 6 位数字可通过；推荐 123456） */
export async function mockSmsLogin(mobile, code) {
  await sleep(280);
  if (!/^1[3-9]\d{9}$/.test(String(mobile || ''))) {
    throw new Error('请输入正确的手机号');
  }
  if (!/^\d{6}$/.test(String(code || ''))) {
    throw new Error('请输入 6 位验证码');
  }
  const existing = getMockUser();
  const isNew = !existing || existing.mobile !== String(mobile);
  const user = {
    ...baseUser,
    ...(existing || {}),
    id: existing && !isNew ? existing.id : 1001,
    mobile: `${String(mobile).slice(0, 3)}****${String(mobile).slice(-4)}`,
    nickname: existing && !isNew ? existing.nickname : displayName(mobile),
    isDemoNew: isNew
  };
  return makeLoginResult(user);
}

/** 微信一键快捷登录（演示：不调用真实 wx.login，不弹授权框） */
export async function mockWechatLogin() {
  await sleep(320);
  const user = {
    ...baseUser,
    id: 1001,
    nickname: '微信用户·云汇',
    mobile: '138****8800',
    isDemoNew: false
  };
  return makeLoginResult(user);
}

/** 发送验证码（演示：固定返回 123456） */
export async function mockSendSmsCode(mobile) {
  await sleep(220);
  if (!/^1[3-9]\d{9}$/.test(String(mobile || ''))) {
    throw new Error('请输入正确的手机号');
  }
  return { demoCode: DEMO_CODE, expireSeconds: 300 };
}

export function mockLogout() {
  clearMockUser();
  try {
    uni.removeStorageSync('mall_app_token');
    uni.removeStorageSync('mall_app_refresh_token');
  } catch (error) {
    // ignore
  }
}

/* ---------------- 演示数据 ---------------- */

const page = (list) => ({ list, total: list.length, pageNo: 1, pageSize: list.length || 10 });
const couponTemplates = [
  { id: '1', name: '全场满减券', amount: 2000, min_spend: 10000 },
  { id: '2', name: '餐饮抵用券', amount: 500, min_spend: 0 }
].map(item => ({ ...item, starts_on: '2026-01-01', ends_on: '2099-12-31', description: '仅用于体验领券流程', remaining: 100 }));
const demoWallets = new Map();

const activities = [
  { id: 1, activityNo: 'ACT20261201', name: '会员日双倍积分', type: 4, status: 1, startTime: '2026-12-08 00:00:00', endTime: '2026-12-12 23:59:59', coverUrl: '', summary: '会员日消费积分 2 倍，积分可直接抵停车' },
  { id: 3, activityNo: 'ACT20261203', name: '会员抽奖 · 品牌好礼', type: 2, status: 1, startTime: '2026-12-05 00:00:00', endTime: '2026-12-20 23:59:59', coverUrl: '', summary: '每日 1 次抽奖机会' },
  { id: 4, activityNo: 'ACT20261204', name: '亲子手作报名', type: 3, status: 1, startTime: '2026-12-13 14:00:00', endTime: '2026-12-13 17:00:00', coverUrl: '', summary: '限 30 组家庭报名' }
];

const shops = [
  { id: 1, storeName: '星巴克（云汇广场店）', category: 1, floor: '1F', address: 'A 区 102', phone: '', tags: '咖啡', latitude: 0, longitude: 0 },
  { id: 2, storeName: '海底捞火锅', category: 2, floor: '4F', address: 'B 区 401', phone: '', tags: '餐饮', latitude: 0, longitude: 0 },
  { id: 3, storeName: '优衣库', category: 3, floor: '2F', address: 'A 区 201', phone: '', tags: '零售', latitude: 0, longitude: 0 },
  { id: 4, storeName: '万达影城', category: 4, floor: '5F', address: 'C 区 501', phone: '', tags: '影院', latitude: 0, longitude: 0 },
  { id: 5, storeName: '亲子乐园', category: 5, floor: '3F', address: 'B 区 302', phone: '', tags: '亲子', latitude: 0, longitude: 0 },
  { id: 6, storeName: '屈臣氏', category: 3, floor: '1F', address: 'A 区 108', phone: '', tags: '个护', latitude: 0, longitude: 0 }
];

const goods = [
  { id: 1, goodsNo: 'G1001', name: '星巴克中杯拿铁', coverUrl: '', pointsPrice: 800, stock: 100, perMemberLimit: 2, verifyType: 1 },
  { id: 2, goodsNo: 'G1002', name: '万达影城电影兑换券', coverUrl: '', pointsPrice: 1500, stock: 50, perMemberLimit: 2, verifyType: 1 },
  { id: 3, goodsNo: 'G1003', name: '停车 2 小时券', coverUrl: '', pointsPrice: 500, stock: 500, perMemberLimit: 5, verifyType: 1 },
  { id: 4, goodsNo: 'G1004', name: '云汇定制帆布袋', coverUrl: '', pointsPrice: 1200, stock: 80, perMemberLimit: 1, verifyType: 2 },
  { id: 5, goodsNo: 'G1005', name: '亲子乐园单次票', coverUrl: '', pointsPrice: 2000, stock: 30, perMemberLimit: 1, verifyType: 1 }
];

// H5 演示账户独立保存签到记录，微信小程序始终走真实积分接口。
const demoPoints = new Map();
const demoLevels = ['普通会员', '白银会员', '黄金会员', '铂金会员', '黑金会员'].map((name, i) => ({
  id: i + 1, code: 'LV' + (i + 1), name, upgradeThreshold: [0, 100, 500, 1500, 3000][i],
  multiplierHundredths: 100, discountPercent: 100, benefits: []
}));

function demoGrade(totalEarned) {
  const current = demoLevels.filter(item => item.upgradeThreshold <= totalEarned).pop();
  return { levelCode: current.code, levelId: current.id, levelName: current.name, totalEarned,
    levelThreshold: current.upgradeThreshold, multiplierHundredths: current.multiplierHundredths,
    discountPercent: current.discountPercent, benefits: current.benefits, nextLevel: demoLevels[current.id] || null };
}

function demoProfile(user) {
  const { balance } = pointDemo().account;
  return { ...user, ...demoGrade(balance), pointsBalance: balance };
}

function pointDemo() {
  const user = getMockUser();
  const key = user?.mobile || user?.id;
  if (!demoPoints.has(key)) demoPoints.set(key, []);
  const list = demoPoints.get(key);
  const time = new Date(Date.now() + 8 * 3600000).toISOString().slice(0, 19).replace('T', ' ');
  const account = {
    balance: list.length * 10, ...demoGrade(list.length * 10), totalUsed: 0, signInPoints: 10,
    signedToday: list[0]?.createTime.slice(0, 10) === time.slice(0, 10)
  };
  return { list, account, time };
}

const orders = [];

const cars = [{ id: 1, plateNo: '苏A·8K520', plateColor: 0, status: 1, bindTime: '2026-12-01 09:00:00' }];

const parkingOrder = {
  parkingNo: 'P202612080001',
  plateNo: '苏A·8K520',
  parkingName: '云汇广场地下停车场',
  entryTime: '2026-12-08 10:20:00',
  durationMinutes: 95,
  payableAmount: 12,
  discountAmount: 2,
  payable: 10,
  state: 1
};

function mockResponse(url, method, data) {
  const path = String(url || '').split('?')[0];

  /* 认证 */
  if (path.endsWith('/member/auth/send-sms-code')) {
    return { demoCode: DEMO_CODE, expireSeconds: 300 };
  }
  if (path.endsWith('/member/auth/login')) {
    return mockWechatLogin();
  }
  if (path.endsWith('/member/auth/sms-login')) {
    return mockSmsLogin(data && data.mobile, data && data.code);
  }
  if (path.endsWith('/member/auth/refresh-token')) {
    return { accessToken: `mock-token-${Date.now()}`, mock: true };
  }
  if (path.endsWith('/member/auth/logout')) {
    mockLogout();
    return true;
  }

  /* 会员 */
  if (path.endsWith('/member/user/get')) {
    return demoProfile(getMockUser() || baseUser);
  }
  if (path.endsWith('/member/user/update')) {
    const current = getMockUser() || baseUser;
    const next = { ...current, ...data };
    if (data?.mobile) next.mobile = data.mobile.slice(0, 3) + '****' + data.mobile.slice(-4);
    return demoProfile(persistUser(next));
  }
  if (path.endsWith('/member/user/cancel-account')) {
    mockLogout();
    return true;
  }
  if (path.endsWith('/member/mine/summary')) {
    return {
      pointsBalance: pointDemo().account.balance,
      frozenPoints: 0,
      couponCount: 6,
      parkingPendingCount: 2,
      cardOpened: true
    };
  }
  if (path.endsWith('/member/card/get') || path.endsWith('/member/card/open')) {
    return {
      id: 1,
      cardNo: 'NO.2026 8800 1024',
      memberId: 1001,
      status: 1,
      qrVersion: 2,
      activateTime: '2026-01-08 10:00:00',
      expireTime: '2027-01-07 23:59:59'
    };
  }
  if (path.endsWith('/member/card/qrcode')) {
    return { code: 'MOCKCARD20261208', qrVersion: 2, expireSeconds: 60, displayCode: '8800 1024' };
  }
  if (path.endsWith('/member/level/list')) {
    return demoLevels;
  }

  if (path.startsWith('/points/')) {
    const { list, account, time } = pointDemo();
    if (path.endsWith('/account/get')) return account;
    if (path.endsWith('/record/page')) {
      const offset = (data.pageNo - 1) * data.pageSize;
      return { list: list.slice(offset, offset + data.pageSize), total: list.length };
    }
    if (path.endsWith('/sign-in')) {
      const pointsAmount = account.signedToday ? 0 : account.signInPoints;
      const balance = account.balance + pointsAmount;
      if (pointsAmount) list.unshift({
        recordNo: String(list.length + 1), changeTypeName: '每日签到', changeAmount: pointsAmount,
        balanceAfter: balance, createTime: time
      });
      return { signedToday: true, pointsAmount, balance, ...demoGrade(balance) };
    }
  }

  /* 演示券与微信后端隔离，不生成核销凭证。 */
  if (path.startsWith('/promotion/coupon')) {
    const user = getMockUser();
    const key = user?.mobile || user?.id;
    if (!demoWallets.has(key)) demoWallets.set(key, []);
    const wallet = demoWallets.get(key);
    if (path.endsWith('/coupon-template/page')) {
      return page(couponTemplates.map(item => ({
        ...item, ticket_id: wallet.find(ticket => ticket.template_id === item.id)?.id
      })));
    }
    if (path.endsWith('/coupon/receive')) {
      const item = couponTemplates.find(row => row.id === data.templateId);
      const existing = wallet.find(row => row.template_id === item.id);
      if (existing) return existing;
      const ticket = { ...item, id: 'demo-' + item.id, template_id: item.id, state: 'available' };
      wallet.unshift(ticket);
      return ticket;
    }
    if (path.endsWith('/coupon/page')) return page(wallet.filter(item => item.state === data.state));
    if (path.endsWith('/coupon/get')) return wallet.find(item => item.id === data.id);
  }

  /* 活动 */
  if (path.endsWith('/promotion/activity/page')) {
    return page(activities);
  }
  if (path.endsWith('/promotion/activity/get')) {
    return { ...activities[0], config: {}, myRecord: null };
  }
  if (path.endsWith('/promotion/activity/lottery')) {
    return { success: true, points: 50, message: '演示成功' };
  }
  if (path.endsWith('/promotion/activity/register')) {
    return { success: true, message: '报名成功' };
  }

  /* 商户 */
  if (path.endsWith('/merchant/store/page')) {
    return page(shops);
  }
  if (path.endsWith('/merchant/store/category-counts')) {
    return [
      { category: 1, storeCount: 2 },
      { category: 2, storeCount: 1 },
      { category: 3, storeCount: 2 },
      { category: 4, storeCount: 1 },
      { category: 5, storeCount: 1 }
    ];
  }

  /* 积分商城 */
  if (path.endsWith('/trade/points-goods/page')) {
    return page(goods);
  }
  if (path.endsWith('/trade/points-goods/get')) {
    return goods.find((g) => g.goodsNo === (data && data.goodsNo)) || goods[0];
  }
  if (path.endsWith('/trade/order/create')) {
    const item = goods.find(row => row.id === data.goodsId);
    const totalPoints = item.pointsPrice * data.quantity;
    const order = { orderNo: 'MO' + Date.now(), status: 2, totalPoints, verifyCode: 'DEMO-ONLY',
      items: [{ goodsId: item.id, goodsName: item.name, quantity: data.quantity, totalPoints }] };
    orders.unshift(order);
    return order;
  }
  if (path.endsWith('/trade/order/page')) {
    return page(orders);
  }
  if (path.endsWith('/trade/order/get')) {
    return orders.find(row => row.orderNo === data.orderNo);
  }
  if (path.endsWith('/trade/order/cancel')) {
    const order = orders.find(row => row.orderNo === data.orderNo);
    order.status = 4;
    delete order.verifyCode;
    return order;
  }
  if (path.endsWith('/trade/payment/create')) {
    return { payParams: {}, mock: true, message: '演示环境跳过真实支付' };
  }

  /* 停车 */
  if (path.endsWith('/parking/car/list')) {
    return cars;
  }
  if (path.endsWith('/parking/car/create')) {
    return { id: Date.now(), plateNo: data && data.plateNo, plateColor: 0, status: 1 };
  }
  if (path.endsWith('/parking/car/delete')) {
    return true;
  }
  if (path.endsWith('/parking/order/get-by-plate')) {
    return parkingOrder;
  }
  if (path.endsWith('/parking/discount/preview')) {
    return { payableAmount: 12, discountAmount: 2, payable: 10, pointsDeductible: 0, couponDeductible: 2 };
  }
  if (path.endsWith('/parking/pay')) {
    return { success: true, parkingNo: parkingOrder.parkingNo, paidAmount: 10, mock: true };
  }
  if (path.endsWith('/parking/order/page')) {
    return page([parkingOrder]);
  }

  /* 页面装修 */
  if (path.endsWith('/infra/page-config/get')) {
    return { pageCode: 'home', versionNo: 1, config: null, publishTime: '2026-12-01 00:00:00' };
  }

  /* 通用兜底 */
  if (method === 'GET') {
    if (path.endsWith('/page') || path.endsWith('/list')) return page([]);
    return {};
  }
  return true;
}

/** 统一 mock 请求入口：页面/请求层无感知 */
export async function mockRequest(options) {
  const { url, method = 'GET', data } = options || {};
  await sleep(120 + Math.round(Math.random() * 120));
  return mockResponse(url, String(method).toUpperCase(), data);
}

// Use node scripts/test-wechat.cjs --dev for HBuilderX, or omit --dev for build:mp-weixin.
const assert = require('node:assert/strict');
const path = require('node:path');
const { readFileSync } = require('node:fs');
const { test } = require('node:test');
const dist = path.resolve(__dirname, process.argv.includes('--dev')
  ? '../unpackage/dist/dev/mp-weixin' : '../dist/build/mp-weixin');
const storage = new Map();
const routes = [];
const requests = [];
const uploads = [];
const updates = [];
let loginCount = 0;
let page;
let profile = { id: '1', nickname: '微信会员', needsProfile: true };
let loginFailed = false;

function navigate({ url, complete }) {
  routes.push(url);
  complete?.();
}
const uni = {
  getSystemInfoSync: () => ({ statusBarHeight: 20 }),
  getStorageSync: key => storage.get(key),
  setStorageSync: (key, value) => storage.set(key, value),
  removeStorageSync: key => storage.delete(key),
  showToast() {},
  switchTab: navigate,
  redirectTo: navigate,
  reLaunch: navigate,
  login({ success }) {
    loginCount++;
    queueMicrotask(() => success({ code: 'login-code' }));
  },
  request({ url, data, success, fail }) {
    const endpoint = new URL(url).pathname.split('/member/')[1];
    requests.push(endpoint);
    const ok = result => success({ statusCode: 200, data: { code: 0, data: result } });
    if (endpoint === 'auth/login') {
      if (loginFailed) return fail({ errMsg: 'offline' });
      assert.equal(data.code, 'login-code');
      return ok({ user: profile, isNewUser: true, accessToken: 'access', refreshToken: 'refresh' });
    }
    if (endpoint === 'user/get') return ok(profile);
    if (endpoint === 'user/update') {
      updates.push(data);
      profile = { ...profile, ...data };
      if (data.mobile) profile.mobile = data.mobile.slice(0, 3) + '****' + data.mobile.slice(-4);
      return ok(profile);
    }
    throw Error(endpoint);
  },
  uploadFile({ filePath, name, formData, header, success }) {
    uploads.push({ filePath, name, formData, header });
    profile = { ...profile, ...formData, mobile: '139****1234', avatar: 'thumbnail', needsProfile: false };
    success({ statusCode: 200, data: JSON.stringify({ code: 0, data: profile }) });
  }
};
global.wx = { createPage(options) { page = options; } };
global.getCurrentPages = () => [{ route: 'pages/auth/login' }];
const vendor = require.resolve(path.join(dist, 'common/vendor.js'));
require.cache[vendor] = { exports: { index: uni, qrcode: require('qrcode-generator'), _export_sfc: options => options } };
function load(name) {
  const file = require.resolve(path.join(dist, 'pages', name + '.js'));
  delete require.cache[file];
  require(file);
  return { ...page, ...page.methods, ...page.data() };
}

test('游客首页不请求会员资料，连续点击登录和跳转过程中只交换一次凭证', async () => {
  const home = load('home/home');
  home.onShow();
  assert.equal(home.member.nickname, '游客');
  const login = load('auth/login');
  await login.onLoad();
  assert.deepEqual(requests, []);
  await Promise.all(Array.from({ length: 10 }, () => login.loginByWechat()));
  await login.loginByWechat();
  login.skipLogin();
  assert.equal(loginCount, 1);
  assert.deepEqual(requests, ['auth/login']);
  assert.deepEqual(routes, ['/pages/profile/profile?onboarding=1']);
});

test('手填手机号校验，头像和资料只提交一次', async () => {
  const editor = load('profile/profile');
  editor.onLoad({ onboarding: '1' });
  assert.ok(editor.ready, '首次进入资料页应直接使用登录结果');
  assert.equal(editor.form.nickname, '');
  editor.syncNickname({ detail: { value: '昵称' } });
  editor.chooseAvatar({ detail: { avatarUrl: 'wxfile://avatar' } });
  editor.onShow?.();
  assert.equal(editor.form.nickname, '昵称');
  const submit = mobile => editor.saveProfile({ detail: { value: { nickname: '微信昵称', mobile } } });
  await submit('123');
  assert.equal(uploads.length, 0);
  assert.deepEqual(requests, ['auth/login']);
  const save = () => submit('13998761234');
  await Promise.all([save(), save()]);
  assert.deepEqual(uploads, [{ filePath: 'wxfile://avatar', name: 'avatar',
    formData: { nickname: '微信昵称', mobile: '13998761234' }, header: { Authorization: 'Bearer access' } }]);
  assert.equal(routes.at(-1), '/pages/home/home');
  const api = require(path.join(dist, 'services/api.js'));
  assert.equal((await api.memberApi.getInfo()).avatar, 'thumbnail');
  assert.deepEqual(requests, ['auth/login']);
  const home = load('home/home');
  home.profileRevision = api.getProfileRevision();
  home.onShow();
  home.onShow();
  assert.deepEqual(requests, ['auth/login']);
});

test('只改昵称不回传掩码，修改号码可取消并重新输入', async () => {
  const editor = load('profile/profile');
  await editor.onLoad({});
  assert.equal(editor.form.mobile, '139****1234');
  editor.toggleMobile();
  editor.draftMobile = '13700000001';
  editor.toggleMobile();
  await editor.saveProfile({ detail: { value: { nickname: '昵称一' } } });
  assert.deepEqual(updates[0], { nickname: '昵称一' });
  const next = load('profile/profile');
  await next.onLoad({});
  next.toggleMobile();
  await next.saveProfile({ detail: { value: { nickname: '昵称二', mobile: '13800000002' } } });
  assert.deepEqual(updates[1], { nickname: '昵称二', mobile: '13800000002' });
  assert.equal(profile.mobile, '138****0002');
});

test('跳过后同一会员不反复引导，断网后允许用户主动重试', async () => {
  const auth = require(path.join(dist, 'services/auth.js'));
  const another = { id: '2', needsProfile: true };
  assert.ok(auth.shouldGuideProfile(another, false));
  auth.finishProfileGuide(another.id);
  assert.ok(!auth.shouldGuideProfile(another, false));
  storage.clear();
  loginFailed = true;
  const login = load('auth/login');
  await login.loginByWechat();
  assert.equal(login.wechatLoading, false);
  loginFailed = false;
  await login.loginByWechat();
  assert.equal(loginCount, 3);
});

test('微信登录和资料页保持固定布局，不创建原生加载动画', () => {
  const wxml = name => readFileSync(path.join(dist, 'pages', name + '.wxml'), 'utf8');
  const login = wxml('auth/login');
  // uni-app 会为传递属性的自定义组件自动生成 wx:if，页面主体仍需保持常驻。
  assert.doesNotMatch(login.replace(/<page-loading\b[^>]*>/g, ''), /wx:if=|\sloading[=>\s]/);
  const editor = wxml('profile/profile');
  assert.match(editor, /<form\s+class="profile-card/);
  assert.doesNotMatch(editor, /\sloading[=>\s]/);
});

test('弱网恢复会员信息时页面保持原位，并发读取复用一次请求', async t => {
  const api = require(path.join(dist, 'services/api.js'));
  const session = require(path.join(dist, 'services/request.js'));
  session.setTokens('active', 'refresh');
  api.passProfile(null);
  routes.length = 0;
  let send;
  const request = t.mock.method(uni, 'request', ({ success }) => { send = success; });
  const toast = t.mock.method(uni, 'showToast');
  const login = load('auth/login');
  const pending = login.onLoad();
  const other = api.memberApi.getInfo();
  assert.ok(login.restoring && login.wechatLoading);
  for (let i = 0; i < 5; i++) {
    await login.loginByWechat();
    login.skipLogin();
    await new Promise(resolve => setTimeout(resolve, 260));
    assert.deepEqual(routes, []);
    assert.ok(login.restoring && login.wechatLoading);
  }
  assert.equal(request.mock.callCount(), 1);
  send({ statusCode: 200, data: { code: 0, data: profile } });
  await Promise.all([pending, other]);
  assert.deepEqual(routes, ['/pages/home/home']);
  assert.equal(toast.mock.callCount(), 0);
  const home = load('home/home');
  assert.equal(home.member.nickname, profile.nickname);
  assert.equal(home.member.avatar, profile.avatar);
});

test('令牌过期后直接使用续期返回的会员资料，不再发起第二次查询', async t => {
  const api = require(path.join(dist, 'services/api.js'));
  const session = require(path.join(dist, 'services/request.js'));
  session.setTokens('expired', 'renewable');
  api.passProfile(null);
  routes.length = 0;
  const calls = [];
  t.mock.method(uni, 'request', ({ url, success }) => {
    const endpoint = new URL(url).pathname.split('/member/')[1];
    calls.push(endpoint);
    if (endpoint === 'user/get') return success({ statusCode: 401, data: {} });
    success({ statusCode: 200, data: { code: 0, data: {
      accessToken: 'fresh', refreshToken: 'rotated', user: profile
    } } });
  });
  await load('auth/login').onLoad();
  assert.deepEqual(calls, ['user/get', 'auth/refresh-token']);
  assert.deepEqual(routes, ['/pages/home/home']);
  assert.equal(session.getToken(), 'fresh');
});

test('点击登录后等待微信和后端返回期间只改变一次忙碌状态，成功只切换一次首页', async t => {
  storage.clear();
  routes.length = 0;
  const api = require(path.join(dist, 'services/api.js'));
  api.passProfile(null);
  let authorize, reply;
  const wxLogin = t.mock.method(uni, 'login', ({ success }) => { authorize = success; });
  const request = t.mock.method(uni, 'request', ({ success }) => { reply = success; });
  const toast = t.mock.method(uni, 'showToast');
  const page = load('auth/login');
  await page.onLoad();
  const changes = [];
  const login = new Proxy(page, {
    set(target, key, value) {
      if (target[key] !== value) changes.push([key, value]);
      return Reflect.set(target, key, value);
    }
  });
  const pending = login.loginByWechat();
  for (let i = 0; i < 6; i++) {
    if (i === 2) authorize({ code: 'test-code' });
    await new Promise(resolve => setTimeout(resolve, 220));
    await login.loginByWechat();
    login.goBack();
    assert.deepEqual(routes, []);
    assert.deepEqual(changes, [['wechatLoading', true]]);
  }
  assert.equal(wxLogin.mock.callCount(), 1);
  assert.equal(request.mock.callCount(), 1);
  reply({ statusCode: 200, data: { code: 0, data: {
    accessToken: 'member', refreshToken: 'renew', user: profile, isNewUser: false
  } } });
  await pending;
  assert.deepEqual(routes, ['/pages/home/home']);
  assert.equal(toast.mock.callCount(), 0);
  assert.equal(load('home/home').member.nickname, profile.nickname);
});

test('微信领券只发一次，核销后移除二维码并同步分类', async t => {
  const session = require(path.join(dist, 'services/request.js'));
  session.setTokens('coupon-user', 'renew');
  const offer = { id: '41', remaining: 1, name: '满减券', amount: 1050, min_spend: 10000 };
  const ticket = { ...offer, id: '81', template_id: '41', state: 'available', code: 'ABCD1234EF567890' };
  let claims = 0;
  t.mock.method(uni, 'request', ({ url, data, method, header, success }) => {
    assert.equal(header.Authorization, 'Bearer coupon-user');
    const reply = result => success({ statusCode: 200, data: { code: 0, data: result } });
    switch (new URL(url).pathname.split('/promotion/')[1]) {
      case 'coupon-template/page': return reply({ list: [{ ...offer }], total: 1 });
      case 'coupon/receive':
        assert.equal(method, 'POST');
        assert.equal(data.templateId, offer.id);
        claims++;
        return reply({ ...ticket });
      case 'coupon/get':
        assert.equal(data.id, ticket.id);
        return reply({ ...ticket });
      case 'coupon/page': {
        const list = ticket.state === data.state ? [{ ...ticket, code: undefined }] : [];
        return reply({ list, total: list.length });
      }
      default: throw Error(url);
    }
  });
  const coupons = load('coupons/coupons');
  await coupons.onShow();
  const row = coupons.rows[0];
  assert.equal(coupons.money(row.amount), 10.5);
  await Promise.all([coupons.act(row), coupons.act(row)]);
  assert.equal(claims, 1);
  assert.equal(row.ticket_id, ticket.id);
  assert.match(coupons.qr, /^data:image\/gif;base64,/);
  assert.equal(coupons.formatCode(ticket.code), 'ABCD 1234 EF56 7890');
  coupons.closeTicket();
  assert.equal(coupons.qr, '');
  await coupons.select('available');
  await coupons.act(coupons.rows[0]);
  assert.ok(coupons.qr);
  ticket.state = 'used';
  delete ticket.code;
  await coupons.refreshTicket();
  assert.equal(coupons.qr, '');
  assert.equal(coupons.ticket.state, 'used');
  assert.equal(coupons.rows.length, 0);
  coupons.onHide();
  assert.equal(coupons.ticket, null);
  load('mine/mine').openFunction('used');
  await coupons.onShow();
  assert.equal(coupons.rows[0].state, 'used');
  assert.equal(claims, 1);
});

test('离开优惠券页面后迟到的详情响应不能重新展示券码', async t => {
  const session = require(path.join(dist, 'services/request.js'));
  session.setTokens('coupon-user', 'renew');
  let reply;
  t.mock.method(uni, 'request', ({ success }) => { reply = success; });
  const coupons = load('coupons/coupons');
  const pending = coupons.act({ id: '15', ticket_id: '19' });
  coupons.onHide();
  reply({ statusCode: 200, data: { code: 0, data: { state: 'available', code: 'ABCDEF0123456789' } } });
  await pending;
  assert.equal(coupons.ticket, null);
  assert.equal(coupons.qr, '');
});

test('券列表与核销弹层不使用原生 loading 或默认按压效果', () => {
  const wxml = readFileSync(path.join(dist, 'pages/coupons/coupons.wxml'), 'utf8');
  const buttons = wxml.match(/<button\b[^>]*>/g);
  assert.equal(buttons.length, 3);
  for (const button of buttons) {
    assert.doesNotMatch(button, /\sloading[=>\s]/);
    assert.match(button, /hover-class="none"/);
  }
});

test('弱网领券和查看券保持按钮和列表稳定，成功无需重载、跳转或原生提示', async t => {
  const session = require(path.join(dist, 'services/request.js'));
  session.setTokens('coupon-user', 'renew');
  const coupons = load('coupons/coupons');
  const row = { id: '32', remaining: 1 };
  const other = { id: '20', remaining: 2 };
  const rows = coupons.rows = [row, other];
  const ticket = { id: '89', state: 'available', code: '0123456789ABCDEF' };
  const toast = t.mock.method(uni, 'showToast');
  const previousRoutes = routes.slice();
  let reply;
  const calls = [];
  t.mock.method(uni, 'request', ({ url, success }) => {
    calls.push(new URL(url).pathname.split('/promotion/')[1]);
    reply = () => success({ statusCode: 200, data: { code: 0, data: { ...ticket } } });
  });
  for (const initial of ['立即领取', '查看券']) {
    const pending = coupons.act(row);
    assert.equal(coupons.actionLabel(row), initial);
    await new Promise(resolve => setTimeout(resolve, 300));
    assert.equal(coupons.actionLabel(row), initial);
    assert.equal(coupons.busy, row.id);
    assert.equal(coupons.actionLabel(other), '立即领取');
    assert.equal(coupons.loading, false);
    assert.equal(coupons.ticket, null);
    await coupons.act(row);
    reply();
    await pending;
    assert.equal(coupons.ticket.id, ticket.id);
    assert.equal(coupons.rows, rows);
    assert.equal(coupons.busy, '');
    if (initial === '立即领取') {
      assert.match(coupons.notice, /领取成功/);
      coupons.closeTicket();
    }
  }
  const qr = coupons.qr;
  const refresh = coupons.refreshTicket();
  assert.equal(coupons.qr, qr);
  reply();
  await refresh;
  assert.equal(coupons.qr, qr);
  assert.equal(coupons.notice, '尚未核销');
  assert.equal(toast.mock.callCount(), 0);
  assert.deepEqual(calls, ['coupon/receive', 'coupon/get', 'coupon/get']);
  assert.deepEqual(routes, previousRoutes);
});

test('领券失败保留原列表，刷新失败保持详情打开，可原地重试', async t => {
  const session = require(path.join(dist, 'services/request.js'));
  session.setTokens('coupon-user', 'renew');
  const coupons = load('coupons/coupons');
  const rows = coupons.rows = [{ id: '1', remaining: 2 }];
  const request = t.mock.method(uni, 'request', ({ fail }) => fail({ errMsg: 'offline' }));
  await coupons.act(rows[0]);
  assert.equal(request.mock.callCount(), 1);
  assert.equal(coupons.rows, rows);
  assert.equal(coupons.busy, '');
  const ticket = coupons.ticket = { id: '3', state: 'available', code: '0000111122223333' };
  await coupons.refreshTicket();
  assert.equal(request.mock.callCount(), 2);
  assert.equal(coupons.ticket, ticket);
  assert.equal(coupons.busy, '');
  assert.match(coupons.notice, /刷新失败/);
});

test('所有页面使用同一个浮层组件，页面内容没有原生按钮 loading 或行内转圈', () => {
  const { pages } = JSON.parse(readFileSync(path.join(dist, 'app.json'), 'utf8'));
  for (const route of pages) {
    const wxml = readFileSync(path.join(dist, route + '.wxml'), 'utf8');
    assert.equal((wxml.match(/<page-loading\b/g) || []).length, 1, route);
    assert.doesNotMatch(wxml, /\sloading[=>\s]|class="spinner|正在加载|加载中…/, route);
  }
  const css = readFileSync(path.join(dist, 'components/page-loading/page-loading.wxss'), 'utf8');
  assert.match(css, /position:\s*fixed/);
  assert.match(css, /pointer-events:\s*none/);
});

test('我的切回好券保留列表，详情关闭，弱网下分类按最后一次点击提交', async t => {
  const session = require(path.join(dist, 'services/request.js'));
  const { tabMotion } = require(path.join(dist, 'services/pageFeedback.js'));
  session.setTokens('member-A', 'refresh-A');
  const coupons = load('coupons/coupons');
  const pending = [];
  t.mock.method(uni, 'request', ({ success }) => {
    pending.push(list => success({ statusCode: 200, data: { code: 0, data: { list, total: list.length } } }));
  });
  const next = async () => {
    await Promise.resolve();
    assert.ok(pending.length);
    return pending.shift();
  };
  const initial = coupons.onShow();
  (await next())([{ id: '12', remaining: 2 }]);
  await initial;
  const rows = coupons.rows;
  coupons.ticket = { code: 'ABCD1234EF567890' };
  coupons.qr = 'sensitive';
  coupons.onHide();
  assert.equal(coupons.rows, rows);
  assert.equal(coupons.ticket, null);
  assert.equal(coupons.qr, '');
  assert.equal(tabMotion(3), 'enter-right');
  const returning = coupons.onShow();
  assert.equal(coupons.motion, 'enter-left');
  const reply = await next();
  assert.equal(coupons.rows, rows);
  assert.ok(coupons.loading);
  reply([{ id: '12', remaining: 1 }]);
  await returning;
  assert.equal(coupons.rows[0].remaining, 1);
  const available = coupons.select('available');
  const slow = await next();
  const used = coupons.select('used');
  const fast = await next();
  assert.equal(coupons.current, 'offers');
  assert.equal(coupons.rows[0].id, '12');
  fast([{ id: '88', state: 'used' }]);
  await used;
  slow([]);
  await available;
  assert.equal(coupons.rows[0].id, '88');
  assert.equal(coupons.current, 'used');
  coupons.onHide();
  session.setTokens('member-B', 'refresh-B');
  const changed = coupons.onShow();
  assert.equal(coupons.rows.length, 0);
  (await next())([]);
  await changed;
  assert.equal(coupons.current, 'offers');
});

test('加载浮层按页面隔离，并发请求全部完成才结束，失败也释放计数', async t => {
  const { observeRequests } = require(path.join(dist, 'services/pageFeedback.js'));
  const { http } = require(path.join(dist, 'services/request.js'));
  const first = {}, second = {};
  let page = first;
  t.mock.method(global, 'getCurrentPages', () => [page]);
  const events = [], replies = [];
  t.mock.method(uni, 'request', options => replies.push(options));
  const read = () => http.get('/promotion/coupon/page');
  const a = read();
  const off = observeRequests(value => events.push(['A', value]));
  const b = read();
  page = second;
  const off2 = observeRequests(value => events.push(['B', value]));
  const c = read();
  const ok = { statusCode: 200, data: { code: 0, data: {} } };
  replies[0].success(ok);
  await a;
  assert.deepEqual(events, [['A', true], ['B', false], ['B', true]]);
  replies[1].fail({ errMsg: 'offline' });
  await assert.rejects(b);
  replies[2].success(ok);
  await c;
  assert.deepEqual(events.slice(-2), [['A', false], ['B', false]]);
  off();
  off2();
});

test('快速请求不闪现浮层，连续慢请求共用一次显示，卸载后不再触发', async t => {
  const { delayedIndicator } = require(path.join(dist, 'services/pageFeedback.js'));
  t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
  const events = [];
  const indicator = delayedIndicator(visible => events.push(visible));
  const tick = ms => t.mock.timers.tick(ms);
  indicator.update(true);
  tick(180);
  indicator.update(false);
  tick(500);
  assert.deepEqual(events, []);
  indicator.update(true);
  tick(280);
  indicator.update(false);
  tick(100);
  indicator.update(true);
  tick(140);
  assert.deepEqual(events, [true]);
  indicator.update(false);
  tick(30);
  assert.deepEqual(events, [true, false]);
  indicator.update(true);
  indicator.stop();
  tick(500);
  assert.deepEqual(events, [true, false]);
});

test('切回好券时可立即领券，迟到的列表请求不会覆盖领取结果', async t => {
  const session = require(path.join(dist, 'services/request.js'));
  session.setTokens('active-member', 'renew');
  const coupons = load('coupons/coupons');
  const row = { id: '91', remaining: 2 };
  coupons.rows = [row];
  coupons.ready = true;
  coupons.total = 1;
  let finishList;
  t.mock.method(uni, 'request', ({ url, success }) => {
    if (url.endsWith('/receive')) {
      success({ statusCode: 200, data: { code: 0, data: { id: '92', state: 'available', code: '01234567ABCDEF89' } } });
    } else {
      finishList = () => success({ statusCode: 200, data: { code: 0, data: { list: [{ id: '91', remaining: 2 }], total: 1 } } });
    }
  });
  const pending = coupons.onShow();
  await Promise.resolve();
  await coupons.act(row);
  assert.equal(coupons.ticket.id, '92');
  finishList();
  await pending;
  assert.equal(coupons.rows[0].ticket_id, '92');
  assert.equal(coupons.rows[0].remaining, 1);
  assert.equal(coupons.loading, false);
});

test('四个底部标签仅移动一个内容层，不为异步渲染的卡片重播入场动画', () => {
  for (const tab of ['home', 'parking', 'coupons', 'mine']) {
    const wxml = readFileSync(path.join(dist, 'pages', tab, tab + '.wxml'), 'utf8');
    assert.equal((wxml.match(/\btab-body\b/g) || []).length, 1, tab);
    const screen = load(tab + '/' + tab);
    assert.equal(screen.motionReady, false);
    screen.onReady();
    assert.equal(screen.motionReady, true);
    assert.ok(wxml.indexOf('<page-loading') > wxml.indexOf('tab-body'), tab);
  }
  const css = readFileSync(path.join(dist, 'app.wxss'), 'utf8');
  assert.match(css, /\.tab-body\.enter-right[^{}]*\{[^}]*animation-duration:\s*(?:460ms|0?\.46s)/);
  assert.doesNotMatch(css, /slide-content/);
  assert.match(css, /prefers-reduced-motion/);
});

test('微信积分使用本人凭证，重复点击只签到一次，余额和流水同步', async t => {
  const session = require(path.join(dist, 'services/request.js'));
  session.setTokens('point-user', 'renew');
  const api = require(path.join(dist, 'services/api.js'));
  const revision = api.getProfileRevision();
  let signed = false, count = 0;
  t.mock.method(uni, 'request', ({ url, method, data, header, success }) => {
    assert.equal(header.Authorization, 'Bearer point-user');
    const ok = result => success({ statusCode: 200, data: { code: 0, data: result } });
    switch (new URL(url).pathname.split('/points/')[1]) {
      case 'account/get': return ok({ signedToday: signed, signInPoints: 10, balance: signed ? 10 : 0, totalEarned: signed ? 10 : 0 });
      case 'sign-in':
        assert.equal(method, 'POST');
        assert.deepEqual(data, {});
        count++;
        signed = true;
        return ok({ pointsAmount: 10, balance: 10, signedToday: true });
      case 'record/page':
        assert.equal(data.pageNo, 1);
        return ok({ list: signed ? [{ recordNo: '91', changeAmount: 10, balanceAfter: 10 }] : [], total: signed ? 1 : 0 });
      default: throw Error(url);
    }
  });
  const ledger = load('points-records/points-records');
  await ledger.loadAccount();
  await Promise.all([ledger.signIn(), ledger.signIn()]);
  await ledger.signIn();
  assert.equal(count, 1);
  assert.equal(ledger.account.balance, 10);
  assert.equal(ledger.account.signedToday, true);
  assert.equal(ledger.records[0].balanceAfter, 10);
  assert.equal(api.getProfileRevision(), revision + 1);
  const activities = load('activity/activity');
  await activities.loadActivities();
  const daily = activities.activities.find(item => item.activityType === 1);
  assert.equal(daily.joinedToday, true);
  await activities.joinActivity(daily, 'signIn');
  assert.equal(count, 1);
});

test('会员等级使用微信凭证，预览五档不发请求、不改当前等级，签到升级后各页同步', async t => {
  const session = require(path.join(dist, 'services/request.js'));
  session.setTokens('tier-user', 'renew');
  const tiers = ['普通会员', '白银会员', '黄金会员', '铂金会员', '黑金会员'].map((name, i) => ({
    id: i + 1, code: 'LV' + (i + 1), name, upgradeThreshold: [0, 100, 500, 1500, 3000][i]
  }));
  Object.assign(tiers[4], { multiplierHundredths: 225, discountPercent: 85, benefits: ['生日礼', '专属客服'] });
  let calls = 0, earned = 90;
  const account = () => {
    const current = tiers.filter(tier => tier.upgradeThreshold <= earned).pop();
    return {
      levelId: current.id, levelCode: current.code, levelName: current.name,
      levelThreshold: current.upgradeThreshold, nextLevel: tiers[current.id] || null,
      totalEarned: earned, balance: earned - 40, signInPoints: 10, signedToday: earned >= 100
    };
  };
  t.mock.method(uni, 'request', ({ url, header, success }) => {
    calls++;
    assert.equal(header.Authorization, 'Bearer tier-user');
    const ok = value => success({ statusCode: 200, data: { code: 0, data: value } });
    switch (new URL(url).pathname.split('/app-api/')[1]) {
      case 'member/level/list': return ok(tiers);
      case 'member/user/get': return ok({ id: '52', nickname: '晨曦', pointsBalance: earned - 40, ...account() });
      case 'points/account/get': return ok(account());
      case 'points/sign-in': earned += 10; return ok({ ...account(), pointsAmount: 10 });
      default: throw Error(url);
    }
  });
  const page = load('member-benefits/member-benefits');
  await Promise.all([page.onShow(), page.onShow()]);
  assert.equal(calls, 3);
  assert.equal(page.profile.nickname, '晨曦');
  assert.equal(page.grade.progress, 50);
  assert.equal(page.grade.progressHint, '再获 50 分升至白银会员');
  tiers[1].upgradeThreshold = 1000;
  await page.onShow();
  assert.equal(page.grade.progressHint, '再获 950 分升至白银会员');
  assert.equal(page.grade.progress, 5);
  tiers[1].upgradeThreshold = 100;
  assert.equal(page.selected.id, 1);
  for (const tier of page.levels) page.selectLevel(tier);
  assert.equal(page.selected.name, '黑金会员');
  assert.equal(page.preview.rateText, '2.25 倍');
  assert.equal(page.preview.discountText, '8.5 折');
  assert.deepEqual(page.preview.benefits, ['生日礼', '专属客服']);
  assert.equal(page.grade.rateText, '1 倍');
  assert.equal(page.grade.discountText, '无折扣');
  assert.equal(page.grade.levelLabel, 'LV1 普通会员');
  assert.equal(calls, 6);
  assert.equal(page.loading, false);
  const center = load('member/member');
  await center.signIn();
  assert.equal(center.member.levelLabel, 'LV2 白银会员');
  await page.onShow();
  assert.equal(page.selected.id, 2);
  assert.deepEqual(page.preview.benefits, []);
  assert.equal(page.grade.progress, 0);
  assert.equal(page.grade.progressHint, '再获 440 分升至黄金会员');
  const home = load('home/home');
  await home.loadMemberSummary();
  assert.equal(home.member.levelName, 'LV2 白银会员');
  const mine = load('mine/mine');
  await mine.loadMine();
  assert.equal(mine.member.levelCode, 'LV2');
  assert.equal(mine.member.points, 60);
  earned = 3000;
  await page.onShow();
  assert.equal(page.grade.progress, 100);
  assert.equal(page.grade.progressHint, '已达最高等级');
  assert.equal(page.selected.id, 5);
});

test('等级初始化失败时释放加载状态，重试后恢复当前等级', async t => {
  require(path.join(dist, 'services/request.js')).setTokens('tier-retry', 'renew');
  const api = require(path.join(dist, 'services/api.js'));
  const tier = { id: 1, code: 'LV1', name: '普通会员', upgradeThreshold: 0 };
  let retry = false;
  t.mock.method(api.memberApi, 'getInfo', async () => ({ id: '30' }));
  t.mock.method(api.pointsApi, 'getAccount', async () => ({ levelId: 1, levelCode: 'LV1', levelName: '普通会员' }));
  t.mock.method(api.memberApi, 'getLevels', async () => {
    if (!retry) throw new Error('offline');
    return [tier];
  });
  const page = load('member-benefits/member-benefits');
  await page.loadLevels();
  assert.equal(page.failed, true);
  assert.equal(page.loading, false);
  retry = true;
  await page.loadLevels();
  assert.equal(page.failed, false);
  assert.equal(page.selected.code, 'LV1');
});

test('微信商城调用真实接口，超时重试复用请求号，兑换、出示核销码、取消后同步积分', async t => {
  const session = require(path.join(dist, 'services/request.js'));
  session.setTokens('product-user', 'renew');
  const item = { id: '218', name: '积分礼品', pointsPrice: 50, stock: 9, perMemberLimit: 3, exchanged: 1 };
  const order = { orderNo: 'EX12345678901234567890', status: 2, items: [{ goodsName: item.name, quantity: 2 }] };
  const code = '1234ABCD5678DEFA';
  const keys = [];
  const calls = [];
  t.mock.method(uni, 'request', ({ url, method, header, data, success, fail }) => {
    assert.equal(header.Authorization, 'Bearer product-user');
    const route = new URL(url).pathname;
    calls.push(route);
    const ok = result => success({ statusCode: 200, data: { code: 0, data: result } });
    switch (route) {
      case '/app-api/trade/points-goods/page': return ok({ total: 1, list: [item] });
      case '/app-api/trade/order/create':
        assert.equal(method, 'POST');
        assert.deepEqual(data, { goodsId: '218', quantity: 2, unitPoints: 50 });
        keys.push(header['X-Idempotency-Key']);
        if (keys.length === 1) return fail({ errMsg: 'timeout' });
        return ok({ ...order, verifyCode: code, balance: 900 });
      case '/app-api/trade/order/get':
        assert.equal(data.orderNo, order.orderNo);
        return ok({ ...order, verifyCode: code });
      case '/app-api/trade/order/page': return ok({ total: 1, list: [{ ...order }] });
      case '/app-api/trade/order/cancel':
        assert.equal(method, 'POST');
        assert.equal(data.orderNo, order.orderNo);
        order.status = 4;
        return ok({ ...order, balance: 1000 });
      default: throw Error(route);
    }
  });
  const mall = load('mall/mall');
  await mall.loadPage('goods', true);
  assert.equal(mall.goods[0].name, item.name);
  mall.openGoods(item);
  mall.pointsBalance = 1000;
  mall.changeQuantity(5);
  assert.equal(mall.quantity, 2);
  assert.equal(mall.computed.blocked.call(mall), '');
  await mall.submitOrder(item);
  assert.equal(mall.redeeming, false);
  await Promise.all([mall.submitOrder(item), mall.submitOrder(item)]);
  assert.equal(keys.length, 2);
  assert.ok(keys[0].length >= 16);
  assert.equal(keys[0], keys[1]);
  assert.equal(mall.pointsBalance, 900);
  assert.equal(mall.ticket.verifyCode, code);
  assert.match(mall.qr, /^data:image/);
  mall.onHide();
  assert.equal(mall.qr, '');
  await mall.showCode(mall.orders[0]);
  assert.equal(mall.ticket.verifyCode, code);
  await mall.refund(mall.orders[0]);
  assert.equal(mall.pointsBalance, 1000);
  assert.equal(mall.ticket, null);
  assert.equal(mall.orders[0].status, 4);
  assert.equal(calls.length, 7);
});

test('商城在会员切换时丢弃上一账号未完成的核销码请求', async t => {
  const api = require(path.join(dist, 'services/api.js'));
  const session = require(path.join(dist, 'services/request.js'));
  const mall = load('mall/mall');
  t.mock.method(api.mallApi, 'getOrder', async () => {
    session.setTokens('other', 'renew');
    return { status: 2, verifyCode: '1234ABCD5678DEFA' };
  });
  await mall.showCode({ orderNo: 'order-1' });
  assert.equal(mall.ticket, null);
  assert.equal(mall.qr, '');
});

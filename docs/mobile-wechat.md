# 微信小程序会员登录

## 应用边界

ThinkPHP 使用 topthink/think-multi-app。公共入口为 backend/public/index.php，Web 服务根目录应指向 backend/public。

| 客户端 | 对外前缀 | 路由入口 |
|---|---|---|
| frontend 管理后台 | /api | [admin](../backend/app/admin/route/app.php) |
| app 微信小程序 | /app-api | [mobile](../backend/app/mobile/route/app.php) |

后台继续使用原有 JWT 与 Cookie。小程序使用独立的随机令牌，数据库 mobile_session 只保存摘要和有效期。两端凭据不可互换。后台停用、删除会员或变更其 OpenID 会撤销该会员全部移动端会话。

## 部署与联调

1. 在 backend 目录安装 PHP cURL 扩展和项目依赖，运行 `composer install`、`php think migrate:run`。已有会员表的项目只会新增移动端会话表。新安装继续按项目说明初始化。
2. 在 backend/.env 配置以下字段。AppID 与 app/manifest.json 里的 mp-weixin.appid 保持一致。密钥只放在后端，不提交到仓库。修改后如使用常驻进程需重启服务。

```ini
WECHAT_MINI_APP_ID =
WECHAT_MINI_APP_SECRET =
WECHAT_MINI_TIMEOUT = 5
```

3. 运行 `php think run --host 127.0.0.1 --port 8000`。本机开发者工具默认连接 http://127.0.0.1:8000/app-api。真机使用能够访问的 HTTPS 地址，把域名加入小程序 request 和 uploadFile 合法域名，在 app/.env.local 设置 `VITE_APP_API_BASE_URL=https://你的域名/app-api` 并重新编译。
4. 用 HBuilderX 打开 app 运行到微信小程序，或在 app 目录安装 npm 依赖并执行 `npm run build:mp-weixin`。微信开发者工具使用与后端一致的 AppID。
5. 点击微信一键登录。首登后在后台会员管理核对资料，退出再登录应看到相同的会员编号。若未配置凭据，接口返回 503。小程序不会用模拟账号冒充真实登录。

## 移动端接口

请求和响应均使用 JSON。成功响应 code 为 0，包含 msg、data、traceId。错误使用对应 HTTP 状态码。除登录与令牌刷新外，请求头携带 `Authorization: Bearer <accessToken>`。

| 方法 | 路径 | 参数与结果 |
|---|---|---|
| POST | /app-api/member/auth/login | 提交 uni.login 返回的 code。返回 isNewUser、userId、user、accessToken、refreshToken、expiresIn、refreshExpiresIn |
| POST | /app-api/member/auth/refresh-token | 提交 refreshToken，返回新令牌对和会员资料，旧令牌对同时失效 |
| GET | /app-api/member/user/get | 当前会员的编号、昵称、头像、脱敏手机号、状态、注册时间和 needsProfile |
| PUT | /app-api/member/user/update | 提交 nickname 和选填的 mobile，更新本人资料 |
| POST | /app-api/member/user/profile | multipart 提交 nickname、avatar 图片和选填的 mobile，校验后同时保存 |
| POST | /app-api/member/auth/logout | 退出当前移动端会话 |

后端使用 [微信 code2Session](https://developers.weixin.qq.com/miniprogram/dev/OpenApiDoc/user-login/code2Session.html) 换取身份。仅以微信返回的 OpenID 查找会员，不信任前端传入的会员 ID 或 OpenID。一个库当前对应单个微信小程序。仅有手机号的会员不会自动合并。删除会员后再次登录会创建新会员，限制登录请使用停用。

访问令牌默认 15 分钟，刷新令牌从登录或成功轮换开始计算 1 小时，单次会话最长 8 小时。到期后需再次点击微信登录。登录本身不会读取手机号、头像或微信昵称。微信小程序已接入[会员积分](member-assets.md)和[优惠券](coupons.md)。非微信平台保留演示登录。商城兑换、停车等业务仍使用演示数据。

## 首次登录与会员资料

首次登录或升级后资料不完整时进入完善资料页。用户可通过[微信小程序原生按钮](https://uniapp.dcloud.net.cn/component/button)选择头像，并手动填写昵称和联系电话。保存或选择「稍后完善」后，本机记住该会员的选择。之后可从「我的 → 会员资料与账号设置」继续编辑。

- 运行 `php think migrate:run` 增加 wechat_member.avatar。PHP 需启用 GD，支持 JPEG、PNG 和 WebP。仅保存 160 × 160 的 JPEG 缩略图，不保留上传原图。单次上传上限 2 MB。
- 手机号由会员手动填写，无需微信取号或短信验证码。只接受 11 位中国大陆手机号，留空或省略 mobile 保留原值，已填写的号码以脱敏形式显示。点「修改」可输入新号码，保存时与头像、昵称一起提交。号码重复时整次更新失败。
- 手填号码未经所有权验证，只用于联系，不能用于登录、账号找回或合并会员。微信登录依旧使用 OpenID。
- 在 app 目录运行 `npm run build:mp-weixin` 编译，运行 `node --test scripts/test-wechat.cjs` 验证编译产物。验收时连续点击登录只应出现一次登录请求。选头像后应保留已输入的昵称和手机号，保存后首页和后台会员管理应显示相同头像。跳过登录进入首页不应请求会员资料。

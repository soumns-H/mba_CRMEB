# 通用管理系统基座 V1.0

ThinkPHP 多应用基座。管理端 frontend 使用 /api，微信小程序 app 使用 /app-api。两个应用共享会员资料，各自校验登录凭据。

| 项 | 值 |
|---|---|
| 本轮改造起点 | `99a5da2`（V1.0.0 UI/UX 改版后） |
| 当前状态 | [基座审查、操作变化与模块接入指南](docs/base-review.md) · 本轮本地回归通过 |
| 项目状态 | [docs/project-status.md](docs/project-status.md)（唯一当前进度入口） |
| 发布验收 | [docs/v1.0-release-acceptance.md](docs/v1.0-release-acceptance.md) |
| UI 设计说明 | [docs/frontend-ui-design.md](docs/frontend-ui-design.md) |
| 后端 | PHP 8.4（测试套件要求 ≥8.4.1）+ ThinkPHP 8.1.4 |
| 前端 | React 19.3 + TypeScript 5.9 + Vite 8.4 + React Router 8 |
| 数据库 | MySQL 8（`management_system`，utf8mb4） |
| 缓存 | Redis（`predis/predis`） |

> T02/T03/T04 是冻结设计依据，历史验收报告保留原始数字与结论。**当前实施状态只以 [project-status.md](docs/project-status.md) 为准。**

## 本轮基座改造

业务路由与访问策略共用一份声明，工作台与导航共用同一棵菜单树。用户、权限与角色、审计和会话管理复用分页查询。菜单表单按需加载，登录后可在顶栏头像面板中修改密码或退出。

侧栏与顶栏齐顶，页面随可视高度调整。角色授权支持按页面查看权限联动菜单，一次保存。既有角色可按需补齐或隐藏入口。详见[操作说明及截图](docs/frontend-ui-design.md)。

管理员保护改造已通过 53 项后端相关测试、177 项前端测试、7 项菜单与会话浏览器测试，以及 Oxlint 和生产构建。新增模块、测试环境与兼容说明见 [审查记录](docs/base-review.md)。

已有数据库升级时，在目标库执行一次 [管理功能升级脚本](backend/database/upgrade_admin_access.sql)。脚本只补充用户删除权限及内置超管的对应授权，清理已合并的标准权限清单菜单和该入口的绑定。缺少审计日志或 Session 管理入口的旧库，再执行[菜单补齐脚本](backend/database/restore_system_menus.sql)，只为已有相应读取权限的角色绑定新增入口。全新安装沿用下方初始化流程。

默认访问令牌有效期为 15 分钟。自登录或最近一次成功刷新起，满 1 小时未续期需重新登录，满 3 小时按 Session 空闲超时处理。单次登录最长 8 小时。普通业务请求不重置计时。

### 营销管理

[优惠券配置与验收](docs/coupons.md)涵盖公开领券、定向发放、会员券包和到店核销。

### 微信会员管理

在会员列表点「积分」可补发、扣减及回退积分，点「优惠券」可查看该会员持券记录、定向发券及撤销核销。详见[会员积分和优惠券验收说明](docs/member-assets.md)。

后台入口为「系统管理 → 会员管理」。会员资料存放在独立的 wechat_member 表中，与后台账号、密码及角色分离。当前支持一个微信小程序，首次微信登录按 OpenID 自动注册或复用会员。配置、联调与接口详见[微信小程序登录](docs/mobile-wechat.md)。

- 旧库在 backend 目录执行 php think migrate:run，再对同一库执行[会员菜单与权限升级脚本](backend/database/upgrade_member_access.sql)。新安装使用常规迁移和初始化流程。
- 默认给内置超级管理员开放。其他角色在「权限与角色」里勾选会员管理的查看权限与所需写权限。
- 昵称必填。11 位中国大陆手机号和微信 OpenID 至少填写一项，各自唯一。OpenID 区分大小写。列表展示脱敏手机号和缩略 OpenID。删除会永久移除本地会员资料。
- 接口前缀为 /api/v1/system/members。GET 支持 keyword、status、page、page_size，POST 新增，GET、PUT、DELETE 追加 /{id} 用于查询、编辑、删除。

## 1. V1.0 交付范围

已实现并冻结：

- 工程基础：统一响应、异常、错误码、Request ID、访问日志、健康检查；
- 身份认证：JWT、Refresh 轮换、Session、改密、管理员重置、密钥 Registry、审计、熔断恢复；
- 授权：RBAC0、多角色权限并集、超管规则、路由访问声明、菜单导航过滤；
- 系统管理：用户、权限与角色、菜单、审计查询、Session 管理；
- 管理后台：登录、可选改密提醒、统一请求与认证状态、动态导航、页面/按钮权限；
- 交付基础：迁移、Seeder、初始化、测试与发布验收。

V1.0 **不做**：插件市场/运行时启停、多租户/多组织、部门、RBAC 继承、ABAC/数据范围、工作流/低代码、CRM/订单等业务模块、微服务/事件总线、为未来业务预置抽象层或表。

## 2. 启动

```powershell
# 后端
cd backend
composer install
Copy-Item .example.env .env   # 修改 DB_* / REDIS_*
php think run --host 127.0.0.1 --port 8000

# 前端（另开终端）
cd frontend
npm install
npm run dev                  # http://127.0.0.1:5173
```

健康检查：`GET /api/ping`、`GET /api/health`。

初始化：

```powershell
cd backend
php think migrate:run
php think seed:bootstrap
```

单机默认在第一次 HTTP 访问时由站点 PHP 用户自动生成和维护签名密钥。更新保留后端 keys/ 与 .env。详见[部署与恢复说明](deploy/backend/DEPLOY.md)。

## 3. 验证

```powershell
# 后端（先切 ms_test / Redis 15）
cd backend
php vendor/bin/phpunit --no-coverage

# 前端
cd ..\frontend
npm run test
npx tsc --noEmit
npm run lint
npm run build
```

Playwright 需要真实后端与已 seed 的 `ms_test`。

### V1.0 历史验收证据

| 测试 | 结果 | 对应基线 |
|---|---|---|
| 后端 PHPUnit | 218 tests / 1038 assertions 通过 | `07d9a59`（后端未改） |
| 前端 Vitest | 25 files / 157 tests 通过 | `b885917` |
| TypeScript / ESLint / Build | 通过 / 0 errors 0 warnings / ✓ | `b885917` |
| **完整 Playwright** | **38 / 38 通过** | `b885917` |
| S4-0 历史全量 Playwright | 28 passed / 5 failed（历史） | `857597b` |

**完整 Playwright 已在发布验收中重新执行并 38/38 通过；S4-0 的 28/33 仅作为历史记录保留。**

## 4. 仓库与分支

| 远端 | 地址 |
|---|---|
| Gitee | `https://gitee.com/johnjie/mab_crmeb.git` |
| GitHub | `https://github.com/soumns-H/mba_CRMEB.git` |

| 分支 | 用途 |
|---|---|
| `master`（GitHub `main`） | 开发主线 |
| `review/t04-rc6` | 与主线保持同一提交的评审快照 |

当前没有 CI；构建与测试为本地执行。分支保护与 CI 属于发布治理待办，不阻塞业务代码。

## 5. 文档入口

| 文件 | 职责 |
|---|---|
| [project-status.md](docs/project-status.md) | 唯一当前进度、冻结范围与缺陷清单 |
| [v1.0-release-acceptance.md](docs/v1.0-release-acceptance.md) | V1.0 固定验收清单、结果与发布结论 |
| [frontend-ui-design.md](docs/frontend-ui-design.md) | UI 设计系统、页面改版与截图证据 |
| [api-contract.md](docs/api-contract.md) | 统一 API 契约 |
| `t02-*` / `t03-*` / `t04-*` | 冻结设计依据（历史决策） |
| `batch*-acceptance-report.md`、`t06-*-acceptance-report.md` | 历史验收记录 |
| [repository-audit-remediation-plan.md](docs/repository-audit-remediation-plan.md) | **历史整改方案**，不再作为当前任务清单 |
| [t06-3-menu-management-design.md](docs/t06-3-menu-management-design.md) | **历史设计基线**，菜单页面已实现 |
| [v1.0-complete-project-roadmap.md](docs/v1.0-complete-project-roadmap.md) | **历史路线图**，阶段划分已执行完毕 |

## 6. 目录结构

```text
management-system/
├── backend/        ThinkPHP 8：app/auth、app/system、app/support、database、tests
├── frontend/       React 19：src/app、pages、shared/api、shared/auth、tests、e2e
└── docs/           当前状态、发布验收、冻结设计与历史记录
```

## 7. V1.0 发布基线冻结与变更规则

已关闭模块（T01、Batch1–4、T06-1/2/3、S1–S3、S4-0、S4-1a/b/c）进入冻结区。

只有以下证据可以重开：

1. 可复现功能错误；
2. 安全漏洞或权限绕过；
3. 数据一致性/事务/并发问题；
4. 与冻结接口或数据库契约实际冲突；
5. 现有测试证明原通过行为失败。

“代码不够优雅”“提前为插件预留”“想再抽象一次”“历史文档还有待办描述”不构成重开理由。此类事项进入技术债，不阻断 V1.0。

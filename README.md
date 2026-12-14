# 通用管理系统基座 V1.0

前后端分离、模块化单体、单组织单实例的通用后台管理系统基座。

| 项 | 值 |
|---|---|
| 当前基线 | `d2d771d`（V1.0.0 UI/UX 改版） |
| 当前状态 | **V1.0.0 验收通过；企业后台 UI/UX 改版完成** |
| 项目状态 | [docs/project-status.md](docs/project-status.md)（唯一当前进度入口） |
| 发布验收 | [docs/v1.0-release-acceptance.md](docs/v1.0-release-acceptance.md) |
| UI 设计说明 | [docs/frontend-ui-design.md](docs/frontend-ui-design.md) |
| 后端 | PHP 8.4（测试套件要求 ≥8.4.1）+ ThinkPHP 8.1.4 |
| 前端 | React 19.3 + TypeScript 5.9 + Vite 8.4 + React Router 8 |
| 数据库 | MySQL 8（`management_system`，utf8mb4） |
| 缓存 | Redis（`predis/predis`） |

> T02/T03/T04 是冻结设计依据，历史验收报告保留原始数字与结论。**当前实施状态只以 [project-status.md](docs/project-status.md) 为准。**

## 1. V1.0 交付范围

已实现并冻结：

- 工程基础：统一响应、异常、错误码、Request ID、访问日志、健康检查；
- 身份认证：JWT、Refresh 轮换、Session、改密、管理员重置、密钥 Registry、审计、熔断恢复；
- 授权：RBAC0、多角色权限并集、超管规则、路由访问声明、菜单导航过滤；
- 系统管理：用户、角色、权限清单、菜单、审计查询、Session 管理；
- 管理后台：登录、强制改密、统一请求与认证状态、动态导航、页面/按钮权限；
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

安装/备份/恢复的最终说明见发布验收文档。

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

### 最近实际证据

| 测试 | 结果 | 对应基线 |
|---|---|---|
| 后端 PHPUnit | 218 tests / 1038 assertions 通过 | `07d9a59`（后端未改） |
| 前端 Vitest | 25 files / 156 tests 通过 | `d2d771d` |
| TypeScript / ESLint / Build | 通过 / 0 errors 0 warnings / ✓ | `d2d771d` |
| **完整 Playwright** | **38 / 38 通过** | `d2d771d` |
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

## 7. 冻结与变更规则

已关闭模块（T01、Batch1–4、T06-1/2/3、S1–S3、S4-0、S4-1a/b/c）进入冻结区。

只有以下证据可以重开：

1. 可复现功能错误；
2. 安全漏洞或权限绕过；
3. 数据一致性/事务/并发问题；
4. 与冻结接口或数据库契约实际冲突；
5. 现有测试证明原通过行为失败。

“代码不够优雅”“提前为插件预留”“想再抽象一次”“历史文档还有待办描述”不构成重开理由。此类事项进入技术债，不阻断 V1.0。

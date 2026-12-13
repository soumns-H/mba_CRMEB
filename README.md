# management-system · 通用管理系统基座 V1.0

前后端分离 + 模块化单体 + 单组织单实例的管理系统基座。

| 项 | 值 |
|---|---|
| 当前基线 | `0a6383e`（2026-12-13） |
| 当前阶段 | T01、批次 1–4、T06-1、T06-2、T06-3-BE 已关闭；T06-3-FE 暂停 |
| 项目状态 | 见 [docs/project-status.md](docs/project-status.md)（唯一进度入口） |
| 后端 | ThinkPHP 8.1（`topthink/framework` ^8.0，Composer 锁版本） |
| 前端 | React 19 + TypeScript 5.9 + Vite 8 + React Router 8 |
| 数据库 | MySQL 8（`management_system`，utf8mb4） |
| 缓存 | Redis（`predis/predis`） |
| 认证 | JWT RS256 + Refresh 轮换 + Session（T04 已实施） |

> 历史冻结设计 T02/T03/T04 只描述设计；**实施状态以 `docs/project-status.md` 为准**。

---

## 1. 仓库与分支

| 远端 | 地址 |
|---|---|
| Gitee | `https://gitee.com/johnjie/mab_crmeb.git` |
| GitHub | `https://github.com/soumns-H/mba_CRMEB.git` |

| 分支 | 用途 |
|---|---|
| `master`（GitHub 为 `main`） | 开发主线 |
| `review/t04-rc6` | 与主线保持同一提交的评审快照 |

**无 CI**：构建与测试目前本地执行（见 §4）。任何修改都必须提交并四路推送。

---

## 2. 目录结构

```text
management-system/
├── backend/                 ThinkPHP 8 单应用
│   ├── app/
│   │   ├── auth/            认证、JWT、Session、RBAC、审计
│   │   ├── system/          用户、角色、菜单管理
│   │   ├── support/         统一响应 / 异常 / 错误码
│   │   └── middleware/      请求追踪
│   ├── config/              permissions.php、menu_components.php 等
│   ├── database/            11 个迁移 + 7 个 Seeder + 校验脚本
│   ├── route/               app.php、auth.php、system.php
│   └── tests/               Integration / Support Worker / HTTP Smoke
├── frontend/                React 19 + Vite
│   ├── src/
│   │   ├── app/             路由注册、导航构建、RequireAuth/Permission
│   │   ├── pages/           登录 / 改密 / 用户 / 角色 / 权限 / 菜单占位
│   │   ├── shared/api/      authorizedClient、业务 API
│   │   ├── shared/auth/     tokenStore、sessionRuntime
│   │   └── shared/ui/       通用组件与样式
│   ├── tests/               Vitest
│   └── e2e/                 Playwright Chromium
└── docs/                    设计、验收、状态、整改方案
```

---

## 3. 启动

```powershell
# 后端
cd backend
composer install
php think run --host 127.0.0.1 --port 8000

# 前端（另开终端）
cd frontend
npm install
npm run dev          # http://127.0.0.1:5173
```

环境变量：复制 `backend/.example.env` 为 `backend/.env`，按本机修改 `DB_*` / `REDIS_*`；`.env` 不提交。
测试使用独立库 `ms_test` + Redis DB 15；测试前切换、测试后恢复，禁止 `FLUSHDB`。

---

## 4. 验证

```powershell
# 后端
curl http://127.0.0.1:8000/api/ping
curl http://127.0.0.1:8000/api/health
cd backend
php vendor/bin/phpunit --no-coverage

# 前端
cd ..\frontend
npm run lint
node .\node_modules\vitest\vitest.mjs run
npm run build
```

最近一次本地记录（基线 `0a6383e`）：后端 **153 tests / 694 assertions**；前端 **115 tests**；用户管理 E2E **6/6**。历史数字不改写，详见状态文件与验收报告。

---

## 5. 文档

| 文档 | 内容 |
|---|---|
| [project-status.md](docs/project-status.md) | 项目进度唯一入口 |
| [repository-audit-remediation-plan.md](docs/repository-audit-remediation-plan.md) | 审计缺陷整改方案（未实施） |
| [api-contract.md](docs/api-contract.md) | T01 统一 API 契约 |
| [t02-authz-semantic-contract.md](docs/t02-authz-semantic-contract.md) | 授权语义（冻结） |
| [t03-schema-design.md](docs/t03-schema-design.md) | 数据库设计（冻结，已实施） |
| [t04-auth-core-design.md](docs/t04-auth-core-design.md) | 认证核心设计（冻结，已实施） |
| [t06-2-be-acceptance-report.md](docs/t06-2-be-acceptance-report.md) | 用户管理后端验收 |
| [t06-3-be-acceptance-report.md](docs/t06-3-be-acceptance-report.md) | 菜单管理后端验收 |
| [t06-3-menu-management-design.md](docs/t06-3-menu-management-design.md) | 菜单管理设计（BE 关闭 / FE 未开始） |

---

## 6. 路线图

| 阶段 | 内容 | 状态 |
|---|---|---|
| T01 | 工程骨架 | 关闭 |
| 批次 1–4 | 数据库、认证、RBAC、前端认证 | 关闭 |
| T06-1 | 角色管理 | 关闭 |
| T06-2 | 用户管理 | 关闭 |
| T06-3-BE | 菜单管理后端 | 关闭（`0a6383e`） |
| A | 状态同步与整改设计 | 本文件所在阶段 |
| B | 跨层/认证一致性修复 | 待授权 |
| T06-3-FE | 菜单管理前端 | 暂停 |
| T06-4 | 审计日志前端 | 未开始 |
| T06-5 | 管理员 Session 管理 | 未开始 |
| T07 | V1.0 集成与部署交付 | 未开始 |

---

## 7. 已知问题

当前审计确认的 P1/P2：三级导航、Seeder 覆盖 `parent_id`、Session 空闲语义与 `end_reason`、登录审计失败 401、Seeder 并发重试、数字边界。完整清单见 [project-status.md §5](docs/project-status.md) 与整改方案。

---

## 8. 约定

- 统一 envelope：`{code, message, data, request_id}`；`data` 只能是对象或 `null`。
- 请求 ID 在请求头、响应头、日志一致。
- 业务错误码与 HTTP 状态分离；不泄露内部异常。
- 前端统一处理超时、取消、网络错误、响应格式错误。
- 日志写入失败不得破坏正常业务响应。

---

## 9. 提交与推送规范

**任何修改都必须提交并推送到两个远端，四个 ref 指向同一提交。**

| 项 | 规则 |
|---|---|
| 远端 | `gitee`（master）+ `github`（main）双推 |
| 分支同步 | `review/t04-rc6` 快进到同一提交 |
| 提交粒度 | 一个批次 / 一个完整改动一个提交 |
| 提交信息 | `type(scope): summary` |
| 提交前 | 工作区干净，不提交 `.env`、`vendor/`、`node_modules/`、`runtime/`、明文密钥 |

```powershell
git push gitee master
git push gitee master:review/t04-rc6
git push github master:main
git push github master:review/t04-rc6
```

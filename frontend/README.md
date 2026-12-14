# frontend · React 19 + Vite

通用管理系统基座 V1.0 前端（管理后台）。

| 项 | 值 |
|---|---|
| 基线 | `14f2cbf`（V1.0.0 UI/UX 改版） |
| 技术栈 | React 19.3、TypeScript 5.9、Vite 8.4、React Router 8、lucide-react、Vitest、Playwright |
| 后端 | `http://127.0.0.1:8000` |
| 项目状态 | [docs/project-status.md](../docs/project-status.md) |
| 发布验收 | [docs/v1.0-release-acceptance.md](../docs/v1.0-release-acceptance.md) |
| UI 设计说明 | [docs/frontend-ui-design.md](../docs/frontend-ui-design.md) |

## 1. 启动

```powershell
cd frontend
npm install
npm run dev          # http://127.0.0.1:5173
```

开发代理指向后端 8000；如后端地址不同，检查 `vite.config.ts` 的 proxy 配置。

## 2. 目录

```text
src/
├── app/                 App、路由注册、BasicLayout、RequireAuth、RequirePermission
├── pages/               Login / ChangePassword / Home / system/*
├── shared/api/          authorizedClient、auth、roles、users、menus、audit、sessions
├── shared/auth/         tokenStore、sessionRuntime、authContext、Can、refreshAfterWrite
├── shared/ui/           Loading、PlaceholderPage 等
└── styles/              global.css
tests/                   Vitest（API、认证、权限、表单）
e2e/                     Playwright Chromium
```

## 3. 认证与请求

- Access Token 仅保存在内存（`tokenStore`），不写 localStorage；
- Refresh 由 HttpOnly Cookie + CSRF 双提交完成，`sessionRuntime` 负责 single-flight；
- 401 `AUTH_TOKEN_EXPIRED` → 刷新一次并重放；刷新失败 → 清理状态并回登录；
- 403 / 503 / 网络错误不触发登出；
- 业务 API 统一使用 `authorizedClient`，页面按钮用 `<Can permission="...">`，后端仍做最终授权。

## 4. 页面状态

| 页面 | 状态 |
|---|---|
| 登录 / 强制改密 | 已实现 |
| 用户管理 | 已实现（列表、新建抽屉、编辑、角色分配、重置密码、启停、详情） |
| 角色管理 | 已实现（列表、编辑、权限/菜单绑定、状态） |
| 权限清单 | 已实现 |
| 菜单管理 | 已实现（树表、创建目录/菜单、编辑、启停、删除） |
| 审计日志 | 已实现（只读查询、过滤、分页、meta 展开） |
| Session 管理 | 已实现（跨用户查询、状态筛选、强制下线） |

## 5. 测试

```powershell
npm run lint
node .\node_modules\vitest\vitest.mjs run
npm run build

# Playwright（需后端已启动、测试库已 seed）
node .\node_modules\@playwright\test\cli.js test
node .\node_modules\@playwright\test\cli.js test users.spec.ts
```

当前记录（`14f2cbf`）：Vitest **25 文件 / 156 tests**；完整 Playwright **38/38**；TypeScript / ESLint / Build 通过。历史 S4-0 全量 Playwright 为 **28/33**，已完成本轮完整重跑。

## 6. 约定

- 不引入新 UI 框架；复用现有样式与组件。
- 不做乐观更新；成功后再刷新。
- 前端隐藏按钮不作为授权措施。
- 1440×900 为桌面验收基线。

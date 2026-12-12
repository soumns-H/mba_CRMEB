# 批次 4 最终验收报告 · 前端认证接入（B4-5）

| 项 | 值 |
|---|---|
| 切片 | B4-1 ~ B4-5 |
| 设计基线 | T02/T03/T04 冻结（未修改）、T05 前端认证约定 |
| 日期 | 2026-12-12 |
| 结论 | 批次 4 通过（真实浏览器 7/7） |

---

## 1. 交付范围

| 切片 | 内容 |
|---|---|
| 切片 1 | TokenStore、single-flight Refresh、AuthProvider、登录页、路由守卫 |
| B4-2A | Refresh CSRF Header、错误分类（401/403/503/网络）、迟到 401 |
| B4-2B | 强制改密页面、统一跳转决策、改密后清空状态 |
| B4-3 | `<Can>`、403 统一通知、认证最终失效事件 |
| B4-4 | 菜单根节点修复、静态路由注册表、占位页、页面权限门禁 |
| B4-5 | Lint 清零、Playwright 真实浏览器 E2E |

## 2. Lint 修复（0 errors / 0 warnings）

- 拆分 `authContext.ts`（Context + `useAuth`）与 `AuthProvider.tsx`（仅组件导出）。
- `AuthProvider` 改为 `useSyncExternalStore` 订阅 `authStore`，**移除 effect 内 setState**。
- 启动恢复 `bootstrapAuth()` 在模块加载时执行一次；认证失效/强制改密事件在模块级订阅。
- 删除测试中未使用的 `vi` 导入；未关闭或忽略任何规则。

## 3. 测试结果（真实执行）

```
npm test (vitest):   16 files / 88 tests passed
npx tsc -b:          exit 0
npm run build:       ✓ built
npm run lint:        0 errors / 0 warnings
backend PHPUnit:     OK (96 tests, 395 assertions)
```

## 4. Playwright 真实浏览器 E2E

- 真实 Chromium 1181（本机缓存，`executablePath` 指定）。
- Vite 5173 代理到真实 ThinkPHP 8000（`ms_test` + Redis DB 15）。
- 未 Mock 登录 / Refresh / `/auth/me` / Logout。

```
Running 7 tests using 1 worker
ok 1 正常登录进入首页
ok 2 错误密码显示登录错误且不触发全局退出
ok 3 退出后清除 Cookie，旧 Refresh 不能恢复会话
ok 4 强制改密：门禁、刷新保持、成功改密后重新登录
ok 5 刷新浏览器通过 Refresh Cookie 恢复登录，并携带 CSRF Header
ok 6 超管看到完整系统菜单并可进入占位页
ok 7 受限用户菜单只显示已授权项，直接访问受限页面被拒绝

7 passed (35.8s)
```

浏览器实际观察：`ms_rt` Cookie 存在/清除、Refresh 请求携带 `X-CSRF-Token`、刷新后恢复登录、强制改密刷新后仍被门禁、受限菜单隐藏与页面无权限状态、未知路由 404。

## 5. 环境与清理

- 后端 `.env` 临时切换 `DB_NAME=ms_test`、`REDIS_SELECT=15`，结束后恢复。
- E2E 用户/角色/绑定由 `backend/tests/e2e_seed.php seed|cleanup` 管理，结束后已清理。
- 未执行 `FLUSHDB`/`FLUSHALL`；未连接正式库。
- Playwright `test-results/`、`playwright-report/` 已加入忽略，不提交。

## 6. 未验证项（不计入通过）

| 项 | 说明 |
|---|---|
| 并发 401 的浏览器级 HTTP 计数 | 单元测试覆盖 single-flight 与迟到 401；浏览器级计数未实现（access token 15 分钟过期，未在 E2E 中强制制造） |
| 浏览器内直接调用受限 API 的 403 | 页面权限已测；API 403 由既有 HTTP 冒烟覆盖，浏览器未单独断言 |
| Refresh 403/503/网络故障的浏览器注入 | 单元测试覆盖分类与不误登出；浏览器未注入 |
| 真实密码过期/被撤销会话的 E2E | 未构造 |
| 11 个页面视觉回归 | 仅基础占位样式 |

## 7. 结论

批次 4 的认证、续期、强制改密、权限呈现、菜单路由与真实浏览器链路已形成闭环。未验证项已列明，不阻塞批次 4 验收。

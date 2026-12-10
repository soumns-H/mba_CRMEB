# management-system · 通用管理系统基座 V1.0

前后端分离 + 模块化单体 + 单组织单实例的管理系统基座。
当前仓库处于**设计冻结、尚未进入业务实施**的阶段。

| 项 | 值 |
|---|---|
| 项目阶段 | T01 阶段性关闭；T02 / T03 / T04 设计冻结；T05 / T06 未实施 |
| 后端 | ThinkPHP 8（`topthink/framework` ^8.0，单应用，Composer 锁版本） |
| 前端 | React 19 + TypeScript 5.9 + Vite 8 + React Router 8 |
| 数据库 | MySQL 8（`management_system`，utf8mb4） |
| 缓存 | Redis（`predis/predis`） |
| 认证 | 设计已冻结（T04），**代码未实现** |

> **实施状态**：建表、安装依赖、执行 Seeder、编写认证代码**均未授权**。
> 本仓库当前可运行的部分只有 T01 的运输层（统一响应 / 异常 / 请求追踪 / 健康检查）。

---

## 1. 仓库与分支

| 远端 | 地址 |
|---|---|
| Gitee | `https://gitee.com/johnjie/mab_crmeb.git` |
| GitHub | `https://github.com/soumns-H/mba_CRMEB.git` |

| 分支 | 用途 |
|---|---|
| `master`（GitHub 为 `main`） | 设计基线主线 |
| `review/t04-rc6` | T04 rc6 评审快照（已合入主线） |

**无 CI**：当前没有配置持续集成，构建与测试需本地执行（见 §5）。

---

## 2. 目录结构

```text
management-system/
├── backend/            ThinkPHP 8 单应用
│   ├── app/
│   │   ├── support/    ApiResponse / ApiException / ErrorCode
│   │   ├── middleware/ RequestTrace（请求 ID + 访问日志）
│   │   ├── controller/ Health（ping / health）
│   │   └── ExceptionHandle.php
│   ├── route/app.php
│   ├── config/
│   └── composer.json / composer.lock
├── frontend/           React 19 + Vite
│   ├── src/
│   │   ├── shared/api/     client.ts / errors.ts / contracts.ts
│   │   ├── shared/hooks/   useRequest.ts
│   │   ├── shared/ui/      Loading / ErrorBlock
│   │   ├── pages/          HomePage / NotFoundPage
│   │   └── app/            App / router
│   └── tests/          client.test.ts / useRequest.test.tsx
└── docs/
    ├── api-contract.md
    ├── t01-acceptance-closure.md
    ├── t02-authz-semantic-contract.md
    ├── t03-schema-design.md
    └── t04-auth-core-design.md
```

---

## 3. 环境要求

| 组件 | 要求 | 本项目实测 |
|---|---|---|
| PHP | `composer.json` 声明 ≥ 8.0；建议 8.1+ | 8.4.17（NTS x64，`PHP_INT_SIZE=8`） |
| Composer | 2.x | 2.9.5 |
| Node.js | ≥ 22.12（React Router 8 要求） | 24.14.1 |
| MySQL | 8.x | 8.0.12 |
| Redis | 6.x+ | 本机可用 |

`predis/predis` 是纯 PHP 客户端，**不需要** `redis` 扩展。

---

## 4. 启动

```powershell
# 后端
cd backend
composer install
php think run --host 127.0.0.1 --port 8000

# 前端（另开终端）
cd frontend
npm install
npm run dev
```

环境变量：复制 `backend/.example.env` 为 `backend/.env`，按本机修改 `DB_*` / `REDIS_*`。
`.env` 已被 `.gitignore` 排除，**不要提交**。

---

## 5. 验证

```powershell
# 后端
curl http://127.0.0.1:8000/api/ping
curl http://127.0.0.1:8000/api/health

# 前端
cd frontend
node .\node_modules\vitest\vitest.mjs run   # 25 tests
npm run build
npm run lint
```

后端目前**没有可执行测试**（`backend/tests/` 不存在），T01 交付时的 45/45 无法从仓库复现，已记为遗留项 L5。

---

## 6. 设计文档

| 文档 | 版本 | 状态 |
|---|---|---|
| [api-contract.md](docs/api-contract.md) | — | T01 统一契约 |
| [t01-acceptance-closure.md](docs/t01-acceptance-closure.md) | — | 阶段性关闭（遗留 L1–L5） |
| [t02-authz-semantic-contract.md](docs/t02-authz-semantic-contract.md) | v0.2.4 | 冻结 |
| [t03-schema-design.md](docs/t03-schema-design.md) | v0.6 | 冻结（8 表 / 66 字段） |
| [t04-auth-core-design.md](docs/t04-auth-core-design.md) | v1.0 | 冻结（含 §18 冻结记录） |

T04 冻结新增的 T04 自有表：`auth_audit_log`、`auth_runtime_state`、`auth_pending_op`。

---

## 7. 路线图

| 批次 | 内容 | 状态 |
|---|---|---|
| T01 | 工程骨架 | 阶段性关闭 |
| T02 | 认证授权语义契约 | 冻结 |
| T03 | 数据库详细设计 | 冻结 |
| T04 | 认证授权核心设计 | 冻结 |
| 实施 1 | Migration + Seeder（8 表 + T04 表） | **已完成并通过验收（批次 1）** |
| 实施 2 | 认证核心（登录 / 刷新 / 会话 / 密码 / RBAC） | 未授权 |
| T05 | 前端认证接入（内存 Access + single-flight Refresh） | 未开始 |
| T06 | 用户 / 角色 / 权限 / 菜单 / 审计界面 | 未开始 |

---

## 8. 已知遗留

| 编号 | 内容 | 处理 |
|---|---|---|
| L1 | 浏览器手工验收 V1–V6 | 后续回归 |
| L2 | 超时 / 取消交互实测 | 后续回归 |
| L3 | 冷启动第二遍验证 | 后续回归 |
| L4 | `client.ts` 体积超预算 | 技术债 |
| L5 | 后端自动化测试未入库 | 实施阶段补齐 |

---

## 9. 约定

- 所有 API 走统一 envelope：`{code, message, data, request_id}`；`data` 只能是对象或 `null`。
- 请求 ID 在请求头、响应头、日志三处一致。
- 业务错误码与 HTTP 状态分离，不向客户端泄露内部异常。
- 前端统一处理超时、取消、网络错误与响应格式错误。
- 日志写入失败不得破坏正常业务响应。

---

## 10. 提交与推送规范（强制）

**任何修改与新增都必须提交并推送到两个远端**，不允许只留在本地。

| 项 | 规则 |
|---|---|
| 远端 | `gitee`（master）+ `github`（main）**双推**，缺一不可 |
| 分支同步 | `master` 推送后，`review/t04-rc6` 一并快进到同一提交 |
| 提交粒度 | 一个批次 / 一个完整改动一个提交，附带可复核说明 |
| 提交信息 | `type(scope): summary`，type 用 `docs` / `feat` / `fix` / `chore` / `test` |
| 证据 | 实施类批次必须附可复现证据（命令输出、schema dump、测试结果） |
| 提交前 | 工作区必须干净，`git status` 无未跟踪的临时文件 |
| 禁止 | 提交 `.env`、`vendor/`、`node_modules/`、`runtime/`、明文密钥 |

**双推命令**

```powershell
git push gitee master
git push github master:main
git push gitee master:review/t04-rc6
git push github master:review/t04-rc6
```


# S3-a 菜单管理前端

| 项 | 值 |
|---|---|
| 日期 | 2026-12-13 |
| 基线 | `b737429` |
| 范围 | 菜单管理前端页面、API 封装、测试、E2E |
| 状态 | 实施完成，待审查 |

## 1. API 封装

`frontend/src/shared/api/menus.ts`，全部经 `authorizedClient`：

| 方法 | 路径 |
|---|---|
| GET | `/system/menus` |
| GET | `/system/menus/:id` |
| GET | `/system/menu-options` |
| POST | `/system/menus` |
| PUT | `/system/menus/:id` |
| PUT | `/system/menus/:id/status` |
| DELETE | `/system/menus/:id` |

ID 全部字符串；`menu-options` 独立 `components` / `permission_codes` 类型；列表取 `data.list`。

## 2. 页面

`SystemMenusPage.tsx` 替换占位页：

- 树形表格：名称/类型/路径/组件/排序/状态/显示/操作；展开收起、层级缩进；
- 搜索（名称/路径）、类型筛选、状态筛选、刷新；
- 新建目录/菜单（右侧抽屉）；
- 编辑（type/path/component 只读，运营字段可改）；
- 启停确认、删除确认；
- 409（子节点/角色绑定/受保护菜单）、422、403、503 错误显示；
- 加载、空、失败状态区分。

表单规则：根仅目录、menu 必须挂目录、目录无组件/无权限码、组件与路径匹配、父候选限制（父目录必须来自有效目录候选，深度≤2，编辑排除自身及后代）、排序/路径/图标校验。

筛选语义：

- 类型/状态对每个节点独立判断，父节点命中不保留不符合条件的子节点；
- 关键词命中父节点时保留其完整子树（子树仍受类型/状态约束）；
- 子节点命中时保留父链作为上下文，父链不视为筛选命中；
- 多条件时节点必须同时满足关键词与类型/状态。

## 3. 权限矩阵

| 操作 | 权限 | 组件 |
|---|---|---|
| 页面 | `sys.menu.read` | 路由守卫 |
| 新建 | `sys.menu.create` | `<Can>` |
| 编辑/启停 | `sys.menu.update` | `<Can>` |
| 删除 | `sys.menu.delete` | `<Can>` |

后端仍为最终授权。

## 4. 测试

```
前端 Vitest: 21 files / 135 tests passed（其中菜单 13 tests）
TypeScript:  exit 0
ESLint:      0 errors / 0 warnings
Build:       ✓ built
```

菜单测试覆盖：筛选（目录/状态/关键词父命中/多条件）、父目录候选与非法父节点、表单规则、API 契约、三层树展平。

Chromium E2E（真实后端 + ms_test）：

```
menus.spec.ts: 2 passed
1. 树形展示；新建根目录/子目录；编辑名称；停用；有子节点删除 409；
   删除子目录后删除父目录成功
2. 受保护系统菜单删除 409，不误报成功
```

E2E fixture：`e2e_menus` 用户 + `sys.menu.*` 角色；创建目录使用 `/e2e-*` 路径并在 seed cleanup 中清理。

## 5. 已知限制

- 后端组件白名单只有 4 个固定路径（`/system/*`）且均受保护，**无法在真实 E2E 中成功新建一个菜单页面**；新建菜单的字段规则、组件/路径匹配由 Vitest 覆盖，E2E 覆盖目录创建、编辑、启停、删除及 409。
- 未做拖拽排序、批量操作、插件菜单。
- 未修改后端 API/权限/数据库。

## 6. 边界

本切片只做 S3-a；未启动 S3-b（审计）与 S3-c（Session）。

# 前端 UI/UX 设计说明与实施记录

## 账号、角色与菜单维护

登录后可直接工作。悬停右上角头像或用户名打开账号面板，可主动改密或退出登录。触屏支持点按打开，键盘支持 Enter 打开、Esc 关闭。列表在原表格区域显示加载图标，桌面表格高度跟随可用空间，窄屏可在表内滚动。

- [账号面板及角色管理](evidence/ui/2026-12-16/account-panel.png)
- [角色删除确认](evidence/ui/2026-12-16/delete-role.png)
- [新增导航项及类型选择](evidence/ui/2026-12-16/navigation-type.png)

## 2026-12-16 工作区调整

顶栏与侧栏品牌区齐顶，侧栏占满左列，折叠后右列自动扩展。窄屏下侧栏按需打开。视口高度变化时顶栏保持可见，内容区独立滚动。手机端按记录排列列表字段，按模块排列操作权限。

角色授权在右侧一次保存。勾选查看权限会联动可用的菜单入口，特殊展示可展开“自定义菜单”。[授权规则及接口说明](base-review.md)记录了联动条件、历史绑定和权限边界。

以下截图取自隔离测试环境，展示选中查看权限后、保存前的界面。

- [桌面端 1440 × 900](evidence/ui/2026-12-16/roles-desktop.png)
- [移动端 390 × 844](evidence/ui/2026-12-16/roles-mobile.png)

## V1.0 历史实施记录

| 项 | 值 |
|---|---|
| 功能基线 | V1.0.0，`40b99ef` |
| UI 实施提交 | `14f2cbf` |
| 紧凑页头提交 | `5944f6b` |
| 表格模板提交 | `8dc24cc` |
| 表单弹窗提交 | `d2d771d` |
| 原型对齐提交 | `c5161b2` |
| 全量弹窗/原型样式 | `ff17ead` |
| 权限与角色合并 | `f14717d` |
| 原型权限矩阵 | `b885917` |
| 改版范围 | 仅前端视觉、布局、交互与设计系统；不改 API/认证/权限/业务规则 |
| 验收尺寸 | 1440×900；1366×768；1024×768 |
| 系统入口对齐 | `5d4c669` |
| 证据 | `docs/evidence/ui/before/`、`docs/evidence/ui/after/` |

## 1. 设计方向

明亮、现代、专业的企业管理后台。以蓝、灰、白为主色，使用留白、细边框和轻阴影建立层级；整体结构对齐 SaaS 原型：深蓝品牌侧栏 + 白色顶栏 + 浅灰内容区，不使用夸张装饰图表或高饱和状态色。

侧栏为 `#0D1424 → #0A1020` 深色渐变，品牌区、导航图标与蓝色高亮共同构成产品识别；内容区保持浅色、密集但清晰的管理界面。

## 2. 设计变量

| 项目 | 值 |
|---|---|
| 页面背景 | `#F4F6FB` |
| 内容表面 | `#FFFFFF` |
| 品牌主色 | `#2F6BFF` |
| 主色浅背景 | `#EAF1FF` |
| 主要文字 | `#101828` |
| 次要文字 | `#5B6478` |
| 边框 | `#EAEEF5` |
| 成功 / 警告 / 危险 | `#12B76A` / `#F79009` / `#F04438` |
| 侧栏 | `#0D1424 → #0A1020` 渐变 |
| 卡片圆角 | 12px |
| 弹窗圆角 | 14px |
| 输入框 / 按钮圆角 | 8px |

全部变量集中在 `src/styles/global.css` 的 `:root`，页面不直接硬编码主色。

## 3. 布局骨架

- 顶栏：64px 白色，面包屑、账户与退出；
- 侧栏：深色品牌区 + 展开 248px、折叠 72px，支持目录展开/收起；品牌位于侧栏顶部；
- 侧栏导航使用蓝色渐变高亮当前项，分组标题、图标与深色背景形成层级；
- 折叠状态写入 `localStorage`，保留图标和可访问名称；
- 主内容独立滚动，左右内边距 24px，最大内容宽度 1560px；
- ≤1024px 时侧栏变为滑出式导航，顶栏提供菜单按钮；
- 紧凑型页头：整体高度 64–76px，标题 20px/600 与描述 13px 横向排列，主操作置右；无描述不占位；
- 页面标题与筛选区间距 16px，避免挤压表格和业务内容。

## 4. 设计系统与共享组件

- `PageHeader`：紧凑标题 + 同行描述 + 右侧操作，不再堆叠模块名/标题/说明；
- `StatusBadge`：success / danger / warning / info / neutral 五种语义，文字始终保留；
- 统一按钮：`.btn`、`.btn-primary`、`.btn-danger`、`.btn-link`；
- 统一表单：`.form-field`、筛选区 `.filter-field`、40px 输入框；
- 统一数据区：`.table-card`、`.table-scroll`、`.data-table`、`.pager`；
- 统一反馈：`.form-success`、`.form-error`、`.empty-panel`、`.state-loading`、骨架屏；
- 统一浮层：`.dialog`、遮罩、关闭与 focus 行为；
- 图标统一使用 `lucide-react`，不引入完整 UI 框架。

## 5. 页面改版

### 工作台

- 移除超时测试、取消测试等工程调试按钮；
- 保留真实 `/api/health` 的 MySQL、Redis 状态与延迟；
- 增加用户、角色、菜单、审计、Session 的真实权限过滤入口；
- 增加系统信息和安全提示，不展示虚构业务指标。

### 登录 / 强制改密

- 左右分栏：品牌展示区 + 表单区；
- 保留原有 label、input name、登录/改密/Refresh/CSRF 行为；
- 错误、成功与提交中状态统一样式；
- ≤1024px 隐藏品牌侧栏，只保留表单。

### 用户 / 权限与角色 / 菜单

- 独立 PageHeader、筛选卡片、表格卡片；
- 状态使用带文字的 StatusBadge；
- 菜单树保留目录/菜单图标、层级缩进、展开收起；
- 删除、启停、分配角色等原有按钮与权限不变；
- 行为与 E2E 选择器保持兼容。

### 权限与角色（合并页）

- 对齐原型采用左右主从布局：左侧角色列表（角色名 + 简述/编码），右侧角色工作区；
- 左侧保留搜索、状态筛选和分页，点击角色即加载右侧权限与菜单绑定；
- 右侧顶部为角色名，右上为“全选 / 清空 / 保存权限”；
- 权限使用原型矩阵：行按模块/资源分组，列固定为“查看 / 新建 / 编辑 / 删除 / 其他”；
- 权限搜索与“显示已废弃”保留；
- 有 `sys.role.bind_permission` 时可勾选并保存；只有 `sys.permission.read` 时展示只读矩阵；
- 角色编辑、启停、关闭保留为角色标题下方轻量操作；
- 菜单绑定保留在权限矩阵下方；
- 原独立“权限清单”页与菜单入口已合并，旧 `/system/permissions` 地址重定向到 `/system/roles`；
- 角色列表导航标题统一为“权限与角色”。

### 审计日志

- 独立筛选卡片，时间范围/事件/操作者/Request ID；
- 结果使用状态标签，meta 可展开；
- 表格容器内横向滚动，不撑宽页面。

### Session 管理

- 主表收敛为用户、Session ID、设备、IP、最近刷新、状态、终止原因、操作；
- User-Agent、创建时间、绝对过期等移入详情对话框；
- 保留强制下线权限、二次确认、撤销原因展示与 Session 幂等行为。

### 表格模板规范

- 三段式：紧凑页头 → 筛选区 → 数据表格；
- 筛选字段超过 4 个时折叠，默认显示 3 个高频条件；审计日志已接入“展开/收起筛选”；
- 操作列使用 `position: sticky; right: 0`，横向滚动时保持可见；
- 状态标签统一为彩色圆点 + 文字，不单靠颜色表达；
- 用户表支持勾选后浮现批量操作条，未选中时完全隐藏；批量启用/停用复用现有单条 API；
- 空状态使用轻量插画、说明与“去新建”引导；
- 分页保持服务端结果，页面刷新与权限过滤行为不变。

### 弹窗表单规范

- 新增、编辑、分配角色等表单统一使用居中 `dialog`，不再使用抽屉；
- 表单弹窗宽度 560px，角色分配 620px，最大高度 88vh，内部滚动；
- 标题、字段、错误提示、保存/取消操作统一结构；
- 用户详情、Session 详情、角色详情也统一使用 `dialog`，不再使用抽屉；
- 表单和详情共用同一套遮罩、圆角、标题、滚动与关闭行为；
- 遮罩层支持点击关闭、保存中禁止误关闭，按钮与字段保留键盘与焦点样式。

## 6. 响应式

| 宽度 | 行为 |
|---|---|
| 1440×900 | 完整侧栏、双列工作台、完整筛选与表格 |
| 1366×768 | 侧栏保留、内容自适应、表格容器滚动 |
| 1024×768 | 侧栏收为滑出式导航、通过顶栏菜单打开；表单与筛选单列 |
| ≤760px | 顶栏精简、页面标题/操作纵向、表格横向滚动 |

## 7. 截图证据

改版前：

- `docs/evidence/ui/before/login.png`
- `docs/evidence/ui/before/dashboard.png`
- `docs/evidence/ui/before/users.png`
- `docs/evidence/ui/before/roles.png`
- `docs/evidence/ui/before/menus.png`
- `docs/evidence/ui/before/permissions.png`
- `docs/evidence/ui/before/audit.png`
- `docs/evidence/ui/before/sessions.png`

改版后：

- `docs/evidence/ui/after/login.png`
- `docs/evidence/ui/after/dashboard.png`
- `docs/evidence/ui/after/users.png`
- `docs/evidence/ui/after/roles.png`
- `docs/evidence/ui/after/menus.png`
- `docs/evidence/ui/after/audit.png`
- `docs/evidence/ui/after/sessions.png`
- `docs/evidence/ui/after/role-detail.png`
- `docs/evidence/ui/after/users-1366.png`
- `docs/evidence/ui/after/users-1024.png`
- `docs/evidence/ui/after/users-bulk.png`
- `docs/evidence/ui/after/users-empty.png`
- `docs/evidence/ui/after/users-dialog.png`
- `docs/evidence/ui/after/roles-dialog.png`
- `docs/evidence/ui/after/menus-dialog.png`

## 8. 回归结果

| 项 | 结果 |
|---|---|
| Vitest | 25 files / 157 tests 通过 |
| TypeScript | 通过 |
| ESLint | 0 errors / 0 warnings |
| Build | 通过 |
| Playwright 完整套件 | **38 / 38 通过** |

认证、Refresh、CSRF、RBAC、菜单过滤、审计、Session 撤销与所有原有 API 契约未修改。

## 9. 边界

本轮仅前端 UI/UX 改版，不新增业务模块、不修改后端、数据库、Migration、权限声明或 API。V1.0.0 功能冻结边界保持不变。

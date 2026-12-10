# 批次 1 验收报告 · 数据库实施

| 项 | 值 |
|---|---|
| 批次 | 批次 1（数据库实施） |
| 状态 | **通过（2 项未实测已标注）** |
| 执行日期 | 2026-12-10 |
| 库 | `management_system`（MySQL 8.0.12） |
| 依据 | T03 v0.6、T04 v1.0（§7.5.1 DDL） |

## 一、交付物

| 类别 | 内容 |
|---|---|
| 依赖 | `topthink/think-migration` v3.1.0（`^3.1`），`composer.json` / `composer.lock` 已更新 |
| 迁移 | 11 个，`backend/database/migrations/` |
| 种子 | 7 个，`backend/database/seeds/` + `seed_support.php` |
| 校验 | `backend/database/verify/schema_check.php`（只读） |
| 文档 | `backend/database/README.md` |
| 证据 | `docs/evidence/batch1/`（8 个文件） |

## 二、25 项验收结果

| # | 检查 | 结果 | 证据 |
|---|---|---|---|
| V1 | 11 张业务表 | ✅ | verify-run1.txt |
| V2 | 字段名/数量（总 97） | ✅ | schema.sql |
| V3 | 主键 | ✅ | verify-run1.txt |
| V4 | 唯一键 7 个 | ✅ | 同上 |
| V5 | 普通索引 | ✅ | 同上 |
| V6 | `super_uniq` STORED 生成列 | ✅ | schema.sql |
| V7 | `ascii/ascii_bin` 列（7 列） | ✅ | schema.sql |
| V8 | 无外键 | ✅ | verify-run1.txt |
| V9 | 列注释 | ✅\* | 见“设计遗留 D-1” |
| V10 | 首次 `migrate:run` 11 个全 up | ✅ | migrate-status.txt |
| V11 | 重复 `migrate:run` 无变更 | ✅ | 输出 `All Done 0.0242s` |
| V12 | 全回滚（`-t 0`） | ✅ | rollback-test.txt（回滚后表数=1） |
| V13 | 回滚后重建 + 结构一致 | ✅ | rollback-test.txt（64 项通过） |
| V14 | 首次种子计数：角色2/权限21/菜单5/绑定19+5/管理员1/状态1 | ✅ | seed-run1.txt |
| V15 | 二次种子行数不变、无重复 | ✅ | seed-run2.txt |
| V16 | 运营数据不被覆盖（ops.status、menu.sort） | ✅ | 实测改写后重跑仍为 0/99 |
| V17 | 已存在 admin 不被重置（哈希前后一致） | ✅ | counts 比对 |
| V18 | 缺绑定报错、不自动补 | ✅ | `RuntimeException` 退出码 1 |
| V19 | 密码不打印、不入日志、无默认值 | ✅ | seed 日志无密码/哈希 |
| V20 | 事务失败整体回滚（1062） | ✅ | probe：before=0 after=0 probe_rows=0 |
| V21 | 迁移中途失败可恢复、status 一致 | ⚠️ 部分 | 未做人为中断注入；已用全回滚+重建验证 status 与实际表一致 |
| V22 | 回滚删表丢数据 | ⚠️ 未实测 | 风险已写入 README；未在含数据表上执行破坏性回滚 |
| V23 | 证据目录完整 | ✅ | 8 个文件 |
| V24 | 单次提交 | ✅ | 本报告随提交 |
| V25 | `database/README.md` | ✅ | 命令/顺序/回滚风险 |

\* V9 口径：仅对设计规定了 `COMMENT` 的表强制。T04 的 `auth_runtime_state`、`auth_pending_op` 在冻结 DDL 中**未给多数列写注释**，迁移忠实复现，属设计遗留而非实现缺陷。

## 三、设计遗留（不修改冻结设计，仅记录）

| 编号 | 问题 | 影响 | 建议 |
|---|---|---|---|
| D-1 | T04 §7.5.1 的 `auth_runtime_state.updated_at` 与 `auth_pending_op` 13 个列未定义 `COMMENT` | 数据字典不完整 | 纳入 V1.1 文档修订，不改表结构 |
| D-2 | `migrate:rollback` 默认只退一步 | 误用会留下半套表 | 已写入 README：全回滚必须 `-t 0` |
| D-3 | `seed:run` 无参数时按文件名顺序执行，admin 会先跑而失败 | 误用会中断 | 已写入 README：固定按 `-s` 顺序执行 |

## 四、安全问题（P0，超出本批次授权，需单独决策）

`composer audit` 报告 `predis/predis v2.4.1` 命中 2 条公告，其中 1 条 **critical**：

| 公告 | 严重度 | 影响版本 | 标题 |
|---|---|---|---|
| PKSA-f9j7-4qg7-xnh7 | **critical** | ≤3.6.0 | 集群/复制连接下 `\r\n` 缓冲重解析导致命令注入 |
| PKSA-b567-hr8h-6y87 | medium | ≤3.7.0 | MONITOR 解析正则导致 CPU 耗尽 |

- 当前锁定 `v2.4.1`，**两条均受影响**；修复版为 `>=3.7.1`（可用 3.8.0）。
- 该依赖为 T01 既有引入，**不属于批次 1 授权范围**，本次未升级。
- 建议：批次 2 之前单独批准一次依赖升级（`predis/predis:^3.7.1`），并回归 Redis 健康检查。
- 证据：`docs/evidence/batch1/s1-composer-audit.txt`。

## 五、结论

- 11 张表、97 字段、7 个唯一键、全部索引与生成列与冻结设计一致。
- 迁移可重复执行、可全回滚、可重建；种子幂等且不覆盖运营数据。
- **批次 1 通过**（V21/V22 标注为未实测，不作为通过项）。
- 未授权事项未触碰：无认证业务代码、无前端修改、未升级 predis、未动 gitee/develop。

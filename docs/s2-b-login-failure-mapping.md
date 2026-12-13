# S2-b 登录成功事务异常映射

| 项 | 值 |
|---|---|
| 日期 | 2026-12-13 |
| 基线 | `841a6b0` |
| 范围 | `LoginService` 登录成功事务异常分类 |
| 状态 | 实施完成，待验收 |

## 1. 根因

`LoginService::login()` 在登录成功事务中使用：

```php
catch (\Throwable $e) {
    Db::rollback();
    throw new ApiException(Errors::INVALID_CREDENTIALS, '登录失败', 401, null, $e);
}
```

数据库、Session 创建、JWT 签发、`login_success` 审计失败等依赖故障被映射为 401，前端误判为密码错误。

## 2. 修改

| 场景 | 修改前 | 修改后 |
|---|---|---|
| 用户名/密码错误 | 401 | 401（不变） |
| 锁内复核发现用户被禁用 | 401 | 401（不变） |
| 限流 | 429 | 429（不变） |
| 其他 `ApiException` | 原状态 | 原状态（不变） |
| 事务内 `Throwable`（DB/Session/JWT/审计/提交） | 401 | **503 `COMMON_DEPENDENCY_UNAVAILABLE`** |

实现要点：

- `Db::startTrans()` 纳入 `try`；
- `catch (ApiException)` → 安全回滚 → 原样抛出；
- `catch (Throwable)` → 安全回滚 → 503，原始异常作为 previous 保留；
- `safeRollback()` 吞掉回滚阶段异常，不覆盖原始错误；
- 成功路径顺序不变：锁用户 → 处理超时 Session → 会话上限 → 建 Session → 签发 → `last_login_at` → `login_success` 审计 → 提交。

## 3. 事务回滚验证

`LoginFailureMappingTest`：**5 tests / 27 assertions**

| 用例 | 断言 |
|---|---|
| A `login_success` 审计失败 | 503 + `COMMON_DEPENDENCY_UNAVAILABLE`；无新 Session；`last_login_at` 不变；无 `login_success`；**不补写 `login_failure`** |
| B Session 创建失败（触发器） | 503；无新 Session；`last_login_at` 不变 |
| C 错误密码 | 401 + `login_failure` 计数 +1 |
| D 限流 | 连续 5 次错误密码后第 6 次 429 `AUTH_LOGIN_LOCKED` |
| E 正常登录 | Token/Refresh/CSRF 返回；Session +1；`login_success` +1；`last_login_at` 更新 |

故障触发器均在 `finally` 清理。

## 4. 回归

```
LoginFailureMappingTest: OK (5 tests, 27 assertions)
SessionTimeoutTest:       OK (13 tests, 58 assertions)
后端全量:                 OK (189 tests, 825 assertions)   （ms_test）
HTTP Smoke:               ALL PASS（失败 0，修复后重跑）
```

## 5. 边界

- 未修改限流、认证错误语义、RefreshService/SessionService、JWT、RBAC、前端、Migration；
- 未处理 S2-c、S2-d；
- 登录失败（凭据错误）仍写 detached `login_failure`，成功事务失败不写。

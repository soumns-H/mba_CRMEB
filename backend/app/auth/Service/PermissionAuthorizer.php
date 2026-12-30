<?php

namespace app\auth\Service;

use app\auth\Support\Errors;
use app\support\ApiException;
use app\support\ErrorCode;
use think\facade\Db;

/**
 * 权限码校验与授权审计（T04 §5.3）。
 *
 * - 权限码必须存在且未废弃；否则即使超管也拒绝
 * - 超管放行前写 super_access（同事务，失败 503，不放行）
 * - 普通用户不足时写 permission_denied（B 类，失败不影响 403）
 */
final class PermissionAuthorizer
{
    public function __construct(
        private PermissionResolver $resolver,
        private AuditWriter $audit
    ) {
    }

    /** @param string|list<string> $code 复合操作必须同时具备全部权限。 */
    public function assertAllowed(
        int $userId,
        string|array $code,
        string $requestId,
        string $ip,
        string $ua,
        string $method,
        string $path
    ): void {
        $required = array_unique((array) $code);
        if ($required === []) {
            throw new ApiException(Errors::FORBIDDEN, '无权限', 403);
        }
        $active = Db::name('sys_permission')->whereIn('code', $required)->where('is_deprecated', 0)->column('code');
        if (array_diff($required, $active) !== []) {
            throw new ApiException(Errors::FORBIDDEN, '无权限', 403);
        }

        if ($this->resolver->isSuper($userId)) {
            Db::startTrans();
            try {
                foreach ($required as $permission) {
                    $this->audit->write($this->row($userId, $permission, 'super_access', 'success', $requestId, $ip, $ua, $method, $path));
                }
                Db::commit();
            } catch (\Throwable $e) {
                try {
                    Db::rollback();
                } catch (\Throwable $ignored) {
                }
                throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '授权审计失败', 503, null, $e);
            }
            return;
        }

        $missing = array_diff($required, $this->resolver->permissionsFor($userId));
        if ($missing === []) {
            return;
        }

        try {
            $this->audit->writeDetached($this->row($userId, reset($missing), 'permission_denied', 'failure', $requestId, $ip, $ua, $method, $path));
        } catch (\Throwable $ignored) {
            // B 类审计失败不得改变授权结果
        }

        throw new ApiException(Errors::FORBIDDEN, '无权限', 403);
    }

    private function row(
        int $userId,
        string $code,
        string $event,
        string $result,
        string $requestId,
        string $ip,
        string $ua,
        string $method,
        string $path
    ): array {
        return [
            'event_type'    => $event,
            'actor_user_id' => $userId,
            'target_type'   => 'api_resource',
            'target_id'     => $code,
            'result'        => $result,
            'request_id'    => $requestId,
            'ip'            => $ip,
            'user_agent'    => substr($ua, 0, 255),
            'meta'          => json_encode([
                'permission_code' => $code,
                'route'           => $path,
                'method'          => $method,
            ], JSON_UNESCAPED_UNICODE),
        ];
    }
}

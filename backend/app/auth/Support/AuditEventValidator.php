<?php

namespace app\auth\Support;

use app\support\ApiException;
use app\support\ErrorCode;

/**
 * 审计事件与 meta 白名单校验（T04 §7.2/§7.3 + T06 补充）。
 * 事件字典以 T04 为准；T06 新增角色事件（role_created / role_updated）与用户事件（user_created / user_updated / user_role_changed / user_enabled）。
 */
final class AuditEventValidator
{
    /** 事件 → 允许的 meta 键 */
    private const ALLOWED = [
        'login_success'            => [],
        'login_failure'            => ['reason'],
        'login_locked'             => ['reason'],
        'refresh_success'          => [],
        'refresh_replay'           => ['reason'],
        'session_revoked'          => ['reason', 'from_reason', 'session_id', 'anomaly'],
        'session_timeout'          => ['reason'],
        'session_evicted'          => ['reason'],
        'user_disabled'            => ['reason'],
        'password_changed'         => [],
        'password_reset_by_admin'  => [],
        'role_status_changed'      => ['from_status', 'to_status'],
        'role_permission_changed'  => ['permission_count'],
        'role_menu_changed'        => ['menu_count'],
        'role_created'             => [],
        'role_updated'             => ['changed_fields'],
        'menu_created'             => [],
        'menu_updated'             => ['changed_fields'],
        'menu_status_changed'      => ['from_status', 'to_status'],
        'menu_deleted'             => [],
        'role_deleted'             => [],
        'user_deleted'             => [],
        'points_order_verified' => [],
        'product_created' => [],
        'product_updated' => [],
        'product_published' => [],
        'product_unpublished' => [],
        'product_deleted' => [],
        'coupon_created'           => [],
        'coupon_updated'           => [],
        'coupon_deleted'           => [],
        'coupon_issued'            => [],
        'coupon_redeemed'          => [],
        'coupon_redeem_reversed'   => [],
        'member_levels_updated'    => [],
        'member_points_adjusted'   => [],
        'member_points_reversed'   => [],
        'member_created'           => [],
        'member_updated'           => ['changed_fields'],
        'member_deleted'           => [],
        'user_created'             => [],
        'user_updated'             => ['changed_fields'],
        'user_role_changed'        => ['role_count'],
        'user_enabled'             => [],
        'super_access'             => ['permission_code', 'route', 'method'],
        'permission_denied'        => ['permission_code', 'route', 'method'],
        'audit_read'               => ['query_from', 'query_to', 'query_event_type', 'page', 'page_size', 'result_count'],
    ];

    /** 事件 → 必需 meta 键 */
    private const REQUIRED = [
        'member_updated'           => ['changed_fields'],
        'role_updated'             => ['changed_fields'],
        'role_status_changed'      => ['from_status', 'to_status'],
        'role_permission_changed'  => ['permission_count'],
        'role_menu_changed'        => ['menu_count'],
        'menu_updated'             => ['changed_fields'],
        'menu_status_changed'      => ['from_status', 'to_status'],
        'user_updated'             => ['changed_fields'],
        'user_role_changed'        => ['role_count'],
        'user_disabled'            => ['reason'],
        'login_failure'            => ['reason'],
    ];

    private const INT_KEYS = ['page', 'page_size', 'result_count', 'from_status', 'to_status', 'permission_count', 'menu_count', 'role_count'];
    private const B_EVENTS = ['login_failure', 'login_locked', 'super_access', 'permission_denied', 'audit_read'];

    /** T04 §7.3：reason 为枚举，不接受自由文本 */
    private const REASON_ENUM = [
        'login_failure'   => ['bad_credentials'],
        'login_locked'    => ['locked'],
        'session_timeout' => ['idle_timeout', 'absolute_timeout'],
        'user_disabled'   => ['admin_disabled'],
        'refresh_replay'  => ['replay_detected', 'prev_slot_reuse'],
        'session_revoked' => ['admin_revoked', 'already_terminated', 'logout', 'user_revoke', 'user_disabled', 'replay_detected', 'max_sessions', 'timeout'],
    ];

    /** changed_fields 按事件分别约束（不是全局共用枚举） */
    private const CHANGED_FIELDS_ENUM = [
        'role_updated' => ['name', 'remark'],
        'user_updated' => ['nickname'],
        'member_updated' => ['nickname', 'mobile', 'openid', 'status', 'remark'],
        'menu_updated' => ['name', 'icon', 'sort', 'visible', 'permission_code', 'parent_id'],
    ];

    /** 合法 auth_session.end_reason */
    private const END_REASON_ENUM = [
        'logout', 'password_changed', 'admin_revoked', 'user_disabled', 'user_deleted', 'replay_detected',
        'concurrency_evicted', 'idle_timeout', 'absolute_timeout', 'logout_all',
    ];

    public static function isClassB(string $eventType): bool
    {
        return in_array($eventType, self::B_EVENTS, true);
    }

    public static function known(string $eventType): bool
    {
        return array_key_exists($eventType, self::ALLOWED);
    }

    /**
     * 校验并返回规范化后的 meta JSON（null 原样返回）。
     * 非法 → ApiException 503（A 类失败语义；B 类由 AuditWriter 降级）。
     */
    public function normalize(string $eventType, ?string $metaJson): ?string
    {
        $allowed = self::ALLOWED[$eventType] ?? null;
        if ($allowed === null) {
            throw $this->reject('未知审计事件：' . $eventType);
        }

        $meta = [];
        if ($metaJson !== null && $metaJson !== '') {
            $decoded = json_decode($metaJson, true);
            if (!is_array($decoded) || array_is_list($decoded)) {
                throw $this->reject('meta 必须是扁平 JSON 对象');
            }
            $meta = $decoded;
        }

        if (count($meta) > 12) {
            throw $this->reject('meta 超过 12 个键');
        }

        foreach ($meta as $key => $value) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                throw $this->reject('meta 键不在事件白名单：' . (string) $key);
            }
            if (in_array($key, self::INT_KEYS, true)) {
                if (!is_int($value) || $value < 0) {
                    throw $this->reject('meta 整数类型非法：' . $key);
                }
                if (in_array($key, ['from_status', 'to_status'], true) && !in_array($value, [0, 1], true)) {
                    throw $this->reject('状态值必须为 0/1');
                }
                continue;
            }
            if (!is_string($value)) {
                throw $this->reject('meta 字符串类型非法：' . $key);
            }
            if ($key === 'reason') {
                $enum = self::REASON_ENUM[$eventType] ?? [];
                if (!in_array($value, $enum, true)) {
                    throw $this->reject('reason 不在事件枚举内：' . $value);
                }
            }
            if ($key === 'from_reason' && !in_array($value, self::END_REASON_ENUM, true)) {
                throw $this->reject('from_reason 不是合法的终止原因：' . $value);
            }
            if ($key === 'changed_fields') {
                $parts = explode(',', $value);
                $enum = self::CHANGED_FIELDS_ENUM[$eventType] ?? [];
                if ($enum === [] || array_diff($parts, $enum) !== []
                    || count($parts) !== count(array_unique($parts))) {
                    throw $this->reject('changed_fields 与事件不符：' . $value);
                }
            }
        }

        foreach (self::REQUIRED[$eventType] ?? [] as $required) {
            if (!array_key_exists($required, $meta)) {
                throw $this->reject('缺少必需 meta 字段：' . $required);
            }
        }

        if ($meta === []) {
            return null;
        }

        $normalized = json_encode($meta, JSON_UNESCAPED_UNICODE);
        if ($normalized === false || strlen($normalized) > 2048) {
            throw $this->reject('meta 超过 2048 字节');
        }

        return $normalized;
    }

    private function reject(string $message): ApiException
    {
        return new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, $message, 503);
    }
}

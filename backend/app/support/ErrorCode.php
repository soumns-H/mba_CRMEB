<?php
declare(strict_types=1);

namespace app\support;

/**
 * 统一错误码：常量 + 默认 HTTP 状态映射。
 *
 * 命名约定（仅约定，无运行时校验代码）：
 *   COMMON_*    基座
 *   AUTH_*      认证（T04 起；T01 只出现在 docs/api-contract.md 预留表格，不定义常量）
 *   SYS_*       系统管理
 *   {MODULE}_*  二开模块
 */
final class ErrorCode
{
    /** 成功 */
    public const OK = 'OK';

    /** 参数校验失败 */
    public const COMMON_VALIDATION_ERROR = 'COMMON_VALIDATION_ERROR';

    /** 路由或资源不存在 */
    public const COMMON_NOT_FOUND = 'COMMON_NOT_FOUND';

    /** 唯一约束/状态冲突 */
    public const COMMON_CONFLICT = 'COMMON_CONFLICT';

    /** 请求方法不允许 */
    public const COMMON_METHOD_NOT_ALLOWED = 'COMMON_METHOD_NOT_ALLOWED';

    /** 其他 HttpException（HTTP 状态由异常自带，不在此写死） */
    public const COMMON_HTTP_ERROR = 'COMMON_HTTP_ERROR';

    /** 依赖不可用（MySQL / Redis） */
    public const COMMON_DEPENDENCY_UNAVAILABLE = 'COMMON_DEPENDENCY_UNAVAILABLE';

    /** 未捕获异常 */
    public const COMMON_INTERNAL_ERROR = 'COMMON_INTERNAL_ERROR';

    /**
     * code => 默认 HTTP 状态。
     * null 语义为「由异常自带的 HTTP 状态决定」，调用方需自行回落。
     *
     * @var array<string,int|null>
     */
    private const HTTP_STATUS = [
        self::OK                            => 200,
        self::COMMON_VALIDATION_ERROR       => 422,
        self::COMMON_NOT_FOUND              => 404,
        self::COMMON_CONFLICT               => 409,
        self::COMMON_METHOD_NOT_ALLOWED     => 405,
        self::COMMON_HTTP_ERROR             => null,
        self::COMMON_DEPENDENCY_UNAVAILABLE => 503,
        self::COMMON_INTERNAL_ERROR         => 500,
    ];

    /**
     * 查默认 HTTP 状态；未登记的 code（如二开 {MODULE}_*）返回 null。
     */
    public static function httpStatus(string $code): ?int
    {
        return self::HTTP_STATUS[$code] ?? null;
    }

    /**
     * code 是否已登记。
     */
    public static function has(string $code): bool
    {
        return array_key_exists($code, self::HTTP_STATUS);
    }

    /**
     * 完整映射表（只读，供文档生成与自检使用）。
     *
     * @return array<string,int|null>
     */
    public static function map(): array
    {
        return self::HTTP_STATUS;
    }
}

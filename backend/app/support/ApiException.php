<?php
declare(strict_types=1);

namespace app\support;

use Throwable;

/**
 * 业务异常：模块表达「业务失败」的推荐方式。
 *
 * HTTP 表达协议、code 表达业务；二者由本异常同时携带，
 * 由 ExceptionHandle 统一转成 envelope（A4 落地）。
 */
class ApiException extends \RuntimeException
{
    /** 业务错误码（见 ErrorCode） */
    private string $errorCode;

    /** 应返回的 HTTP 状态 */
    private int $httpStatus;

    /** 附加数据，仅用于业务自解释，不承载内部调试信息 */
    private ?array $details;

    /**
     * @param string      $errorCode  业务错误码（必填，调用方必须显式声明"这是什么错"）
     * @param string      $message    面向用户的中文文案（必填，可直接展示）
     * @param int|null    $httpStatus 显式 HTTP 状态；缺省时按 ErrorCode 映射推导，未登记则 400
     * @param array|null  $details    附加数据，仅业务自解释，不承载内部调试信息
     */
    public function __construct(
        string $errorCode,
        string $message,
        ?int $httpStatus = null,
        ?array $details = null,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);

        $this->errorCode = $errorCode;
        // 未显式指定时：先查 ErrorCode 映射；映射为 null（如 COMMON_HTTP_ERROR）
        // 或 code 未登记时，回落到 400（业务失败的默认语义）。
        $this->httpStatus = $httpStatus ?? ErrorCode::httpStatus($errorCode) ?? 400;
        $this->details    = $details;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getDetails(): ?array
    {
        return $this->details;
    }
}

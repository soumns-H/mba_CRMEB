<?php
namespace app;

// 应用请求对象类
class Request extends \think\Request
{
    /**
     * 本次请求的唯一标识，由 RequestTrace 中间件写入。
     *
     * 声明在此（而非 A3 中间件落地时临时兜底）：
     * ApiResponse 直接读取本属性，避免 property_exists() 之类的过渡代码。
     */
    public string $requestId = '';

    /** 多应用中间件会移除应用前缀。保留原始路径用于鉴权、异常响应与日志。 */
    public ?string $entryPath = null;

    /**
     * 请求进入时刻（秒，microtime(true)），用于计算访问日志的 duration_ms。
     */
    public float $startedAt = 0.0;
}

<?php

namespace app\auth\Controller;

use app\auth\Service\RefreshService;
use app\auth\Support\CookieJar;
use app\auth\Support\Csrf;
use app\auth\Support\Errors;
use app\auth\Support\Origin;
use app\support\ApiException;
use app\support\ApiResponse;
use think\Request;
use think\Response;

final class RefreshController
{
    public function store(Request $request): Response
    {
        $ct = strtolower((string) $request->header('content-type', ''));
        if ($ct !== '' && !str_starts_with($ct, 'application/json')) {
            throw new ApiException(\app\support\ErrorCode::COMMON_HTTP_ERROR, '仅支持 application/json', 415);
        }

        (new Origin())->assert($request);

        $jar = new CookieJar();
        $token = (string) $request->cookie($jar->refreshName(), '');
        if ($token === '') {
            // 无 Refresh Cookie = 未登录，必须在 CSRF 校验前返回 401；
            // 否则首次访问会被误判为“安全校验失败”，前端显示认证服务不可用
            throw new ApiException(Errors::TOKEN_INVALID, '缺少刷新令牌', 401);
        }

        (new Csrf())->assert($request);

        $result = app(RefreshService::class)->refresh(
            $token,
            (string) $request->ip(),
            (string) $request->header('user-agent', ''),
            (string) $request->requestId
        );

        $response = ApiResponse::success([
            'access_token' => $result['tokens']['access_token'],
            'expires_in'   => $result['tokens']['expires_in'],
        ]);

        if (is_string($result['refresh'])) {
            [$n, $v, $o] = $jar->issueRefresh($result['refresh']);
            $response->cookie($n, $v, $o);
        }
        [$cn, $cv, $co] = $jar->issueCsrf((new Csrf())->issue());
        $response->cookie($cn, $cv, $co);

        return $response;
    }
}
<?php

namespace app\auth\Controller;

use app\auth\Service\PasswordService;
use app\auth\Support\CookieJar;
use app\auth\Support\JsonBody;
use app\support\ApiException;
use app\support\ApiResponse;
use app\support\ErrorCode;
use think\Request;
use think\Response;

final class PasswordController
{
    public function change(Request $request): Response
    {
        $body = JsonBody::parse($request);
        $old = $body['old_password'] ?? null;
        $new = $body['new_password'] ?? null;

        if (!is_string($old) || strlen($old) < 1 || strlen($old) > 128) {
            throw new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, 'old_password 非法', 422);
        }
        if (!is_string($new)) {
            throw new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, 'new_password 非法', 422);
        }

        app(PasswordService::class)->change(
            $request->sessionContext->userId,
            $old,
            $new,
            (string) $request->requestId,
            (string) $request->ip(),
            (string) $request->header('user-agent', '')
        );

        $response = ApiResponse::success(null);
        foreach ((new CookieJar())->clearAll() as [$n, $v, $o]) {
            $response->cookie($n, $v, $o);
        }
        return $response;
    }
}
<?php

namespace app\auth\Controller;

use app\auth\Service\SessionService;
use app\auth\Support\CookieJar;
use app\support\ApiResponse;
use think\Request;
use think\Response;

final class LogoutController
{
    public function store(Request $request): Response
    {
        $ctx = $request->sessionContext;
        app(SessionService::class)->revoke($ctx->sid, 'logout');

        $response = ApiResponse::success(null);
        foreach ((new CookieJar())->clearAll() as [$n, $v, $o]) {
            $response->cookie($n, $v, $o);
        }
        return $response;
    }
}
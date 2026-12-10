<?php

namespace app\auth\Controller;

use app\auth\Service\LoginService;
use app\auth\Support\CookieJar;
use app\auth\Support\JsonBody;
use app\support\ApiException;
use app\support\ApiResponse;
use app\support\ErrorCode;
use think\Request;
use think\Response;

final class LoginController
{
    public function store(Request $request): Response
    {
        $body = JsonBody::parse($request);
        $username = $body['username'] ?? null;
        $password = $body['password'] ?? null;

        if (!is_string($username) || preg_match('/^[a-z0-9._-]{3,64}$/', strtolower($username)) !== 1) {
            throw new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, 'username 非法', 422);
        }
        if (!is_string($password) || strlen($password) < 1 || strlen($password) > 128) {
            throw new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, 'password 非法', 422);
        }

        $result = app(LoginService::class)->login(
            $username,
            $password,
            (string) $request->ip(),
            (string) $request->header('user-agent', ''),
            (string) $request->requestId
        );

        $response = ApiResponse::success([
            'access_token' => $result['tokens']['access_token'],
            'expires_in'   => $result['tokens']['expires_in'],
            'user'         => $result['user'],
        ]);

        $jar = new CookieJar();
        [$n, $v, $o] = $jar->issueRefresh($result['refresh']);
        $response->cookie($n, $v, $o);
        [$cn, $cv, $co] = $jar->issueCsrf($result['csrf']);
        $response->cookie($cn, $cv, $co);

        return $response;
    }
}
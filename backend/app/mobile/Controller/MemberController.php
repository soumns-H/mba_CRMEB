<?php
declare(strict_types=1);

namespace app\mobile\Controller;

use app\auth\Support\RateLimiter;
use app\mobile\MobileResponse;
use app\mobile\Service\MemberAuth;
use app\support\ApiException;
use app\system\Service\MemberLevels;
use think\Request;
use think\Response;

final class MemberController
{
    use MemberAccess;

    public function __construct(private MemberAuth $auth)
    {
    }

    public function login(Request $request): Response
    {
        $ip = 'mobile:' . $request->ip();
        $limiter = app(RateLimiter::class);
        if (!$limiter->attempt($ip)) {
            throw new ApiException('LOGIN_LIMIT', '登录尝试过于频繁，请稍后重试', 429);
        }
        $result = $this->auth->login($request->post('code'));
        $limiter->clear($ip);
        return MobileResponse::send($result);
    }

    public function refresh(Request $request): Response
    {
        return MobileResponse::send($this->auth->refresh($request->post('refreshToken')));
    }

    public function levels(Request $request): Response
    {
        $this->auth->memberId($this->access($request));
        return MobileResponse::send(MemberLevels::catalog());
    }

    public function profile(Request $request): Response
    {
        return MobileResponse::send($this->auth->profile($this->access($request)));
    }

    public function update(Request $request): Response
    {
        return MobileResponse::send($this->auth->updateProfile(
            $this->access($request), $request->put('nickname'), $request->put('mobile')
        ));
    }

    public function uploadProfile(Request $request): Response
    {
        try {
            $file = $request->file('avatar');
        } catch (\think\Exception $e) {
            throw new ApiException('AVATAR_INVALID', '头像上传失败，请选择不超过 2 MB 的图片', 422);
        }
        return MobileResponse::send($this->auth->updateWithAvatar(
            $this->access($request), $request->post('nickname'), $file, $request->post('mobile')
        ));
    }

    public function logout(Request $request): Response
    {
        $this->auth->logout($this->access($request));
        return MobileResponse::send(null);
    }
}

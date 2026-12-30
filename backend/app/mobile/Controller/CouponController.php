<?php
declare(strict_types=1);

namespace app\mobile\Controller;

use app\mobile\MobileResponse;
use app\mobile\Service\MemberAuth;
use app\system\Service\CouponService;
use think\Request;
use think\Response;

final class CouponController
{
    use MemberAccess;

    public function __construct(private MemberAuth $auth, private CouponService $coupons)
    {
    }

    private function member(Request $request): int
    {
        return (int) $this->auth->memberId($this->access($request));
    }

    public function offers(Request $request): Response
    {
        return MobileResponse::send($this->coupons->offers($this->member($request), $request->get()));
    }

    public function claim(Request $request): Response
    {
        return MobileResponse::send($this->coupons->claim($this->member($request), $request->post('templateId')));
    }

    public function wallet(Request $request): Response
    {
        return MobileResponse::send($this->coupons->wallet($this->member($request), $request->get()));
    }

    public function show(Request $request): Response
    {
        return MobileResponse::send($this->coupons->owned($this->member($request), $request->get('id')));
    }
}

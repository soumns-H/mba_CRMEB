<?php
declare(strict_types=1);

namespace app\mobile\Controller;

use app\mobile\MobileResponse;
use app\mobile\Service\MemberAuth;
use app\system\Service\PointService;
use app\system\Service\PointsOrderService;
use app\system\Service\PointsProductService;
use think\Request;
use think\Response;

final class PointController
{
    use MemberAccess;

    public function __construct(private MemberAuth $auth, private PointService $points) {}

    private function member(Request $request): string
    {
        return $this->auth->memberId($this->access($request));
    }

    public function account(Request $request): Response
    {
        return MobileResponse::send($this->points->account($this->member($request)));
    }

    public function records(Request $request): Response
    {
        return MobileResponse::send($this->points->records($this->member($request), $request->get()));
    }

    public function goods(Request $request, PointsProductService $products): Response
    {
        return MobileResponse::send($products->catalog($request->get(), $this->member($request)));
    }

    public function createOrder(Request $request, PointsOrderService $orders): Response
    {
        return MobileResponse::send($orders->create(
            $this->member($request), $request->post(), $request->header('x-idempotency-key')
        ));
    }

    public function orders(Request $request, PointsOrderService $orders): Response
    {
        return MobileResponse::send($orders->page($request->get(), $this->member($request)));
    }

    public function order(Request $request, PointsOrderService $orders): Response
    {
        return MobileResponse::send($orders->detail($this->member($request), $request->get('orderNo')));
    }

    public function cancelOrder(Request $request, PointsOrderService $orders): Response
    {
        return MobileResponse::send($orders->cancel($this->member($request), $request->post('orderNo')));
    }

    public function checkIn(Request $request): Response
    {
        return MobileResponse::send($this->points->checkIn($this->member($request)));
    }
}

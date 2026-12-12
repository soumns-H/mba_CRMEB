<?php

namespace app\system\Controller;

use app\system\Service\MenuService;
use app\support\ApiResponse;
use think\Request;
use think\Response;

final class MenuController
{
    public function index(): Response
    {
        return ApiResponse::success(['list' => app(MenuService::class)->tree()]);
    }

    public function show(Request $request, string $id): Response
    {
        return ApiResponse::success(app(MenuService::class)->detail($id));
    }

    public function options(): Response
    {
        return ApiResponse::success(app(MenuService::class)->options());
    }

    public function store(Request $request): Response
    {
        [$actor, $rid, $ip, $ua] = $this->context($request);
        return ApiResponse::success(app(MenuService::class)->create($actor, $rid, $ip, $ua, (array) $request->post()));
    }

    public function update(Request $request, string $id): Response
    {
        [$actor, $rid, $ip, $ua] = $this->context($request);
        return ApiResponse::success(app(MenuService::class)->update($actor, $rid, $ip, $ua, $id, (array) $request->put()));
    }

    public function status(Request $request, string $id): Response
    {
        [$actor, $rid, $ip, $ua] = $this->context($request);
        return ApiResponse::success(app(MenuService::class)->changeStatus($actor, $rid, $ip, $ua, $id, $request->put('status')));
    }

    public function destroy(Request $request, string $id): Response
    {
        [$actor, $rid, $ip, $ua] = $this->context($request);
        app(MenuService::class)->delete($actor, $rid, $ip, $ua, $id);
        return ApiResponse::success(null);
    }

    /** @return array{0:int,1:string,2:string,3:string} */
    private function context(Request $request): array
    {
        $ctx = $request->sessionContext;
        return [(int) $ctx->userId, (string) $request->requestId, (string) $request->ip(), (string) $request->header('user-agent', '')];
    }
}

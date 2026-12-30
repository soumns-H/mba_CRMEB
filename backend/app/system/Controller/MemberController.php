<?php
declare(strict_types=1);

namespace app\system\Controller;

use app\support\ApiResponse;
use app\system\Service\MemberLevels;
use app\system\Service\MemberService;
use think\Request;
use think\Response;

final class MemberController
{
    public function levels(): Response
    {
        return ApiResponse::success(MemberLevels::settings());
    }

    public function saveLevels(Request $request): Response
    {
        return ApiResponse::success(MemberLevels::save($request->sessionContext->userId, $request->put()));
    }

    public function index(Request $request): Response
    {
        return ApiResponse::success(app(MemberService::class)->search($request->get()));
    }

    public function show(string $id): Response
    {
        return ApiResponse::success(app(MemberService::class)->detail($id));
    }

    public function store(Request $request): Response
    {
        return ApiResponse::success(app(MemberService::class)->create($request->sessionContext->userId, $request->post()));
    }

    public function update(Request $request, string $id): Response
    {
        return ApiResponse::success(app(MemberService::class)->update($request->sessionContext->userId, $id, $request->put()));
    }

    public function destroy(Request $request, string $id): Response
    {
        app(MemberService::class)->delete($request->sessionContext->userId, $id);
        return ApiResponse::success(null);
    }
}

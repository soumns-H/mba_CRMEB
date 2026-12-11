<?php

namespace app\auth\Controller;

use app\auth\Repository\SessionRepository;
use app\auth\Service\SessionService;
use app\auth\Support\Errors;
use app\support\ApiException;
use app\support\ApiResponse;
use think\Request;
use think\Response;

final class SessionController
{
    public function index(Request $request): Response
    {
        $ctx = $request->sessionContext;
        $rows = app(SessionRepository::class)->activeForUser($ctx->userId);

        $list = [];
        foreach ($rows as $r) {
            $list[] = [
                'id'                  => (string) $r['id'],
                'login_ip'            => (string) $r['login_ip'],
                'user_agent'          => (string) $r['user_agent'],
                'device_label'        => (string) $r['device_label'],
                'created_at'          => str_replace(' ', 'T', (string) $r['created_at']) . 'Z',
                'last_seen_at'        => str_replace(' ', 'T', (string) $r['last_seen_at']) . 'Z',
                'absolute_expires_at' => str_replace(' ', 'T', (string) $r['absolute_expires_at']) . 'Z',
                'current'             => $r['id'] === $ctx->sid,
            ];
        }

        return ApiResponse::success(['list' => $list]);
    }

    public function destroy(Request $request, string $sid): Response
    {
        $ctx = $request->sessionContext;
        $row = app(SessionRepository::class)->findById($sid);
        if ($row === null) {
            throw new ApiException('COMMON_NOT_FOUND', '会话不存在', 404);
        }
        if ((int) $row['user_id'] !== $ctx->userId) {
            throw new ApiException(Errors::FORBIDDEN, '无权操作该会话', 403);
        }
        app(SessionService::class)->revoke($sid, 'user_revoke');

        return ApiResponse::success(null);
    }

    /** 管理员撤销指定用户的指定会话（sys.session.revoke）。 */
    public function adminDestroy(Request $request, string $uid, string $sid): Response
    {
        $ctx = $request->sessionContext;

        app(\app\auth\Service\SessionRevokeService::class)->adminRevoke(
            $ctx->userId,
            (int) $uid,
            $sid,
            (string) $request->requestId,
            (string) $request->ip(),
            (string) $request->header('user-agent', '')
        );

        return ApiResponse::success(null);
    }
}
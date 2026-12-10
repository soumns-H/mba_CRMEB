<?php

namespace app\auth\Support;

use app\support\ApiException;
use think\Request;

/** Origin 白名单校验。 */
final class Origin
{
    public function assert(Request $request): void
    {
        $origin = trim((string) $request->header('origin', ''));
        if ($origin === '') {
            throw $this->fail();
        }
        $origin = rtrim($origin, '/');
        foreach ((array) config('auth.trusted_origins') as $allowed) {
            if ($allowed !== '' && strcasecmp(rtrim((string) $allowed, '/'), $origin) === 0) {
                return;
            }
        }
        throw $this->fail();
    }

    private function fail(): ApiException
    {
        return new ApiException(Errors::ORIGIN_REJECTED, '来源不被允许', 403);
    }
}
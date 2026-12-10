<?php

namespace app\auth\Support;

use app\support\ApiException;
use think\Request;

/** CSRF：双提交 Cookie，Header 必须与 Cookie 常量时间相等。 */
final class Csrf
{
    public function issue(): string
    {
        return Random::token();
    }

    public function assert(Request $request): void
    {
        $jar = new CookieJar();
        $name = $jar->csrfName();
        $cookie = (string) $request->cookie($name, '');
        $header = (string) $request->header('x-csrf-token', '');

        if ($cookie === '' || $header === '' || strlen($cookie) !== 43 || strlen($header) !== 43) {
            throw $this->fail();
        }
        if ($this->countCookies($request, $name) !== 1) {
            throw $this->fail();
        }
        if (!hash_equals($cookie, $header)) {
            throw $this->fail();
        }
    }

    private function countCookies(Request $request, string $name): int
    {
        $raw = (string) $request->header('cookie', '');
        if ($raw === '') {
            return 0;
        }
        $count = 0;
        foreach (explode(';', $raw) as $part) {
            $pair = trim($part);
            if (str_starts_with($pair, $name . '=')) {
                $count++;
            }
        }
        return $count;
    }

    private function fail(): ApiException
    {
        return new ApiException(Errors::CSRF_FAILED, 'CSRF 校验失败', 403);
    }
}
<?php

namespace app\auth\Support;

/** Cookie 属性与下发/清除（Refresh：HttpOnly；CSRF：可读）。 */
final class CookieJar
{
    public function refreshName(): string
    {
        $profile = (string) config('auth.cookie.profile');
        return config('auth.cookie.names.' . $profile . '.refresh');
    }

    public function csrfName(): string
    {
        $profile = (string) config('auth.cookie.profile');
        return config('auth.cookie.names.' . $profile . '.csrf');
    }

    /** @return array{0:string,1:string,2:array<string,mixed>} */
    public function issueRefresh(string $value): array
    {
        return [$this->refreshName(), $value, $this->options(
            (int) config('auth.refresh_ttl'),
            (string) config('auth.cookie.paths.refresh'),
            true
        )];
    }

    /** @return array{0:string,1:string,2:array<string,mixed>} */
    public function issueCsrf(string $value): array
    {
        return [$this->csrfName(), $value, $this->options(
            (int) config('auth.refresh_ttl'),
            (string) config('auth.cookie.paths.csrf'),
            false
        )];
    }

    /** @return array<int, array{0:string,1:string,2:array<string,mixed>}> */
    public function clearAll(): array
    {
        return [
            [$this->refreshName(), '', $this->options(-3600, (string) config('auth.cookie.paths.refresh'), true)],
            [$this->csrfName(), '', $this->options(-3600, (string) config('auth.cookie.paths.csrf'), false)],
        ];
    }

    private function options(int $ttl, string $path, bool $httpOnly): array
    {
        // ThinkPHP 的 Cookie::set() 语义：expire 是相对秒数（内部 time()+expire），
        // 不是绝对时间戳。传负数表示立即过期（清除）。
        return [
            'expire'   => $ttl,
            'path'     => $path,
            'secure'   => (bool) config('auth.cookie.secure'),
            'httponly' => $httpOnly,
            'samesite' => 'Lax',
        ];
    }
}
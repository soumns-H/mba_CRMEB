<?php

namespace app\auth\Support;

use app\support\ApiException;
use Firebase\JWT\JWT;

/** Access Token 签发（RS256）。 */
final class JwtIssuer
{
    public function __construct(private KeyRegistry $registry, private Clock $clock)
    {
    }

    /** @return array{access_token:string, expires_in:int} */
    public function issue(int $userId, string $sid): array
    {
        $signing = $this->registry->signing();
        if ($signing === null) {
            throw new ApiException(Errors::SIGNING_UNAVAILABLE, '暂无可用签名密钥', 503);
        }

        $now = $this->clock->now();
        $ttl = (int) config('jwt.ttl');
        $payload = [
            'iss'       => (string) config('jwt.issuer'),
            'aud'       => (string) config('jwt.audience'),
            'sub'       => (string) $userId,
            'sid'       => $sid,
            'token_use' => 'access',
            'iat'       => $now,
            'nbf'       => $now - 30,
            'exp'       => $now + $ttl,
            'jti'       => Random::jti(),
        ];

        $token = JWT::encode($payload, $signing['private'], 'RS256', $signing['kid'], ['typ' => 'brandos-access+jwt']);
        return ['access_token' => $token, 'expires_in' => $ttl];
    }
}
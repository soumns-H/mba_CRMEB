<?php

namespace app\auth\Support;

use app\support\ApiException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/** Access Token 严格验证。 */
final class JwtVerifier
{
    private const ALG = 'RS256';
    private const TYP = 'brandos-access+jwt';

    public function __construct(private KeyRegistry $registry, private Clock $clock)
    {
    }

    /** @return array<string, mixed> */
    public function verify(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw $this->invalid();
        }

        [$h64, $p64] = $parts;
        $headerJson = $this->b64($h64);
        $payloadJson = $this->b64($p64);
        StrictJson::assertObject($headerJson);
        StrictJson::assertObject($payloadJson);

        $header = json_decode($headerJson, true);
        if (!is_array($header)) {
            throw $this->invalid();
        }
        if (($header['alg'] ?? '') !== self::ALG || ($header['typ'] ?? '') !== self::TYP) {
            throw $this->invalid();
        }
        foreach (['jku', 'x5u', 'x5c', 'crit'] as $forbidden) {
            if (array_key_exists($forbidden, $header)) {
                throw $this->invalid();
            }
        }
        $kid = $header['kid'] ?? '';
        if (!is_string($kid) || $kid === '') {
            throw $this->invalid();
        }

        $pem = $this->registry->publicKey($kid);
        if ($pem === null) {
            throw $this->invalid();
        }

        JWT::$leeway = (int) config('jwt.leeway');
        try {
            $claims = (array) JWT::decode($token, new Key($pem, self::ALG));
        } catch (ExpiredException $e) {
            throw new ApiException(Errors::TOKEN_EXPIRED, 'Token 已过期', 401);
        } catch (\Throwable $e) {
            throw $this->invalid();
        }

        $this->assertClaims($claims);
        return $claims;
    }

    /** @param array<string, mixed> $c */
    private function assertClaims(array $c): void
    {
        if (($c['iss'] ?? '') !== (string) config('jwt.issuer')) {
            throw $this->invalid();
        }
        if (($c['aud'] ?? '') !== (string) config('jwt.audience')) {
            throw $this->invalid();
        }
        if (($c['token_use'] ?? '') !== 'access') {
            throw $this->invalid();
        }

        $sub = $c['sub'] ?? '';
        if (!is_string($sub) || preg_match('/^[1-9][0-9]{0,19}$/', $sub) !== 1) {
            throw $this->invalid();
        }
        $sid = $c['sid'] ?? '';
        if (!is_string($sid) || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $sid) !== 1) {
            throw $this->invalid();
        }

        $now = $this->clock->now();
        $leeway = (int) config('jwt.leeway');
        foreach (['iat', 'nbf', 'exp'] as $name) {
            if (!isset($c[$name]) || !is_int($c[$name])) {
                throw $this->invalid();
            }
        }
        if ($c['iat'] > $now + $leeway) {
            throw $this->invalid();
        }
        if ($c['exp'] - $c['iat'] > (int) config('jwt.ttl') + $leeway) {
            throw $this->invalid();
        }
        if ($c['exp'] <= $now - $leeway) {
            throw new ApiException(Errors::TOKEN_EXPIRED, 'Token 已过期', 401);
        }
    }

    private function b64(string $segment): string
    {
        $raw = base64_decode(strtr($segment, '-_', '+/'), true);
        if ($raw === false) {
            throw $this->invalid();
        }
        return $raw;
    }

    private function invalid(): ApiException
    {
        return new ApiException(Errors::TOKEN_INVALID, 'Token 无效', 401);
    }
}
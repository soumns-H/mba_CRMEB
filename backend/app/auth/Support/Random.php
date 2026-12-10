<?php

namespace app\auth\Support;

/** ULID / 随机 Token / jti 生成。 */
final class Random
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function ulid(): string
    {
        $time = (int) floor(microtime(true) * 1000);
        $chars = '';
        for ($i = 0; $i < 10; $i++) {
            $chars = self::ALPHABET[$time % 32] . $chars;
            $time = intdiv($time, 32);
        }
        for ($i = 0; $i < 16; $i++) {
            $chars .= self::ALPHABET[random_int(0, 31)];
        }
        return $chars;
    }

    /** 32 字节 base64url（43 字符） */
    public static function token(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** 16 字节 base64url（22 字符，jti） */
    public static function jti(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    }
}
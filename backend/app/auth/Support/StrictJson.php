<?php

namespace app\auth\Support;

use app\support\ApiException;
use app\support\ErrorCode;

/**
 * 严格的 JSON 预检：重复键、嵌套深度、非法 UTF-8、非法转义。
 * 独立于 firebase/php-jwt（其 json_decode 不检测重复键）。
 */
final class StrictJson
{
    private const MAX_DEPTH = 32;

    /**
     * @throws ApiException
     */
    public static function assertObject(string $json): void
    {
        if ($json === '' || !preg_match('//u', $json)) {
            self::fail('JSON 非法 UTF-8');
        }

        $len = strlen($json);
        $i = 0;
        $stack = [];
        $rootObject = false;

        $skipWs = static function () use (&$i, $len, $json): void {
            while ($i < $len && strpos(" \t\r\n", $json[$i]) !== false) {
                $i++;
            }
        };

        $readString = static function () use (&$i, $len, $json): string {
            $start = $i;
            $i++; // 跳过起始引号
            while ($i < $len) {
                $ch = $json[$i];
                if ($ch === '\\') {
                    $i += 2;
                    continue;
                }
                if ($ch === '"') {
                    $i++;
                    return substr($json, $start, $i - $start);
                }
                $i++;
            }
            return '';
        };

        $decodeKey = static function (string $raw): string {
            $v = json_decode($raw, true);
            return is_string($v) ? $v : "\0invalid";
        };

        $skipWs();
        if ($i >= $len || $json[$i] !== '{') {
            self::fail('JWT 段必须是 JSON 对象');
        }

        while ($i < $len) {
            $ch = $json[$i];

            if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n") {
                $i++;
                continue;
            }

            if ($ch === '{') {
                if (count($stack) >= self::MAX_DEPTH) {
                    self::fail('JSON 嵌套过深');
                }
                $stack[] = ['object', [], true];
                if (count($stack) === 1) {
                    $rootObject = true;
                }
                $i++;
                continue;
            }

            if ($ch === '[') {
                if (count($stack) >= self::MAX_DEPTH) {
                    self::fail('JSON 嵌套过深');
                }
                $stack[] = ['array', [], false];
                $i++;
                continue;
            }

            if ($ch === '}' || $ch === ']') {
                $frame = array_pop($stack);
                if ($frame === null) {
                    self::fail('括号不匹配');
                }
                if (($ch === '}' && $frame[0] !== 'object') || ($ch === ']' && $frame[0] !== 'array')) {
                    self::fail('括号类型不匹配');
                }
                $i++;
                continue;
            }

            if ($ch === ',') {
                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top][0] === 'object') {
                    $stack[$top][2] = true;
                }
                $i++;
                continue;
            }

            if ($ch === ':') {
                $i++;
                continue;
            }

            if ($ch === '"') {
                $raw = $readString();
                if ($raw === '') {
                    self::fail('字符串未闭合');
                }
                $top = count($stack) - 1;
                if ($top < 0) {
                    self::fail('字符串出现在根之外');
                }
                if ($stack[$top][0] === 'object' && $stack[$top][2] === true) {
                    $key = $decodeKey($raw);
                    if ($key === "\0invalid") {
                        self::fail('对象键非法');
                    }
                    if (isset($stack[$top][1][$key])) {
                        self::fail('重复 JSON 键：' . $key);
                    }
                    $stack[$top][1][$key] = true;
                    $stack[$top][2] = false;
                }
                continue;
            }

            // 数字 / true / false / null
            $i++;
        }

        if ($stack !== []) {
            self::fail('JSON 未闭合');
        }
        if (!$rootObject) {
            self::fail('JWT 段必须是 JSON 对象');
        }

        json_decode($json, false);
        if (json_last_error() !== JSON_ERROR_NONE) {
            self::fail('JSON 解析失败');
        }
    }

    /**
     * @throws ApiException
     */
    private static function fail(string $message): never
    {
        throw new ApiException(Errors::TOKEN_INVALID, 'Token 格式非法', Errors::http(Errors::TOKEN_INVALID));
    }}

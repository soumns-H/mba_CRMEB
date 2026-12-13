<?php

namespace app\support;

/** 十进制整数边界：转换前与 PHP_INT_MAX 比较，避免溢出饱和。 */
final class IntInput
{
    /** 仅接受无符号十进制字符串（调用方仍需做格式/正数校验）。 */
    public static function fits(string $value): bool
    {
        if ($value === '' || preg_match('/^[0-9]+$/', $value) !== 1) {
            return false;
        }
        if ($value !== '0' && $value[0] === '0') {
            return false;
        }
        $max = (string) PHP_INT_MAX;
        if (strlen($value) !== strlen($max)) {
            return strlen($value) < strlen($max);
        }
        return strcmp($value, $max) <= 0;
    }

    /** 分页偏移量 (page-1)*pageSize 是否仍在整数范围内。 */
    public static function offsetFits(int $page, int $pageSize): bool
    {
        if ($page < 1 || $pageSize < 1) {
            return false;
        }
        return ($page - 1) <= intdiv(PHP_INT_MAX, $pageSize);
    }
}

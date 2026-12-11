<?php

namespace app\auth\Support;

use RuntimeException;

/**
 * 密钥目录/私钥的最小权限（T04 §2.2.4）。
 * POSIX：目录 0700、私钥 0600。
 * Windows：NTFS ACL，去除 Everyone/Users/Authenticated Users 等宽权限主体。
 */
final class Permissions
{
    public static function isWindows(): bool
    {
        return DIRECTORY_SEPARATOR === '\\';
    }

    public static function hardenDir(string $dir): void
    {
        if (!self::isWindows()) {
            if (!@chmod($dir, 0700)) {
                throw new RuntimeException('无法设置密钥目录权限 0700：' . $dir);
            }
            return;
        }
        self::applyWindowsAcl($dir, true);
    }

    public static function hardenPrivateFile(string $file): void
    {
        if (!self::isWindows()) {
            if (!@chmod($file, 0600)) {
                throw new RuntimeException('无法设置私钥权限 0600：' . basename($file));
            }
            return;
        }
        self::applyWindowsAcl($file, false);
    }

    /** @throws RuntimeException */
    public static function assertDirSecure(string $dir): void
    {
        if (!is_dir($dir)) {
            throw new RuntimeException('密钥目录不存在');
        }
        if (!self::isWindows()) {
            if ((fileperms($dir) & 0777) !== 0700) {
                throw new RuntimeException('密钥目录权限必须为 0700：' . decoct(fileperms($dir) & 0777));
            }
            return;
        }
        if (!self::windowsAclSecure($dir)) {
            throw new RuntimeException('密钥目录 ACL 过宽（存在 Everyone/Users 等主体）');
        }
    }

    /** @throws RuntimeException */
    public static function assertPrivateKeySecure(string $file): void
    {
        if (!is_file($file)) {
            throw new RuntimeException('私钥文件不存在');
        }
        if (!self::isWindows()) {
            if ((fileperms($file) & 0777) !== 0600) {
                throw new RuntimeException('私钥权限必须为 0600：' . decoct(fileperms($file) & 0777));
            }
            return;
        }
        if (!self::windowsAclSecure($file)) {
            throw new RuntimeException('私钥文件 ACL 过宽（存在 Everyone/Users 等主体）');
        }
    }

    /**
     * @throws RuntimeException
     */
    public static function assertSecure(string $dir, string $privateKeyFile): void
    {
        self::assertDirSecure($dir);
        self::assertPrivateKeySecure($privateKeyFile);
    }

    private static function applyWindowsAcl(string $path, bool $isDir): void
    {
        $user = (string) (getenv('USERNAME') ?: '');
        if ($user === '') {
            throw new RuntimeException('无法确定当前 Windows 用户，拒绝设置 ACL');
        }

        $grants = $isDir
            ? ['(OI)(CI)F']
            : ['F'];

        $args = ['icacls', $path, '/inheritance:r'];
        foreach ([$user, 'SYSTEM', 'Administrators'] as $principal) {
            $args[] = '/grant:r';
            $args[] = $principal . ':' . $grants[0];
        }

        $cmd = '';
        foreach ($args as $arg) {
            $cmd .= ' ' . escapeshellarg($arg);
        }
        exec(trim($cmd) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            throw new RuntimeException('设置 NTFS ACL 失败：' . implode(' | ', $out));
        }
    }

    private static function windowsAclSecure(string $path): bool
    {
        exec('icacls ' . escapeshellarg($path) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            return false;
        }
        $lines = array_filter($out, fn ($l) => !str_contains(strtolower($l), 'mandatory label'));
        $output = strtolower(implode("\n", $lines));
        foreach (['everyone:', 'builtin\\users:', 'authenticated users:', '(i)'] as $broad) {
            if (str_contains($output, $broad)) {
                return false;
            }
        }
        return true;
    }
}

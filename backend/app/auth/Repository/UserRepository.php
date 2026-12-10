<?php

namespace app\auth\Repository;

use think\facade\Db;

final class UserRepository
{
    public function findByUsername(string $username): ?array
    {
        $row = Db::name('sys_user')->where('username', $username)->find();
        return $row ?: null;
    }

    public function findById(int $id): ?array
    {
        $row = Db::name('sys_user')->where('id', $id)->find();
        return $row ?: null;
    }

    public function lockById(int $id): ?array
    {
        $row = Db::name('sys_user')->where('id', $id)->lock(true)->find();
        return $row ?: null;
    }

    public function touchLogin(int $id, string $utc): void
    {
        Db::name('sys_user')->where('id', $id)->update([
            'last_login_at' => $utc,
            'updated_at'    => $utc,
        ]);
    }

    public function updatePassword(int $id, string $hash, bool $mustChange, bool $touchChanged, string $utc): void
    {
        $data = [
            'password_hash'        => $hash,
            'must_change_password' => $mustChange ? 1 : 0,
            'updated_at'           => $utc,
        ];
        if ($touchChanged) {
            $data['password_changed_at'] = $utc;
        }
        Db::name('sys_user')->where('id', $id)->update($data);
    }
}
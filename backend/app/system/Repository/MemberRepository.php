<?php
declare(strict_types=1);

namespace app\system\Repository;

use think\facade\Db;

final class MemberRepository
{
    public function search(string $keyword, ?int $status, int $page, int $size): array
    {
        $query = Db::name('wechat_member');
        if ($status !== null) {
            $query->where('status', $status);
        }
        if ($keyword !== '') {
            $like = '%' . addcslashes($keyword, '\\%_') . '%';
            $query->where(function ($q) use ($keyword, $like): void {
                $q->whereLike('nickname', $like);
                if (ctype_digit($keyword)) {
                    $q->whereOr('mobile', 'like', $like);
                }
                // OpenID 列使用 ascii_bin，中文昵称和表情不能参与此列的比较。
                if (preg_match('/^[A-Za-z0-9_-]+$/D', $keyword)) {
                    $q->whereOr('openid', 'like', $like);
                }
            });
        }

        return [
            'total' => (int) (clone $query)->count(),
            'list' => $query->order('id', 'desc')->page($page, $size)->select()->toArray(),
        ];
    }

    public function find(int $id, bool $lock): ?array
    {
        return Db::name('wechat_member')->where('id', $id)->lock($lock)->find() ?: null;
    }

    public function insert(array $fields): int
    {
        return (int) Db::name('wechat_member')->insertGetId($fields);
    }

    public function update(int $id, array $changes): void
    {
        Db::name('wechat_member')->where('id', $id)->update($changes);
        // 同一事务内撤销原身份的全部移动端会话，重新启用时不能恢复旧令牌。
        if (($changes['status'] ?? 1) === 0 || array_key_exists('openid', $changes)) {
            Db::name('mobile_session')->where('member_id', $id)->delete();
        }
    }

    public function delete(int $id): void
    {
        Db::name('wechat_member')->where('id', $id)->delete();
    }
}

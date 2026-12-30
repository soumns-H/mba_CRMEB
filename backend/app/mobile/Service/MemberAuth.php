<?php
declare(strict_types=1);

namespace app\mobile\Service;

use app\auth\Support\Clock;
use app\support\ApiException;
use app\system\Service\MemberLevels;
use think\facade\Db;

final class MemberAuth
{
    public function __construct(private WechatClient $wechat, private Clock $clock)
    {
    }

    public function login(mixed $code): array
    {
        if (!is_string($code) || !preg_match('/^[a-zA-Z0-9_-]{1,256}$/D', $code)) {
            throw new ApiException('WECHAT_CODE_REQUIRED', '请提供微信登录凭证 code', 422);
        }
        // 外部请求不占用事务锁。忽略客户端传入的 openid、会员 ID、状态和权限。
        $openid = $this->wechat->openid($code);
        return Db::transaction(function () use ($openid) {
            // 唯一索引串行化并发首次登录，已有资料（包括停用状态）不被覆盖。
            $inserted = Db::execute(
                'INSERT INTO wechat_member (openid, nickname) VALUES (?, ?) ON DUPLICATE KEY UPDATE id = id',
                [$openid, '微信会员']
            );
            $member = Db::name('wechat_member')->where('openid', $openid)->lock(true)->find();
            $this->assertEnabled($member);
            $id = (int) $member['id'];
            $now = $this->clock->now();
            Db::name('mobile_session')->where('member_id', $id)->where('refresh_until', '<=', $now)->delete();
            $keep = max(1, (int) config('auth.max_sessions'));
            $ids = Db::name('mobile_session')->where('member_id', $id)->order('id', 'desc')->column('id');
            if (count($ids) >= $keep) {
                Db::name('mobile_session')->whereIn('id', array_slice($ids, $keep - 1))->delete();
            }
            return $this->issue($member, $now) + ['isNewUser' => $inserted === 1];
        });
    }

    public function refresh(mixed $token): array
    {
        $hash = $this->digest($token, 'mr_');
        $id = Db::name('mobile_session')->where('refresh_hash', $hash)->value('member_id');
        if (!$id) {
            throw $this->expired();
        }
        return Db::transaction(function () use ($hash, $id) {
            // 与后台停用、删除保持相同锁序，锁内复核旧令牌，防止重复续期。
            $member = Db::name('wechat_member')->where('id', $id)->lock(true)->find();
            $this->assertEnabled($member);
            $session = Db::name('mobile_session')->where('member_id', $id)
                ->where('refresh_hash', $hash)->lock(true)->find();
            $now = $this->clock->now();
            if (!$session || (int) $session['refresh_until'] <= $now) {
                throw $this->expired();
            }
            return $this->issue($member, $now, $session);
        });
    }

    private function authenticated(string $access): array
    {
        $member = Db::name('mobile_session')->alias('s')->join('wechat_member m', 'm.id = s.member_id')
            ->where('s.access_hash', $this->digest($access, 'ma_'))
            ->where('s.access_until', '>', $this->clock->now())->field('m.*')->find();
        $this->assertEnabled($member);
        return $member;
    }

    public function memberId(string $access): string
    {
        return (string) $this->authenticated($access)['id'];
    }

    public function profile(string $access): array
    {
        return $this->publicProfile($this->authenticated($access));
    }

    public function updateProfile(string $access, mixed $nickname, mixed $mobile = null): array
    {
        $id = $this->memberId($access);
        return $this->save($access, $id, $this->profileFields($nickname, $mobile));
    }

    public function updateWithAvatar(string $access, mixed $nickname, mixed $avatar, mixed $mobile = null): array
    {
        $id = $this->memberId($access);
        $changes = $this->profileFields($nickname, $mobile);
        $changes['avatar'] = MemberAvatar::thumbnail($avatar);
        return $this->save($access, $id, $changes);
    }

    private function profileFields(mixed $nickname, mixed $mobile): array
    {
        if (!is_string($nickname) || trim($nickname) === '' || mb_strlen(trim($nickname)) > 64) {
            throw new ApiException('MEMBER_NICKNAME_INVALID', '昵称需为 1 至 64 个字符', 422);
        }
        $changes = ['nickname' => trim($nickname)];
        // 手填手机号仅作联系方式，不用于登录或关联账户。留空保留已有号码。
        if (is_string($mobile)) {
            $mobile = trim($mobile);
        }
        if ($mobile !== null && $mobile !== '') {
            if (!is_string($mobile) || !preg_match('/^1[3-9]\d{9}$/D', $mobile)) {
                throw new ApiException('MOBILE_INVALID', '请输入正确的 11 位手机号', 422);
            }
            $changes['mobile'] = $mobile;
        }
        return $changes;
    }

    private function save(string $access, string $id, array $changes): array
    {
        try {
            return Db::transaction(function () use ($access, $id, $changes) {
                $member = Db::name('wechat_member')->where('id', $id)->lock(true)->find();
                $this->assertEnabled($member);
                $this->memberId($access);
                Db::name('wechat_member')->where('id', $id)->update($changes);
                return $this->publicProfile($changes + $member);
            });
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), '1062') && str_contains($e->getMessage(), 'uk_member_mobile')) {
                throw new ApiException('MOBILE_CONFLICT', '该手机号已被使用，请核对后重试', 409);
            }
            throw $e;
        }
    }

    public function logout(string $access): void
    {
        Db::name('mobile_session')->where('access_hash', $this->digest($access, 'ma_'))->delete();
    }

    private function issue(array $member, int $now, ?array $session = null): array
    {
        $access = 'ma_' . bin2hex(random_bytes(32));
        $refresh = 'mr_' . bin2hex(random_bytes(32));
        $absolute = (int) ($session['absolute_until'] ?? $now + (int) config('auth.absolute_ttl'));
        $refreshUntil = min($absolute, $now + (int) config('auth.refresh_ttl'), $now + (int) config('auth.idle_ttl'));
        $accessUntil = min($refreshUntil, $now + (int) config('jwt.ttl'));
        $fields = [
            'access_hash' => hash('sha256', $access), 'refresh_hash' => hash('sha256', $refresh),
            'access_until' => $accessUntil, 'refresh_until' => $refreshUntil, 'absolute_until' => $absolute,
        ];
        if ($session === null) {
            Db::name('mobile_session')->insert($fields + ['member_id' => $member['id']]);
        } else {
            Db::name('mobile_session')->where('id', $session['id'])->update($fields);
        }
        return [
            'accessToken' => $access, 'refreshToken' => $refresh,
            'expiresIn' => $accessUntil - $now, 'refreshExpiresIn' => $refreshUntil - $now,
            'userId' => (string) $member['id'], 'user' => $this->publicProfile($member),
        ];
    }

    private function publicProfile(array $member): array
    {
        $mobile = $member['mobile'] ?? '';
        return [
            'id' => (string) $member['id'], 'memberNo' => (string) $member['id'],
            'nickname' => $member['nickname'], 'status' => (int) $member['status'],
            'avatar' => $member['avatar'] ?? '', 'pointsBalance' => (int) $member['points'],
            'needsProfile' => empty($member['avatar']) || !$mobile || $member['nickname'] === '微信会员',
            'mobile' => $mobile ? substr($mobile, 0, 3) . '****' . substr($mobile, -4) : '',
            'registerTime' => $member['created_at'],
        ] + MemberLevels::forMember((int) $member['id']);
    }

    private function digest(mixed $token, string $prefix): string
    {
        if (!is_string($token) || !str_starts_with($token, $prefix) || !preg_match('/^m[ar]_[0-9a-f]{64}$/D', $token)) {
            throw $this->expired();
        }
        return hash('sha256', $token);
    }

    private function assertEnabled(?array $member): void
    {
        if (!$member) {
            throw $this->expired();
        }
        if ((int) $member['status'] !== 1) {
            throw new ApiException('MEMBER_DISABLED', '会员已停用，请联系管理员', 403);
        }
    }

    private function expired(): ApiException
    {
        return new ApiException('MEMBER_EXPIRED', '登录已过期，请重新登录', 401);
    }
}

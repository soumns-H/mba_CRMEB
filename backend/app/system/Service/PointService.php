<?php
declare(strict_types=1);

namespace app\system\Service;

use app\auth\Service\AuditWriter;
use app\auth\Support\AuditContext;
use app\auth\Support\Clock;
use app\support\ApiException;
use app\support\IntInput;
use think\facade\Db;

final class PointService
{
    public function __construct(private Clock $clock, private AuditWriter $audit) {}

    private function now(): string
    {
        return (new \DateTimeImmutable('@' . $this->clock->now()))
            ->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
    }

    private function positive(mixed $value, int $max = PHP_INT_MAX): int
    {
        if ((!is_string($value) && !is_int($value)) || !IntInput::fits((string) $value)
            || (int) $value < 1 || (int) $value > $max) {
            throw new ApiException('POINTS_INVALID', '编号或分页参数无效', 422);
        }
        return (int) $value;
    }

    private function member(string $id, bool $lock = false): array
    {
        $member = Db::name('wechat_member')->where('id', $this->positive($id))
            ->field('id,status,points')->lock($lock)->find();
        if (!$member) {
            throw new ApiException('MEMBER_NOT_FOUND', '会员不存在或已删除', 404);
        }
        if ($lock && !$member['status']) {
            throw new ApiException('MEMBER_DISABLED', '已停用会员不可变更积分', 409);
        }
        return $member;
    }

    private function ledger(int $id)
    {
        return Db::name('member_point_record')->alias('p')
            ->leftJoin('member_point_record r', 'r.reversal_of=p.id')->where('p.member_id', $id);
    }

    public function account(string $id): array
    {
        return Db::transaction(function () use ($id) {
            $member = $this->member($id);
            $totals = MemberLevels::totals([$member['id']])[$member['id']] ?? [];
            $level = MemberLevels::progress((int) ($totals['earned'] ?? 0));
            $signed = Db::name('member_point_record')->where('member_id', $member['id'])
                ->where('sign_day', substr($this->now(), 0, 10))->find();
            return [
                'balance' => (int) $member['points'],
                'totalUsed' => (int) ($totals['spent'] ?? 0), 'signedToday' => (bool) $signed,
                'signInPoints' => MemberLevels::signInPoints($level),
            ] + $level;
        });
    }

    public function records(string $id, array $params, bool $admin = false): array
    {
        $page = $this->positive($params['page'] ?? $params['pageNo'] ?? 1, 10000000);
        $size = $this->positive($params['page_size'] ?? $params['pageSize'] ?? 20, 100);
        return Db::transaction(function () use ($id, $admin, $page, $size) {
            $member = $this->member($id);
            $query = $this->ledger($member['id']);
            $total = (clone $query)->count();
            $rows = $query->field('p.*,r.id AS reversed_id')->order('p.id', 'desc')->page($page, $size)->select()->toArray();
            $list = [];
            foreach ($rows as $row) {
                $item = [
                    'recordNo' => (string) $row['id'], 'changeAmount' => (int) $row['delta'],
                    'changeTypeName' => match ($row['kind']) {
                        'sign_in' => '每日签到', 'reverse' => '积分回退',
                        'exchange' => '商城兑换', 'exchange_refund' => '取消兑换',
                        default => $row['delta'] > 0 ? '后台补发' : '后台扣减',
                    },
                    'balanceAfter' => (int) $row['balance_after'], 'createTime' => $row['created_at'],
                    'bizNo' => $row['reversal_of'] ? (string) $row['reversal_of'] : '',
                    'reversed' => $row['reversed_id'] !== null,
                    'reversible' => in_array($row['kind'], ['sign_in', 'adjust'], true) && !$row['reversed_id'], 'remark' => $row['reason'],
                ];
                if ($admin) {
                    $item['actorId'] = $row['actor_id'] ? (string) $row['actor_id'] : null;
                }
                $list[] = $item;
            }
            return ['page' => $page, 'page_size' => $size, 'total' => $total,
                'balance' => (int) $member['points'], 'list' => $list];
        });
    }

    public function checkIn(string $id): array
    {
        return Db::transaction(function () use ($id) {
            $member = $this->member($id, true);
            $now = $this->now();
            $day = substr($now, 0, 10);
            $existing = Db::name('member_point_record')->where('member_id', $member['id'])->where('sign_day', $day)->find();
            // 以签到前的等级计奖，升级后的倍率从下一次签到开始生效。
            $tiers = MemberLevels::catalog();
            $earned = (int) (MemberLevels::totals([$member['id']])[$member['id']]['earned'] ?? 0);
            $before = MemberLevels::progress($earned, $tiers);
            $reward = $existing ? 0 : MemberLevels::signInPoints($before);
            if (!$existing) {
                $this->post($member, $reward, 'sign_in', '每日签到', null, $now, ['sign_day' => $day]);
            }
            $after = MemberLevels::progress($earned + $reward, $tiers);
            return ['signedToday' => true, 'pointsAmount' => $reward, 'balance' => $member['points'] + $reward,
                'signInPoints' => MemberLevels::signInPoints($after)] + $after;
        });
    }

    private function reason(array $input): string
    {
        $text = $input['reason'] ?? '';
        if (!is_string($text) || trim($text) === '' || mb_strlen(trim($text)) > 160) {
            throw new ApiException('POINTS_INVALID', '请填写 1 至 160 个字符的变动原因', 422);
        }
        return trim($text);
    }

    public function adjust(int $actor, string $id, array $input): array
    {
        $delta = $input['delta'] ?? null;
        $key = $input['request_key'] ?? '';
        $reason = $this->reason($input);
        if (!is_int($delta) || !$delta || abs($delta) > 1000000 || !is_string($key)
            || !preg_match('/^[a-zA-Z0-9_-]{16,64}$/D', $key)) {
            throw new ApiException('POINTS_INVALID', '每次可调整 1 至 100 万整数积分，请检查请求编号', 422);
        }
        return Db::transaction(function () use ($actor, $id, $delta, $key, $reason) {
            $member = $this->member($id, true);
            $prior = Db::name('member_point_record')->where('member_id', $member['id'])->where('request_key', $key)->find();
            if ($prior) {
                if ((int) $prior['delta'] !== $delta || $prior['reason'] !== $reason || (int) $prior['actor_id'] !== $actor) {
                    throw new ApiException('POINTS_CONFLICT', '本次请求已处理，请刷新后重试', 409);
                }
                return ['balance' => (int) $member['points'], 'recordNo' => (string) $prior['id']];
            }
            return $this->post($member, $delta, 'adjust', $reason, $actor, $this->now(), ['request_key' => $key]);
        });
    }

    public function reverse(int $actor, string $id, array $input): array
    {
        $source = $this->positive($input['record_id'] ?? null);
        $reason = $this->reason($input);
        return Db::transaction(function () use ($actor, $id, $source, $reason) {
            $member = $this->member($id, true);
            $record = Db::name('member_point_record')->where(['member_id' => $member['id'], 'id' => $source])->find();
            if ($record && in_array($record['kind'], ['exchange', 'exchange_refund'], true)) {
                throw new ApiException('POINTS_CONFLICT', '商城积分只能通过取消待核销订单退回', 409);
            }
            if (!$record || $record['reversal_of'] || Db::name('member_point_record')->where('reversal_of', $source)->find()) {
                throw new ApiException('POINTS_CONFLICT', '流水不存在或已回退，不能重复回退', 409);
            }
            return $this->post($member, -$record['delta'], 'reverse', $reason, $actor, $this->now(), ['reversal_of' => $source]);
        });
    }

    public function lockAccount(string $id): array
    {
        return $this->member($id, true);
    }

    /** 仅由订单事务调用。退款关联原扣减流水，累计有效积分不受兑换与取消影响。 */
    public function postExchange(array $member, int $points, string $orderNo, ?int $refundOf = null): array
    {
        if ($points < 1 || $points > 2147483647) {
            throw new ApiException('POINTS_INVALID', '兑换积分超出范围', 422);
        }
        $refund = $refundOf !== null;
        return $this->post($member, $refund ? $points : -$points, $refund ? 'exchange_refund' : 'exchange',
            ($refund ? '取消订单 ' : '兑换订单 ') . $orderNo, null, $this->now(), ['reversal_of' => $refundOf]);
    }

    // 所有写入均先锁定会员行，余额、流水和后台操作审计一并提交。
    private function post(array $member, int $delta, string $kind, string $reason, ?int $actor, string $now, array $extra): array
    {
        $balance = $member['points'] + $delta;
        if ($balance < 0 || $balance > 2147483647) {
            throw new ApiException('POINTS_BALANCE', $balance < 0 ? '可用积分不足' : '积分余额超出上限', 409);
        }
        Db::name('wechat_member')->where('id', $member['id'])->update(['points' => $balance]);
        $record = Db::name('member_point_record')->insertGetId($extra + [
            'member_id' => $member['id'], 'kind' => $kind, 'delta' => $delta, 'balance_after' => $balance,
            'reason' => $reason, 'actor_id' => $actor, 'created_at' => $now,
        ]);
        if ($actor !== null) {
            $ctx = app(AuditContext::class);
            $this->audit->write([
                'event_type' => $kind === 'adjust' ? 'member_points_adjusted' : 'member_points_reversed',
                'actor_user_id' => $actor, 'target_type' => 'point_record', 'target_id' => (string) $record,
                'result' => 'success', 'request_id' => $ctx->requestId, 'ip' => $ctx->ip,
                'user_agent' => substr($ctx->userAgent, 0, 255), 'meta' => null,
            ]);
        }
        return ['balance' => $balance, 'recordNo' => (string) $record];
    }
}

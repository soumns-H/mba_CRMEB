<?php
declare(strict_types=1);

namespace app\system\Service;

use app\auth\Service\AuditWriter;
use app\auth\Support\AuditContext;
use app\auth\Support\Clock;
use app\support\ApiException;
use app\support\IntInput;
use think\facade\Db;

final class CouponService
{
    public function __construct(private Clock $clock, private AuditWriter $audit)
    {
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('@' . $this->clock->now()))
            ->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
    }

    private function number(mixed $value, string $label, int $min = 1, int $max = PHP_INT_MAX): int
    {
        if ((!is_string($value) && !is_int($value)) || !IntInput::fits((string) $value)
            || (int) $value < $min || (int) $value > $max) {
            throw new ApiException('COUPON_INVALID', $label . '无效', 422);
        }
        return (int) $value;
    }

    private function text(mixed $value, int $max): string
    {
        if (!is_string($value) || mb_strlen(trim($value)) > $max) {
            throw new ApiException('COUPON_INVALID', "请输入不超过 {$max} 个字符的文本", 422);
        }
        return trim($value);
    }

    private function fields(array $input): array
    {
        $name = $this->text($input['name'] ?? '', 64);
        if ($name === '') {
            throw new ApiException('COUPON_INVALID', '请输入优惠券名称', 422);
        }
        foreach (['starts_on', 'ends_on'] as $key) {
            $date = $input[$key] ?? '';
            if (!is_string($date) || !preg_match('/^([1-9]\d{3})-(\d\d)-(\d\d)$/D', $date, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw new ApiException('COUPON_INVALID', '请填写有效的起止日期', 422);
            }
        }
        if ($input['starts_on'] > $input['ends_on']) {
            throw new ApiException('COUPON_INVALID', '截止日期不能早于开始日期', 422);
        }
        $amount = $this->number($input['amount'] ?? null, '优惠金额', 1, 99999999);
        $min = $this->number($input['min_spend'] ?? 0, '使用门槛', 0, 99999999);
        if ($min > 0 && $min < $amount) {
            throw new ApiException('COUPON_INVALID', '满减门槛不能低于优惠金额', 422);
        }
        return [
            'name' => $name, 'amount' => $amount, 'min_spend' => $min,
            'stock' => $this->number($input['stock'] ?? null, '发行总量', 1, 10000000),
            'starts_on' => $input['starts_on'], 'ends_on' => $input['ends_on'],
            'description' => $this->text($input['description'] ?? '', 255),
            'public_claim' => $this->number($input['public_claim'] ?? 1, '领取方式', 0, 1),
            'status' => $this->number($input['status'] ?? 1, '状态', 0, 1),
        ];
    }

    private function record(string $event, int $actor, int $id): void
    {
        $ctx = app(AuditContext::class);
        $this->audit->write([
            'event_type' => $event, 'actor_user_id' => $actor,
            'target_type' => in_array($event, ['coupon_redeemed', 'coupon_redeem_reversed'], true) ? 'member_coupon' : 'coupon',
            'target_id' => (string) $id, 'result' => 'success', 'request_id' => $ctx->requestId,
            'ip' => $ctx->ip, 'user_agent' => substr($ctx->userAgent, 0, 255), 'meta' => null,
        ]);
    }

    private function template(int $id, bool $lock = false): array
    {
        $row = Db::name('marketing_coupon')->where('id', $id)->whereNull('deleted_at')->lock($lock)->find();
        if (!$row) {
            throw new ApiException('COUPON_NOT_FOUND', '优惠券不存在或已删除', 404);
        }
        return $this->present($row);
    }

    private function present(array $row): array
    {
        $row['id'] = (string) $row['id'];
        foreach (['template_id', 'member_id', 'issued_by', 'redeemed_by'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = (string) $row[$key];
            }
        }
        unset($row['deleted_at']);
        return $row;
    }

    public function detail(mixed $id): array
    {
        return $this->template($this->number($id, '优惠券编号'));
    }

    public function save(int $actor, array $input, ?string $id = null): array
    {
        return Db::transaction(function () use ($actor, $input, $id) {
            if ($id === null) {
                $key = (int) Db::name('marketing_coupon')->insertGetId($this->fields($input));
                $this->record('coupon_created', $actor, $key);
            } else {
                $key = $this->number($id, '优惠券编号');
                $old = $this->template($key, true);
                $fields = $this->fields($input + $old);
                if ($fields['stock'] < $old['issued']) {
                    throw new ApiException('COUPON_STOCK', '发行总量不能低于已发数量', 409);
                }
                Db::name('marketing_coupon')->where('id', $key)->update($fields);
                $this->record('coupon_updated', $actor, $key);
            }
            return $this->template($key);
        });
    }

    public function delete(int $actor, string $id): void
    {
        $key = $this->number($id, '优惠券编号');
        Db::transaction(function () use ($key, $actor) {
            $this->template($key, true);
            Db::name('marketing_coupon')->where('id', $key)->update(['deleted_at' => $this->now(), 'status' => 0]);
            $this->record('coupon_deleted', $actor, $key);
        });
    }

    private function page($query, array $params, callable $format): array
    {
        $page = $this->number($params['page'] ?? 1, '页码', 1, 10000000);
        $size = $this->number($params['page_size'] ?? 20, '每页条数', 1, 100);
        $total = (int) (clone $query)->count();
        $rows = $query->page($page, $size)->select()->toArray();
        return ['page' => $page, 'page_size' => $size, 'total' => $total, 'list' => array_map($format, $rows)];
    }

    public function search(array $params): array
    {
        $query = Db::name('marketing_coupon')->whereNull('deleted_at')->order('id', 'desc');
        $keyword = $this->text($params['keyword'] ?? '', 64);
        if ($keyword !== '') {
            $query->whereLike('name', '%' . addcslashes($keyword, '\\%_') . '%');
        }
        if (($params['status'] ?? '') !== '') {
            $query->where('status', $this->number($params['status'], '状态', 0, 1));
        }
        return $this->page($query, $params, fn ($row) => $this->present($row));
    }

    public function recipients(array $params): array
    {
        $keyword = $this->text($params['keyword'] ?? '', 64);
        $query = Db::name('wechat_member')->where('status', 1)->field('id,nickname,mobile')->order('id', 'desc');
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('nickname', '%' . addcslashes($keyword, '\\%_') . '%');
                if (IntInput::fits($keyword)) {
                    $q->whereOr('id', (int) $keyword)->whereOr('mobile', $keyword);
                }
            });
        }
        return $this->page($query, $params, function ($row) {
            $phone = $row['mobile'] ?? '';
            return ['id' => (string) $row['id'], 'nickname' => $row['nickname'],
                'mobile' => $phone ? substr($phone, 0, 3) . '****' . substr($phone, -4) : ''];
        });
    }

    public function records(string $id, array $params): array
    {
        $query = Db::name('member_coupon')->where('template_id', $this->number($id, '优惠券编号'))
            ->withoutField('code')->order('id', 'desc');
        return $this->page($query, $params, fn ($row) => $this->ticket($row));
    }

    public function offers(int $member, array $params): array
    {
        $today = substr($this->now(), 0, 10);
        $query = Db::name('marketing_coupon')->whereNull('deleted_at')
            ->where(['status' => 1, 'public_claim' => 1])->where('starts_on', '<=', $today)
            ->where('ends_on', '>=', $today)->order('id', 'desc');
        $result = $this->page($query, $params, fn ($row) => $this->present($row));
        $ids = array_column($result['list'], 'id');
        $owned = !$ids ? [] : Db::name('member_coupon')->where('member_id', $member)
            ->whereIn('template_id', $ids)->column('id', 'template_id');
        foreach ($result['list'] as &$row) {
            $row['ticket_id'] = isset($owned[$row['id']]) ? (string) $owned[$row['id']] : null;
            $row['remaining'] = $row['stock'] - $row['issued'];
            unset($row['stock'], $row['issued'], $row['redeemed'], $row['created_at'], $row['updated_at']);
        }
        return $result;
    }

    public function wallet(int $member, array $params): array
    {
        $today = substr($this->now(), 0, 10);
        $query = Db::name('member_coupon')->where('member_id', $member)->withoutField('code')->order('id', 'desc');
        switch ($params['state'] ?? 'available') {
            case 'available':
                $query->whereNull('redeemed_at')->where('ends_on', '>=', $today);
                break;
            case 'used':
                $query->whereNotNull('redeemed_at');
                break;
            case 'expired':
                $query->whereNull('redeemed_at')->where('ends_on', '<', $today);
                break;
            default:
                throw new ApiException('COUPON_INVALID', '优惠券状态无效', 422);
        }
        return $this->page($query, $params, fn ($row) => $this->memberTicket($row));
    }

    private function memberTicket(array $row, bool $showCode = false): array
    {
        unset($row['member_id'], $row['issued_by'], $row['redeemed_by'], $row['redemption_version']);
        return $this->ticket($row, $showCode);
    }

    private function ticket(array $row, bool $showCode = false): array
    {
        $row['state'] = $row['redeemed_at'] ? 'used' : ($row['ends_on'] < substr($this->now(), 0, 10) ? 'expired' : 'available');
        if (!$showCode || $row['state'] !== 'available') {
            unset($row['code']);
        }
        return $this->present($row);
    }

    public function owned(int $member, mixed $id): array
    {
        $row = Db::name('member_coupon')->where('member_id', $member)
            ->where('id', $this->number($id, '领券记录编号'))->find();
        if (!$row) {
            throw new ApiException('COUPON_NOT_FOUND', '未找到该优惠券', 404);
        }
        return $this->memberTicket($row, true);
    }

    public function claim(int $member, mixed $id): array
    {
        $result = $this->distribute($this->number($id, '优惠券编号'), [$member], null);
        return $this->owned($member, $result['ticket_id']);
    }

    public function issue(int $actor, string $id, mixed $members): array
    {
        if (!is_array($members) || !array_is_list($members) || !$members || count($members) > 100) {
            throw new ApiException('COUPON_INVALID', '请一次选择 1 至 100 位会员', 422);
        }
        $ids = array_unique(array_map(fn ($v) => $this->number($v, '会员编号'), $members));
        sort($ids, SORT_NUMERIC);
        return $this->distribute($this->number($id, '优惠券编号'), $ids, $actor);
    }

    // 自领与定向发放共用同一库存锁。重复请求只返回原记录，批量发放不部分扣库存。
    private function distribute(int $id, array $ids, ?int $actor): array
    {
        return Db::transaction(function () use ($id, $ids, $actor) {
            $offer = $this->template($id, true);
            $now = $this->now();
            $today = substr($now, 0, 10);
            if (!$offer['status'] || ($actor === null && !$offer['public_claim'])
                || $offer['starts_on'] > $today || $offer['ends_on'] < $today) {
                throw new ApiException('COUPON_CLOSED', '该券当前不可领取或发放', 409);
            }
            $enabled = Db::name('wechat_member')->whereIn('id', $ids)->where('status', 1)
                ->order('id')->lock(true)->column('id');
            if (count($enabled) !== count($ids)) {
                throw new ApiException('COUPON_MEMBER', '包含已停用或不存在的会员，请刷新后重试', 409);
            }
            $existing = Db::name('member_coupon')->where('template_id', $id)->whereIn('member_id', $ids)
                ->column('id', 'member_id');
            $targets = array_diff($ids, array_keys($existing));
            $count = count($targets);
            if ($count > $offer['stock'] - $offer['issued']) {
                throw new ApiException('COUPON_STOCK', '剩余库存不足', 409);
            }
            $ticket = reset($existing);
            foreach ($targets as $member) {
                // 对已领取的权益保留快照，活动修改、停发、删除均不影响其使用。
                $ticket = Db::name('member_coupon')->insertGetId([
                    'member_id' => $member, 'template_id' => $id, 'code' => strtoupper(bin2hex(random_bytes(8))),
                    'issued_at' => $now, 'issued_by' => $actor,
                    'name' => $offer['name'], 'amount' => $offer['amount'], 'min_spend' => $offer['min_spend'],
                    'starts_on' => $offer['starts_on'], 'ends_on' => $offer['ends_on'], 'description' => $offer['description'],
                ]);
            }
            if ($count) {
                Db::name('marketing_coupon')->where('id', $id)->inc('issued', $count)->update();
                if ($actor !== null) {
                    $this->record('coupon_issued', $actor, $id);
                }
            }
            return ['issued' => $count, 'skipped' => count($existing), 'ticket_id' => (string) $ticket];
        });
    }

    private function lookup(mixed $code): array
    {
        $code = strtoupper(str_replace([' ', '-'], '', $this->text($code, 24)));
        if (!preg_match('/^[A-F0-9]{16}$/D', $code)) {
            throw new ApiException('COUPON_INVALID', '请输入完整的 16 位核销码', 422);
        }
        $ticket = Db::name('member_coupon')->where('code', $code)->find();
        if (!$ticket) {
            throw new ApiException('COUPON_NOT_FOUND', '核销码不存在，请核对', 404);
        }
        return $ticket;
    }

    private function assertUsable(array $row): void
    {
        if ($row['redeemed_at']) {
            throw new ApiException('COUPON_USED', '此券已核销，请勿重复使用', 409);
        }
        $today = substr($this->now(), 0, 10);
        if ($row['starts_on'] > $today || $row['ends_on'] < $today) {
            throw new ApiException('COUPON_EXPIRED', '此券不在有效期内', 409);
        }
        if (!$row['member_id'] || !Db::name('wechat_member')->where('id', $row['member_id'])->where('status', 1)->value('id')) {
            throw new ApiException('COUPON_MEMBER', '会员已停用或不存在', 409);
        }
    }

    public function preview(mixed $code): array
    {
        $ticket = $this->lookup($code);
        $this->assertUsable($ticket);
        return $this->ticket($ticket);
    }

    public function redeem(int $actor, mixed $code, mixed $spend): array
    {
        $amount = $this->number($spend, '消费金额', 1, 999999999);
        $ticket = $this->lookup($code);
        return Db::transaction(function () use ($actor, $ticket, $amount) {
            // 与发券保持同一锁序，在事务内复核会员与券状态。
            Db::name('marketing_coupon')->where('id', $ticket['template_id'])->lock(true)->find();
            Db::name('wechat_member')->where('id', $ticket['member_id'])->lock(true)->find();
            $row = Db::name('member_coupon')->where('id', $ticket['id'])->lock(true)->find();
            // 撤销会轮换券码。排队等待锁的旧扫码请求也必须重新校验。
            if (!$row || $row['code'] !== $ticket['code']) {
                throw new ApiException('COUPON_CONFLICT', '核销码已更新，请重新扫码', 409);
            }
            $this->assertUsable($row);
            if ($amount < $row['min_spend']) {
                throw new ApiException('COUPON_THRESHOLD', '消费金额未达到使用门槛', 422);
            }
            $changes = ['redemption_version' => $row['redemption_version'] + 1, 'redeemed_at' => $this->now(), 'redeemed_by' => $actor, 'spend' => $amount];
            Db::name('member_coupon')->where('id', $row['id'])->update($changes);
            Db::name('marketing_coupon')->where('id', $row['template_id'])->inc('redeemed')->update();
            $this->record('coupon_redeemed', $actor, (int) $row['id']);
            return $this->ticket($changes + $row);
        });
    }

    public function memberTickets(string $id, array $params): array
    {
        $member = $this->number($id, '会员编号');
        $query = Db::name('member_coupon')->where('member_id', $member)->withoutField('code')->order('id', 'desc');
        $result = $this->page($query, $params, fn ($row) => $this->ticket($row));
        $ids = array_column($result['list'], 'id');
        $history = !$ids ? [] : Db::name('coupon_redemption_reversal')->whereIn('ticket_id', $ids)
            ->order('id', 'desc')->select()->toArray();
        $byTicket = [];
        foreach ($history as $event) {
            $byTicket[$event['ticket_id']][] = $event;
        }
        foreach ($result['list'] as &$ticket) {
            $ticket['reversals'] = $byTicket[$ticket['id']] ?? [];
        }
        return $result;
    }

    public function optionsForMember(string $id, array $params): array
    {
        $member = $this->number($id, '会员编号');
        $today = substr($this->now(), 0, 10);
        $query = Db::name('marketing_coupon')->alias('c')
            ->leftJoin('member_coupon t', 't.template_id=c.id AND t.member_id=' . $member)
            ->field('c.*')->whereNull('t.id')->whereNull('c.deleted_at')
            ->where('c.status', 1)->whereColumn('c.issued', '<', 'c.stock')
            ->where('c.starts_on', '<=', $today)->where('c.ends_on', '>=', $today)->order('c.id', 'desc');
        $keyword = $this->text($params['keyword'] ?? '', 64);
        if ($keyword !== '') {
            $query->whereLike('c.name', '%' . addcslashes($keyword, '\\%_') . '%');
        }
        return $this->page($query, $params, fn ($row) => $this->present($row));
    }

    public function undoRedemption(int $actor, string $id, array $input): array
    {
        $member = $this->number($id, '会员编号');
        $ticket = $this->number($input['ticket_id'] ?? null, '会员券编号');
        $version = $this->number($input['redemption_version'] ?? null, '核销版本');
        $reason = $this->text($input['reason'] ?? '', 160);
        if ($reason === '') {
            throw new ApiException('COUPON_INVALID', '请填写撤销核销原因', 422);
        }
        $match = ['id' => $ticket, 'member_id' => $member];
        $template = Db::name('member_coupon')->where($match)->value('template_id');
        if (!$template) {
            throw new ApiException('COUPON_NOT_FOUND', '未找到该会员的优惠券', 404);
        }
        return Db::transaction(function () use ($actor, $template, $member, $ticket, $match, $version, $reason) {
            Db::name('marketing_coupon')->where('id', $template)->lock(true)->find();
            Db::name('wechat_member')->where('id', $member)->lock(true)->find();
            $row = Db::name('member_coupon')->where($match)->lock(true)->find();
            if (!$row || !$row['redeemed_at'] || (int) $row['redemption_version'] !== $version) {
                throw new ApiException('COUPON_CONFLICT', '核销记录已变更，请刷新后重试', 409);
            }
            Db::name('coupon_redemption_reversal')->insert([
                'ticket_id' => $ticket, 'redemption_version' => $version, 'spend' => $row['spend'],
                'redeemed_at' => $row['redeemed_at'], 'redeemed_by' => $row['redeemed_by'],
                'reversed_at' => $this->now(), 'reversed_by' => $actor, 'reason' => $reason,
            ]);
            $changes = ['redeemed_at' => null, 'redeemed_by' => null, 'spend' => null,
                'code' => strtoupper(bin2hex(random_bytes(8)))];
            Db::name('member_coupon')->where($match)->update($changes);
            if (!Db::name('marketing_coupon')->where('id', $template)->where('redeemed', '>', 0)->dec('redeemed')->update()) {
                throw new ApiException('COUPON_CONFLICT', '核销计数异常，请核对', 409);
            }
            $this->record('coupon_redeem_reversed', $actor, $ticket);
            return $this->ticket($changes + $row);
        });
    }
}

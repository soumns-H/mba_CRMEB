<?php
declare(strict_types=1);

namespace app\system\Service;

use app\auth\Service\AuditWriter;
use app\auth\Support\AuditContext;
use app\support\ApiException;
use app\support\IntInput;
use think\facade\Db;

final class PointsOrderService
{
    private const TABLE = 'marketing_points_order';
    private const PENDING = 2;
    private const VERIFIED = 3;
    private const CANCELLED = 4;
    private const LABELS = [2 => '待核销', 3 => '已核销', 4 => '已取消'];

    public function __construct(
        private PointService $points,
        private PointsProductService $products,
        private AuditWriter $audit
    ) {}

    private function positive(mixed $v, int $max): int
    {
        if ((!is_int($v) && !is_string($v)) || !IntInput::fits((string) $v) || (int) $v < 1 || (int) $v > $max) {
            throw new ApiException('EXCHANGE_INVALID', '商品、数量、积分或分页参数无效', 422);
        }
        return (int) $v;
    }

    private function orderNo(mixed $no): string
    {
        if (!is_string($no) || !preg_match('/^EX[A-F0-9]{20}$/D', $no)) {
            throw new ApiException('EXCHANGE_INVALID', '订单号无效', 422);
        }
        return $no;
    }

    private function code(mixed $code): string
    {
        $value = is_string($code) ? strtoupper(str_replace(' ', '', trim($code))) : '';
        if (!preg_match('/^[A-F0-9]{16}$/D', $value)) {
            throw new ApiException('EXCHANGE_INVALID', '请输入会员出示的 16 位核销码', 422);
        }
        return $value;
    }

    public function create(string $member, array $input, mixed $key): array
    {
        if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_-]{16,64}$/D', $key)) {
            throw new ApiException('EXCHANGE_INVALID', '兑换请求编号无效', 422);
        }
        $id = (string) $this->positive($input['goodsId'] ?? null, PHP_INT_MAX);
        $qty = $this->positive($input['quantity'] ?? null, 99);
        $expected = $this->positive($input['unitPoints'] ?? null, 999999999);

        return Db::transaction(function () use ($member, $id, $qty, $expected, $key) {
            // 先锁会员，串行化余额、限兑和重试检查，再锁商品，避免不同会员同时超卖。
            $wallet = $this->points->lockAccount($member);
            $prior = Db::name(self::TABLE)->where(['member_id' => $member, 'request_key' => $key])->find();
            if ($prior) {
                if ((string) $prior['product_id'] !== $id || $prior['quantity'] != $qty || $prior['unit_points'] != $expected) {
                    throw new ApiException('EXCHANGE_CONFLICT', '该请求编号已用于其他兑换', 409);
                }
                return $this->present($prior, true, true) + ['balance' => (int) $wallet['points']];
            }
            $p = $this->products->detail($id, true);
            if (!$p['status'] || $p['stock'] < $qty) {
                throw new ApiException('EXCHANGE_STOCK', '商品已下架或库存不足', 409);
            }
            if ((int) $p['points'] !== $expected) {
                throw new ApiException('EXCHANGE_PRICE', '兑换积分已调整，请重新确认', 409);
            }
            $limit = (int) $p['per_member_limit'];
            if ($limit && ($this->products->exchanged($member, [$id])[$id] ?? 0) + $qty > $limit) {
                throw new ApiException('EXCHANGE_LIMIT', '超过此商品每人限兑数量', 409);
            }
            $total = (int) $p['points'] * $qty;
            if ($total > $wallet['points']) {
                throw new ApiException('POINTS_BALANCE', '可用积分不足', 409);
            }
            $no = 'EX' . strtoupper(bin2hex(random_bytes(10)));
            $entry = $this->points->postExchange($wallet, $total, $no);
            $this->changeStock($p, -$qty);
            Db::name(self::TABLE)->insert([
                'order_no' => $no, 'member_id' => $member, 'product_id' => $id, 'request_key' => $key,
                'product_name' => $p['name'], 'cover' => $p['thumbnail'] ?: $p['image_url'],
                'specification' => $p['specification'], 'pickup_location' => $p['pickup_location'],
                'quantity' => $qty, 'unit_points' => $p['points'], 'total_points' => $total,
                'record_id' => $entry['recordNo'], 'verify_code' => strtoupper(bin2hex(random_bytes(8))),
            ]);
            return $this->detail($member, $no) + ['balance' => $entry['balance']];
        });
    }

    // 已持有商品行锁，递增版本以阻止旧编辑表单覆盖库存。
    private function changeStock(array $p, int $delta): void
    {
        Db::name('marketing_points_product')->where('id', $p['id'])->update([
            'stock' => $p['stock'] + $delta, 'revision' => $p['revision'] + 1,
        ]);
    }

    private function owned(string $member, mixed $no, bool $lock = false): array
    {
        $row = Db::name(self::TABLE)->where(['member_id' => $member, 'order_no' => $this->orderNo($no)])
            ->lock($lock)->find();
        if (!$row) {
            throw new ApiException('EXCHANGE_NOT_FOUND', '未找到该兑换订单', 404);
        }
        return $row;
    }

    public function detail(string $member, mixed $no): array
    {
        return $this->present($this->owned($member, $no), true, true);
    }

    public function cancel(string $member, mixed $no): array
    {
        return Db::transaction(function () use ($member, $no) {
            $wallet = $this->points->lockAccount($member);
            $row = $this->owned($member, $no, true);
            if ($row['status'] == self::CANCELLED) {
                return $this->present($row, true) + ['balance' => (int) $wallet['points']];
            }
            $this->requirePending($row);
            $product = $this->products->detail((string) $row['product_id'], true);
            $entry = $this->points->postExchange($wallet, (int) $row['total_points'], $row['order_no'], (int) $row['record_id']);
            $this->changeStock($product, (int) $row['quantity']);
            Db::name(self::TABLE)->where('id', $row['id'])->update([
                'status' => self::CANCELLED, 'cancelled_at' => Db::raw('CURRENT_TIMESTAMP'),
            ]);
            return $this->detail($member, $no) + ['balance' => $entry['balance']];
        });
    }

    private function requirePending(array $row): void
    {
        if ($row['status'] != self::PENDING) {
            throw new ApiException('EXCHANGE_CLOSED', $row['status'] == self::VERIFIED ? '该订单已核销' : '该订单已取消', 409);
        }
    }

    private function adminQuery()
    {
        return Db::name(self::TABLE)->alias('o')->leftJoin('wechat_member m', 'm.id=o.member_id')
            ->leftJoin('sys_user u', 'u.id=o.verified_by')
            ->field('o.*,m.nickname,m.mobile,u.username AS verifier');
    }

    public function page(array $params, ?string $member = null): array
    {
        $page = $this->positive($params['pageNo'] ?? $params['page'] ?? 1, 10000000);
        $size = $this->positive($params['pageSize'] ?? $params['page_size'] ?? 20, 50);
        $mine = $member !== null;
        $query = $mine ? Db::name(self::TABLE)->alias('o')->where('o.member_id', $member) : $this->adminQuery();
        if (!$mine && ($params['keyword'] ?? '') !== '') {
            $word = $params['keyword'];
            if (!is_string($word) || mb_strlen($word) > 100) {
                throw new ApiException('EXCHANGE_INVALID', '请输入有效关键词', 422);
            }
            $query->whereLike('o.order_no|o.product_name|m.nickname|m.mobile', '%' . addcslashes(trim($word), '\\%_') . '%');
        }
        if (($params['status'] ?? '') !== '') {
            $status = $this->positive($params['status'], 4);
            if (!isset(self::LABELS[$status])) {
                throw new ApiException('EXCHANGE_INVALID', '订单状态无效', 422);
            }
            $query->where('o.status', $status);
        }
        $total = (int) (clone $query)->count();
        $rows = $query->order('o.id', 'desc')->page($page, $size)->select()->toArray();
        return ['list' => array_map(fn ($row) => $this->present($row, $mine), $rows),
            'total' => $total, 'page' => $page, 'page_size' => $size];
    }

    private function present(array $row, bool $mine, bool $withCode = false): array
    {
        $status = (int) $row['status'];
        $item = [
            'goodsId' => (string) $row['product_id'], 'goodsName' => $row['product_name'], 'goodsCover' => $row['cover'],
            'specification' => $row['specification'], 'quantity' => (int) $row['quantity'],
            'unitPoints' => (int) $row['unit_points'], 'totalPoints' => (int) $row['total_points'],
        ];
        $data = [
            'orderNo' => $row['order_no'], 'status' => $status, 'statusName' => self::LABELS[$status],
            'items' => [$item], 'totalPoints' => $item['totalPoints'], 'pickupLocation' => $row['pickup_location'],
            'createTime' => $row['created_at'], 'verifiedAt' => $row['verified_at'], 'cancelledAt' => $row['cancelled_at'],
        ];
        if ($mine) {
            if ($withCode && $status === self::PENDING) {
                $data['verifyCode'] = $row['verify_code'];
            }
            return $data;
        }
        $mobile = $row['mobile'] ?? '';
        return $data + [
            'memberId' => (string) $row['member_id'], 'nickname' => $row['nickname'] ?? '已删除会员',
            'mobile' => $mobile ? substr($mobile, 0, 3) . '****' . substr($mobile, -4) : '',
            'verifier' => $row['verifier'] ?? ($row['verified_by'] ? 'ID ' . $row['verified_by'] : ''),
            'recordNo' => (string) $row['record_id'],
        ];
    }

    public function preview(mixed $code): array
    {
        $row = $this->adminQuery()->where('o.verify_code', $this->code($code))->find();
        if (!$row) {
            throw new ApiException('EXCHANGE_NOT_FOUND', '核销码无效，请重新核对', 404);
        }
        $this->requirePending($row);
        return $this->present($row, false);
    }

    public function verify(int $actor, mixed $code, mixed $no): array
    {
        return Db::transaction(function () use ($actor, $code, $no) {
            $row = Db::name(self::TABLE)->where(['verify_code' => $this->code($code), 'order_no' => $this->orderNo($no)])
                ->lock(true)->find();
            if (!$row) {
                throw new ApiException('EXCHANGE_NOT_FOUND', '核销码与订单不匹配', 404);
            }
            $this->requirePending($row);
            Db::name(self::TABLE)->where('id', $row['id'])->update([
                'status' => self::VERIFIED, 'verified_at' => Db::raw('CURRENT_TIMESTAMP'), 'verified_by' => $actor,
            ]);
            $ctx = app(AuditContext::class);
            $this->audit->write([
                'event_type' => 'points_order_verified', 'actor_user_id' => $actor, 'target_type' => 'points_order',
                'target_id' => (string) $row['id'], 'result' => 'success', 'request_id' => $ctx->requestId,
                'ip' => $ctx->ip, 'user_agent' => substr($ctx->userAgent, 0, 255), 'meta' => null,
            ]);
            return $this->present($this->adminQuery()->where('o.id', $row['id'])->find(), false);
        });
    }
}

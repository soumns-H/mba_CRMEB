<?php
declare(strict_types=1);

namespace app\system\Service;

use app\auth\Service\AuditWriter;
use app\auth\Support\AuditContext;
use app\support\ApiException;
use app\support\IntInput;
use think\facade\Db;

final class PointsProductService
{
    private const TABLE = 'marketing_points_product';

    public function __construct(private AuditWriter $audit)
    {
    }

    private function number(mixed $value, string $label, int $min = 1, int $max = PHP_INT_MAX): int
    {
        if ((!is_int($value) && !is_string($value)) || !IntInput::fits((string) $value)
            || (int) $value < $min || (int) $value > $max) {
            throw new ApiException('PRODUCT_INVALID', $label . '无效', 422);
        }
        return (int) $value;
    }

    private function text(mixed $value, int $limit): string
    {
        if (!is_string($value) || mb_strlen(trim($value)) > $limit) {
            throw new ApiException('PRODUCT_INVALID', "请输入不超过 {$limit} 个字符的文本", 422);
        }
        return trim($value);
    }

    private function thumbnail(mixed $data): ?string
    {
        if ($data === null || $data === '') {
            return null;
        }
        $prefix = 'data:image/jpeg;base64,';
        if (!is_string($data) || strlen($data) > 400000 || !str_starts_with($data, $prefix)) {
            throw new ApiException('PRODUCT_INVALID', '请重新选择商品缩略图', 422);
        }
        $bytes = base64_decode(substr($data, strlen($prefix)), true);
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        if (!$info || $info[2] !== IMAGETYPE_JPEG || min($info[0], $info[1]) < 1 || max($info[0], $info[1]) > 512) {
            throw new ApiException('PRODUCT_INVALID', '请上传有效的商品图片', 422);
        }
        if (!extension_loaded('gd')) {
            throw new ApiException('PRODUCT_IMAGE_UNAVAILABLE', '上传缩略图需要启用 PHP GD，也可填写图片链接', 503);
        }
        $image = @imagecreatefromstring($bytes);
        if (!$image) {
            throw new ApiException('PRODUCT_INVALID', '缩略图解码失败', 422);
        }
        $thumb = imagecreatetruecolor(288, 216);
        imagecopyresampled($thumb, $image, 0, 0, 0, 0, 288, 216, $info[0], $info[1]);
        ob_start();
        try {
            imagejpeg($thumb, null, 78);
            $encoded = $prefix . base64_encode(ob_get_contents());
        } finally {
            ob_end_clean();
        }
        if (strlen($encoded) > 65535 || strlen($encoded) <= strlen($prefix)) {
            throw new ApiException('PRODUCT_INVALID', '缩略图过大，请换一张图片', 422);
        }
        return $encoded;
    }

    private function fields(array $input, ?array $previous = null): array
    {
        $name = $this->text($input['name'] ?? '', 80);
        if ($name === '') {
            throw new ApiException('PRODUCT_INVALID', '请输入商品名称', 422);
        }
        $image = $this->text($input['image_url'] ?? '', 1024);
        if ($image !== '' && (!filter_var($image, FILTER_VALIDATE_URL)
            || parse_url($image, PHP_URL_SCHEME) !== 'https' || parse_url($image, PHP_URL_USER) !== null)) {
            throw new ApiException('PRODUCT_INVALID', '商品图片应为 HTTPS 地址', 422);
        }
        return [
            'name' => $name, 'image_url' => $image,
            'thumbnail' => $previous && ($input['thumbnail'] ?? '') === $previous['thumbnail']
                ? $previous['thumbnail'] : $this->thumbnail($input['thumbnail'] ?? null),
            'subtitle' => $this->text($input['subtitle'] ?? '', 100),
            'specification' => $this->text($input['specification'] ?? '', 80),
            'pickup_location' => $this->text($input['pickup_location'] ?? '', 160),
            'per_member_limit' => $this->number($input['per_member_limit'] ?? 0, '每人限兑', 0, 99999),
            'description' => $this->text($input['description'] ?? '', 1000),
            'points' => $this->number($input['points'] ?? null, '兑换积分', 1, 999999999),
            'stock' => $this->number($input['stock'] ?? null, '库存', 0, 99999999),
        ];
    }

    private function present(array $row): array
    {
        $row['id'] = (string) $row['id'];
        unset($row['deleted_at']);
        return $row;
    }

    public function search(array $params): array
    {
        $query = Db::name(self::TABLE)->whereNull('deleted_at');
        $keyword = $this->text($params['keyword'] ?? '', 80);
        if ($keyword !== '') {
            $query->whereLike('name', '%' . addcslashes($keyword, '\\%_') . '%');
        }
        if (($params['status'] ?? '') !== '') {
            $query->where('status', $this->number($params['status'], '状态', 0, 1));
        }
        $page = $this->number($params['page'] ?? 1, '页码', 1, 10000000);
        $size = $this->number($params['page_size'] ?? 20, '每页条数', 1, 100);
        $total = (int) (clone $query)->count();
        $rows = $query->order('id', 'desc')->page($page, $size)->select()->toArray();
        return ['list' => array_map([$this, 'present'], $rows), 'page' => $page, 'page_size' => $size, 'total' => $total];
    }

    public function catalog(array $params, ?string $member = null): array
    {
        $page = $this->search(['status' => 1, 'page' => $params['pageNo'] ?? 1, 'page_size' => $params['pageSize'] ?? 20]);
        $counts = $member ? $this->exchanged($member, array_column($page['list'], 'id')) : [];
        $page['list'] = array_map(static fn (array $product) => [
            'id' => $product['id'], 'name' => $product['name'], 'coverUrl' => $product['thumbnail'] ?: $product['image_url'],
            'imageUrl' => $product['image_url'], 'subTitle' => $product['subtitle'],
            'specification' => $product['specification'], 'pickupLocation' => $product['pickup_location'],
            'perMemberLimit' => $product['per_member_limit'], 'exchanged' => (int) ($counts[$product['id']] ?? 0),
            'pointsPrice' => $product['points'], 'stock' => $product['stock'], 'detail' => $product['description'],
        ], $page['list']);
        return $page;
    }

    public function exchanged(string $member, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $rows = Db::name('marketing_points_order')->where('member_id', $member)->whereIn('product_id', $ids)
            ->whereIn('status', [2, 3])->group('product_id')->fieldRaw('product_id, SUM(quantity) AS qty')->select()->toArray();
        return array_map('intval', array_column($rows, 'qty', 'product_id'));
    }

    public function detail(string $id, bool $lock = false): array
    {
        $row = Db::name(self::TABLE)->where('id', $this->number($id, '商品编号'))
            ->whereNull('deleted_at')->lock($lock)->find();
        if (!$row) {
            throw new ApiException('PRODUCT_NOT_FOUND', '商品不存在或已删除', 404);
        }
        return $this->present($row);
    }

    private function record(int $actor, string $event, string $id): void
    {
        $ctx = app(AuditContext::class);
        $this->audit->write([
            'event_type' => $event, 'actor_user_id' => $actor, 'target_type' => 'points_product',
            'target_id' => $id, 'result' => 'success', 'request_id' => $ctx->requestId,
            'ip' => $ctx->ip, 'user_agent' => substr($ctx->userAgent, 0, 255), 'meta' => null,
        ]);
    }

    public function create(int $actor, array $input): array
    {
        return Db::transaction(function () use ($actor, $input) {
            $id = (string) Db::name(self::TABLE)->insertGetId($this->fields($input));
            $this->record($actor, 'product_created', $id);
            return $this->detail($id);
        });
    }

    public function update(int $actor, string $id, array $input, bool $publishing = false): array
    {
        return Db::transaction(function () use ($actor, $id, $input, $publishing) {
            $row = $this->detail($id, true);
            if ($this->number($input['revision'] ?? null, '商品版本') !== (int) $row['revision']) {
                throw new ApiException('PRODUCT_CONFLICT', '商品已发生变化，请刷新列表后重试', 409);
            }
            if ($publishing) {
                $fields = ['status' => $this->number($input['status'] ?? null, '上下架状态', 0, 1)];
                $event = $fields['status'] ? 'product_published' : 'product_unpublished';
            } else {
                $fields = $this->fields($input + $row, $row);
                $event = 'product_updated';
            }
            $next = $fields + $row;
            if ($next['status'] && !$next['stock']) {
                throw new ApiException('PRODUCT_STOCK', '上架商品库存必须大于零，请补充库存或先下架', 409);
            }
            Db::name(self::TABLE)->where('id', $id)->update($fields + ['revision' => $row['revision'] + 1]);
            $this->record($actor, $event, $id);
            return $this->detail($id);
        });
    }

    public function delete(int $actor, string $id): void
    {
        Db::transaction(function () use ($actor, $id) {
            if ($this->detail($id, true)['status']) {
                throw new ApiException('PRODUCT_ON_SALE', '请先下架商品再删除', 409);
            }
            if (Db::name('marketing_points_order')->where(['product_id' => $id, 'status' => 2])->find()) {
                throw new ApiException('PRODUCT_PENDING', '商品有待核销订单，暂不能删除', 409);
            }
            Db::name(self::TABLE)->where('id', $id)->update(['deleted_at' => Db::raw('CURRENT_TIMESTAMP')]);
            $this->record($actor, 'product_deleted', $id);
        });
    }
}

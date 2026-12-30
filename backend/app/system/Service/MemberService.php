<?php
declare(strict_types=1);

namespace app\system\Service;

use app\auth\Service\AuditWriter;
use app\auth\Support\AuditContext;
use app\support\ApiException;
use app\support\ErrorCode;
use app\support\IntInput;
use app\system\Repository\MemberRepository;
use think\facade\Db;

final class MemberService
{
    public function __construct(
        private MemberRepository $members,
        private AuditWriter $audit,
        private AuditContext $context
    ) {
    }

    public function search(array $query): array
    {
        $keyword = $this->text($query['keyword'] ?? '', '关键词', 128);
        $status = $query['status'] ?? '';
        if (!in_array($status, ['', '0', '1', 0, 1], true)) {
            throw $this->invalid('会员状态无效');
        }
        $page = $this->positive($query['page'] ?? 1);
        $size = $this->positive($query['page_size'] ?? 20);
        if ($size > 100 || !IntInput::offsetFits($page, $size)) {
            throw $this->invalid('分页参数超出范围');
        }
        $result = $this->members->search($keyword, $status === '' ? null : (int) $status, $page, $size);
        $tiers = MemberLevels::catalog();
        $totals = MemberLevels::totals(array_column($result['list'], 'id'));
        $result['list'] = array_map(function (array $row) use ($totals, $tiers): array {
            $member = $this->present($row) + MemberLevels::progress((int) ($totals[$row['id']]['earned'] ?? 0), $tiers);
            $phone = $member['mobile'];
            $openid = $member['openid'];
            $member['mobile'] = $phone === '' ? '' : substr($phone, 0, 3) . '****' . substr($phone, -4);
            $member['openid'] = strlen($openid) > 12 ? substr($openid, 0, 6) . '…' . substr($openid, -4) : $openid;
            unset($member['remark'], $member['updated_at']);
            return $member;
        }, $result['list']);
        return $result + ['page' => $page, 'page_size' => $size];
    }

    public function detail(string $id): array
    {
        return $this->load($this->positive($id), false);
    }

    public function create(int $actor, array $input): array
    {
        $fields = $this->fields($input);
        return $this->transaction(function () use ($actor, $fields) {
            $id = $this->members->insert($fields);
            $this->record($actor, 'member_created', $id);
            return $this->load($id, false);
        });
    }

    public function update(int $actor, string $id, array $input): array
    {
        $key = $this->positive($id);
        return $this->transaction(function () use ($actor, $key, $input) {
            $before = $this->load($key, true);
            $changes = array_diff_assoc($this->fields($input + $before), $before);
            if (!$changes) {
                return $before;
            }
            $this->members->update($key, $changes);
            $this->record($actor, 'member_updated', $key, array_keys($changes));
            return $this->load($key, false);
        });
    }

    public function delete(int $actor, string $id): void
    {
        $key = $this->positive($id);
        $this->transaction(function () use ($actor, $key) {
            $this->load($key, true);
            if (Db::name('marketing_points_order')->where(['member_id' => $key, 'status' => 2])->find()) {
                throw new ApiException('MEMBER_HAS_ORDERS', '会员有待核销订单，请先完成核销或由会员取消兑换', 409);
            }
            $this->members->delete($key);
            $this->record($actor, 'member_deleted', $key);
        });
    }

    private function load(int $id, bool $lock): array
    {
        $row = $this->members->find($id, $lock);
        if (!$row) {
            throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '会员不存在或已删除', 404);
        }
        return $this->present($row) + MemberLevels::forMember($id);
    }

    private function present(array $row): array
    {
        return [
            'id' => (string) $row['id'], 'nickname' => $row['nickname'], 'avatar' => $row['avatar'] ?? '',
            'points' => (int) $row['points'], 'mobile' => $row['mobile'] ?? '', 'openid' => $row['openid'] ?? '',
            'status' => (int) $row['status'], 'remark' => $row['remark'],
            'created_at' => $row['created_at'], 'updated_at' => $row['updated_at'],
        ];
    }

    private function fields(array $input): array
    {
        $nickname = $this->text($input['nickname'] ?? '', '昵称', 64);
        $mobile = $this->text($input['mobile'] ?? '', '手机号', 16);
        $openid = $this->text($input['openid'] ?? '', '微信 OpenID', 128);
        $remark = $this->text($input['remark'] ?? '', '备注', 255);
        $status = array_key_exists('status', $input) ? $input['status'] : 1;
        if ($nickname === '') {
            throw $this->invalid('请填写会员昵称');
        }
        if ($mobile === '' && $openid === '') {
            throw $this->invalid('手机号和微信 OpenID 至少填写一项');
        }
        if ($mobile !== '' && !preg_match('/^1[3-9][0-9]{9}$/D', $mobile)) {
            throw $this->invalid('请输入正确的 11 位手机号');
        }
        if ($openid !== '' && !preg_match('/^[A-Za-z0-9_-]+$/D', $openid)) {
            throw $this->invalid('微信 OpenID 仅支持字母、数字、下划线和连字符');
        }
        if (!in_array($status, [0, 1], true)) {
            throw $this->invalid('会员状态无效');
        }
        // 可空唯一列用 NULL 表示未关联，允许多个会员暂未绑定同一类标识。
        return [
            'nickname' => $nickname, 'mobile' => $mobile === '' ? null : $mobile,
            'openid' => $openid === '' ? null : $openid, 'status' => $status, 'remark' => $remark,
        ];
    }

    private function text(mixed $value, string $label, int $limit): string
    {
        if (!is_string($value) || mb_strlen(trim($value)) > $limit) {
            throw $this->invalid("{$label}需为不超过 {$limit} 个字符的文本");
        }
        return trim($value);
    }

    private function positive(mixed $value): int
    {
        if ((!is_string($value) && !is_int($value)) || !IntInput::fits((string) $value) || (int) $value < 1) {
            throw $this->invalid('会员 ID 或分页参数无效');
        }
        return (int) $value;
    }

    private function invalid(string $message): ApiException
    {
        return new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, $message, 422);
    }

    private function transaction(callable $action): mixed
    {
        try {
            return Db::transaction($action);
        } catch (ApiException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            if (str_contains($message, '1062') && str_contains($message, 'uk_member_')) {
                $field = str_contains($message, 'uk_member_mobile') ? '手机号' : '微信 OpenID';
                throw new ApiException(ErrorCode::COMMON_CONFLICT, $field . '已关联其他会员', 409);
            }
            throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '会员操作失败，请稍后重试', 503, null, $e);
        }
    }

    private function record(int $actor, string $event, int $id, array $changes = []): void
    {
        $this->audit->write([
            'event_type' => $event, 'actor_user_id' => $actor, 'target_type' => 'member',
            'target_id' => (string) $id, 'result' => 'success', 'request_id' => $this->context->requestId,
            'ip' => $this->context->ip, 'user_agent' => substr($this->context->userAgent, 0, 255),
            'meta' => $changes ? json_encode(['changed_fields' => implode(',', $changes)]) : null,
        ]);
    }
}

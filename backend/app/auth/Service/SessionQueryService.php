<?php
declare(strict_types=1);

namespace app\auth\Service;

use app\auth\Repository\SessionRepository;
use app\support\ApiException;
use app\support\ErrorCode;
use app\support\IntInput;

/** 管理员 Session 列表：只读查询与参数校验。 */
final class SessionQueryService
{
    private const STATUSES = ['active', 'revoked', 'expired', 'all'];

    public function __construct(private SessionRepository $repo)
    {
    }

    /**
     * @param array<string,mixed> $query
     * @return array{list:array<int,array<string,mixed>>,total:int,page:int,page_size:int}
     */
    public function query(array $query): array
    {
        $status = $query['status'] ?? 'active';
        if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
            throw $this->invalid('status 非法');
        }

        $keyword = $query['keyword'] ?? null;
        if ($keyword !== null && !is_string($keyword)) {
            throw $this->invalid('keyword 必须是字符串');
        }
        if (is_string($keyword)) {
            $keyword = trim($keyword);
            if ($keyword === '') {
                $keyword = null;
            } elseif (mb_strlen($keyword) > 64) {
                throw $this->invalid('keyword 不得超过 64 字符');
            }
        }

        $page = $this->positiveInt($query['page'] ?? null, 1, 'page');
        $pageSize = $this->positiveInt($query['page_size'] ?? null, 20, 'page_size');
        if ($pageSize > 100) {
            throw $this->invalid('page_size 不得超过 100');
        }
        if (!IntInput::offsetFits($page, $pageSize)) {
            throw $this->invalid('分页偏移量超出整数范围');
        }

        $result = $this->repo->searchAdmin($keyword, $status, $page, $pageSize);
        $list = array_map(fn (array $row): array => $this->mapRow($row), $result['rows']);

        return ['list' => $list, 'total' => $result['total'], 'page' => $page, 'page_size' => $pageSize];
    }

    private function positiveInt(mixed $value, int $default, string $field): int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        if (!is_string($value) || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1 || !IntInput::fits($value)) {
            throw $this->invalid($field . ' 必须为正整数且在整数范围内');
        }
        return (int) $value;
    }

    /** @param array<string,mixed> $row */
    private function mapRow(array $row): array
    {
        return [
            'id'                  => (string) $row['id'],
            'user_id'             => (string) $row['user_id'],
            'username'            => $row['username'] === null ? null : (string) $row['username'],
            'nickname'            => $row['nickname'] === null ? null : (string) $row['nickname'],
            'status'              => (string) $row['status'],
            'login_ip'            => (string) $row['login_ip'],
            'user_agent'          => (string) $row['user_agent'],
            'device_label'        => (string) $row['device_label'],
            'created_at'          => $this->iso($row['created_at']),
            'last_seen_at'        => $this->iso($row['last_seen_at']),
            'absolute_expires_at' => $this->iso($row['absolute_expires_at']),
            'ended_at'            => $row['ended_at'] === null ? null : $this->iso($row['ended_at']),
            'end_reason'          => $row['end_reason'] === null ? null : (string) $row['end_reason'],
        ];
    }

    private function iso(mixed $value): string
    {
        return str_replace(' ', 'T', (string) $value) . 'Z';
    }

    private function invalid(string $message): ApiException
    {
        return new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, $message, 422);
    }
}

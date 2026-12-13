<?php

namespace app\auth\Service;

use app\auth\Repository\AuditRepository;
use app\support\ApiException;
use app\support\ErrorCode;
use app\support\IntInput;

/**
 * 审计查询（T04 §7.7 / §10.3）。
 * 参数校验 → 查询 → 映射契约字段 → 写 audit_read（B 类，失败不影响响应）。
 */
final class AuditQueryService
{
    private const MAX_SPAN_DAYS = 90;

    public function __construct(
        private AuditRepository $repo,
        private AuditWriter $audit
    ) {
    }

    /**
     * @param array<string,mixed> $query
     * @return array{list:array,total:int,page:int,page_size:int}
     */
    public function query(array $query, int $actorId, string $requestId, string $ip, string $ua): array
    {
        [$from, $to, $filters, $page, $pageSize] = $this->validate($query);

        $result = $this->repo->search($filters, $page, $pageSize);
        $list = array_map(fn (array $row): array => $this->mapRow($row), $result['rows']);

        $this->writeAuditRead(
            $actorId,
            $from,
            $to,
            $filters['event_type'] ?? null,
            $page,
            $pageSize,
            count($list),
            $requestId,
            $ip,
            $ua
        );

        return ['list' => $list, 'total' => $result['total'], 'page' => $page, 'page_size' => $pageSize];
    }

    /** @return array{0:string,1:string,2:array<string,mixed>,3:int,4:int} */
    private function validate(array $q): array
    {
        $utc = new \DateTimeZone('UTC');
        $now = new \DateTimeImmutable('now', $utc);

        $from = $this->parseTime($q['from'] ?? null, $utc);
        $to = $this->parseTime($q['to'] ?? null, $utc);

        if ($from === null && $to === null) {
            $to = $now;
            $from = $now->modify('-7 days');
        } elseif ($from === null) {
            $from = $to->modify('-7 days');
        } elseif ($to === null) {
            $to = $now;
        }

        if ($from > $to) {
            throw $this->invalid('from 必须小于或等于 to');
        }
        if ($from->getTimestamp() < $to->getTimestamp() - self::MAX_SPAN_DAYS * 86400) {
            throw $this->invalid('查询跨度不得超过 90 天');
        }

        $filters = [
            'from' => $from->format('Y-m-d H:i:s'),
            'to'   => $to->format('Y-m-d H:i:s'),
        ];

        $eventType = $this->scalarString($q['event_type'] ?? null);
        if ($eventType !== null) {
            if (preg_match('/^[a-z0-9_]{1,48}$/', $eventType) !== 1) {
                throw $this->invalid('event_type 非法');
            }
            $filters['event_type'] = $eventType;
        }

        $actor = $this->scalarString($q['actor_user_id'] ?? null);
        if ($actor !== null) {
            if (preg_match('/^[1-9][0-9]{0,19}$/', $actor) !== 1 || !IntInput::fits($actor)) {
                throw $this->invalid('actor_user_id 非法');
            }
            $filters['actor_user_id'] = (int) $actor;
        }

        $requestId = $this->scalarString($q['request_id'] ?? null);
        if ($requestId !== null) {
            if (preg_match('/^[A-Za-z0-9_-]{8,64}$/', $requestId) !== 1) {
                throw $this->invalid('request_id 非法');
            }
            $filters['request_id'] = $requestId;
        }

        $page = $this->positiveInt($q['page'] ?? null, 1);
        $pageSize = $this->positiveInt($q['page_size'] ?? null, 20);
        if ($pageSize > 100) {
            throw $this->invalid('page_size 不得超过 100');
        }
        if (!IntInput::offsetFits($page, $pageSize)) {
            throw $this->invalid('分页偏移量超出整数范围');
        }

        return [$filters['from'], $filters['to'], $filters, $page, $pageSize];
    }

    private function parseTime(mixed $value, \DateTimeZone $utc): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw $this->invalid('时间参数必须是字符串');
        }

        // 严格 ISO-8601：YYYY-MM-DDTHH:MM:SS[.ffffff](Z|±HH:MM)
        $pattern = '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/';
        if (preg_match($pattern, $value, $m) !== 1) {
            throw $this->invalid('时间格式必须为 ISO-8601');
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw $this->invalid('时间日历非法');
        }
        if ((int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59) {
            throw $this->invalid('时间格式非法');
        }

        try {
            $dt = new \DateTimeImmutable($value);
        } catch (\Throwable $e) {
            throw $this->invalid('时间格式非法');
        }

        return $dt->setTimezone($utc);
    }

    private function scalarString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw $this->invalid('参数必须是字符串');
        }
        return $value;
    }

    private function positiveInt(mixed $value, int $default): int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        if (!is_string($value) || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1 || !IntInput::fits($value)) {
            throw $this->invalid('分页参数非法');
        }
        $n = (int) $value;
        if ($n < 1) {
            throw $this->invalid('分页参数必须为正整数');
        }
        return $n;
    }

    private function invalid(string $message): ApiException
    {
        return new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, $message, 422);
    }

    /** @param array<string,mixed> $row */
    private function mapRow(array $row): array
    {
        $meta = null;
        $rawMeta = $row['meta'] ?? null;
        if (is_string($rawMeta) && $rawMeta !== '') {
            $decoded = json_decode($rawMeta);
            $meta = is_object($decoded) ? $decoded : null;
        }

        return [
            'id'            => (string) $row['id'],
            'event_type'    => (string) $row['event_type'],
            'actor_user_id' => $row['actor_user_id'] === null ? null : (string) $row['actor_user_id'],
            'target_type'   => (string) $row['target_type'],
            'target_id'     => (string) $row['target_id'],
            'result'        => (string) $row['result'],
            'request_id'    => (string) $row['request_id'],
            'ip'            => (string) $row['ip'],
            'created_at'    => $this->iso((string) $row['created_at']),
            'meta'          => $meta,
        ];
    }

    private function iso(string $dbTime): string
    {
        $ts = strtotime($dbTime . ' UTC');
        return $ts === false ? '' : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    private function writeAuditRead(
        int $actorId,
        string $from,
        string $to,
        ?string $eventType,
        int $page,
        int $pageSize,
        int $resultCount,
        string $requestId,
        string $ip,
        string $ua
    ): void {
        $meta = [
            'query_from'  => $from,
            'query_to'    => $to,
            'page'        => $page,
            'page_size'   => $pageSize,
            'result_count' => $resultCount,
        ];
        if ($eventType !== null) {
            $meta['query_event_type'] = $eventType;
        }

        try {
            $this->audit->writeDetached([
                'event_type'    => 'audit_read',
                'actor_user_id' => $actorId,
                'target_type'   => 'api_resource',
                'target_id'     => 'sys.audit.read',
                'result'        => 'success',
                'request_id'    => $requestId,
                'ip'            => $ip,
                'user_agent'    => substr($ua, 0, 255),
                'meta'          => json_encode($meta, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $ignored) {
            // B 类审计失败不得阻断查询响应
        }
    }
}

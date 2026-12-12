<?php

namespace app\auth\Service;

use app\auth\Repository\AuditRepository;
use app\auth\Support\AuditEventValidator;
use app\support\ApiException;
use app\support\ErrorCode;
use think\facade\Db;

/** 审计写入：A 类同事务、B 类独立事务；事件/meta 统一经 AuditEventValidator 校验。 */
final class AuditWriter
{
    public function __construct(
        private AuditRepository $repo,
        private AuditEventValidator $validator
    ) {
    }

    /** 与调用方业务事务同生共死；失败由调用方回滚。 */
    public function write(array $row): void
    {
        $row['meta'] = $this->validator->normalize(
            (string) ($row['event_type'] ?? ''),
            isset($row['meta']) ? (string) $row['meta'] : null
        );
        $this->repo->insert($row);
    }

    /** 独立事务；B 类非法 meta 降级为 meta_rejected，其它失败 503（不降级放行）。 */
    public function writeDetached(array $row): void
    {
        $eventType = (string) ($row['event_type'] ?? '');
        try {
            $row['meta'] = $this->validator->normalize($eventType, isset($row['meta']) ? (string) $row['meta'] : null);
        } catch (ApiException $e) {
            if (!AuditEventValidator::isClassB($eventType)) {
                throw $e;
            }
            $row['meta'] = json_encode(['reason' => 'meta_rejected'], JSON_UNESCAPED_UNICODE);
        }

        Db::startTrans();
        try {
            $this->repo->insert($row);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '审计写入失败', 503);
        }
    }
}

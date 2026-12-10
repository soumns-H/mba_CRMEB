<?php

namespace app\auth\Service;

use app\auth\Repository\AuditRepository;
use app\support\ApiException;
use app\support\ErrorCode;
use think\facade\Db;

/** 审计写入：A 类同事务、B 类独立事务。 */
final class AuditWriter
{
    public function __construct(private AuditRepository $repo)
    {
    }

    /** 与调用方业务事务同生共死；失败由调用方回滚。 */
    public function write(array $row): void
    {
        $this->repo->insert($row);
    }

    /** 独立事务；失败即 503（不降级放行）。 */
    public function writeDetached(array $row): void
    {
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
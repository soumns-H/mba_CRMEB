<?php

namespace app\auth\Service;

use app\auth\Repository\PendingOpRepository;
use app\auth\Repository\RuntimeStateRepository;
use app\auth\Support\Clock;
use app\support\ApiException;
use app\support\ErrorCode;
use think\facade\Db;

/** 数据库持久熔断（T04 §7.5）。 */
final class Breaker
{
    public function __construct(
        private RuntimeStateRepository $state,
        private PendingOpRepository $pending,
        private Clock $clock
    ) {
    }

    public function assertHealthy(): void
    {
        try {
            $row = $this->state->get();
            if ($row === null || $row['state'] !== 'healthy') {
                throw $this->unavailable();
            }
            if ($this->pending->count() > 0) {
                throw $this->unavailable();
            }
        } catch (ApiException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw $this->unavailable();
        }
    }

    /** 短事务：先登记意图，再置 tripped。 */
    public function trip(array $op): void
    {
        Db::startTrans();
        try {
            $this->pending->insert($op);
            $this->state->setTripped(gmdate('Y-m-d H:i:s', $this->clock->now()));
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $this->unavailable();
        }
    }

    public function pendingCount(): int
    {
        return $this->pending->count();
    }

    /** 条件满足才解除；返回是否解除。 */
    public function tryRelease(): bool
    {
        Db::startTrans();
        try {
            $row = $this->state->get(true);
            if ($row === null) {
                Db::rollback();
                return false;
            }
            if ($row['state'] === 'healthy') {
                Db::commit();
                return true;
            }
            if ($this->pending->count() > 0) {
                Db::rollback();
                return false;
            }
            $cooldown = (int) config('auth.breaker_cooldown');
            $trippedAt = $row['tripped_at'] !== null ? strtotime($row['tripped_at'] . ' UTC') : 0;
            if ($this->clock->now() < $trippedAt + $cooldown) {
                Db::rollback();
                return false;
            }
            $this->state->setHealthy();
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            return false;
        }
    }

    private function unavailable(): ApiException
    {
        return new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '认证服务暂时不可用', 503);
    }
}
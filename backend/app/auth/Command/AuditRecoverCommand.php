<?php

namespace app\auth\Command;

use app\auth\Repository\AuditRepository;
use app\auth\Repository\PendingOpRepository;
use app\auth\Repository\SessionRepository;
use app\auth\Service\Breaker;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Db;

/** 排空 pending 并按条件解除熔断（幂等）。 */
final class AuditRecoverCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('auth:audit-recover')->setDescription('Recover pending auth operations and release breaker');
    }

    protected function execute(Input $input, Output $output): int
    {
        $pending = app(PendingOpRepository::class);
        $audit = app(AuditRepository::class);
        $sessions = app(SessionRepository::class);

        $rows = $pending->all();
        $recovered = 0;
        $failed = 0;

        foreach ($rows as $row) {
            Db::startTrans();
            try {
                $op = $pending->lockOp((string) $row['operation_id']);
                if ($op === null) {
                    Db::commit();
                    continue;
                }

                if ($audit->byOperation((string) $op['operation_id']) === null) {
                    $session = $sessions->findById((string) $op['session_id']);
                    if ($session !== null && $session['status'] === 'active') {
                        $sessions->revoke(
                            (string) $op['session_id'],
                            (string) $op['end_reason'],
                            gmdate('Y-m-d H:i:s')
                        );
                    }
                    $audit->insert([
                        'event_type'    => (string) $op['event_type'],
                        'actor_user_id' => $op['actor_user_id'] !== null ? (int) $op['actor_user_id'] : (int) $op['user_id'],
                        'target_type'   => 'session',
                        'target_id'     => (string) $op['session_id'],
                        'result'        => 'failure',
                        'request_id'    => (string) $op['request_id'],
                        'operation_id'  => (string) $op['operation_id'],
                        'ip'            => '',
                        'user_agent'    => '',
                        'meta'          => json_encode(['recovered' => true], JSON_UNESCAPED_UNICODE),
                    ]);
                }

                $pending->delete((string) $op['operation_id']);
                Db::commit();
                $recovered++;
            } catch (\Throwable $e) {
                Db::rollback();
                $failed++;
                $output->writeln('<error>failed: ' . $row['operation_id'] . ' ' . $e->getMessage() . '</error>');
            }
        }

        $released = app(Breaker::class)->tryRelease();
        $output->writeln("recovered={$recovered} failed={$failed} released=" . ($released ? 'yes' : 'no'));

        return ($failed === 0 && $released) ? 0 : 1;
    }
}

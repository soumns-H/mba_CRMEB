<?php
declare(strict_types=1);

use think\facade\Db;

/** 单次 Seeder 批次尝试的上下文（候选密码与普通消息分离）。 */
final class SeedContext
{
    public ?string $candidatePassword = null;
    public string $passwordSource = 'none'; // none|env|random
    public bool $adminCreated = false;
}

/** Seeder 整批事务协调器：唯一事务所有者、错误码识别、一次整批重试、提交后输出。 */
final class SeederBatchRunner
{
    /** @var callable|null 测试用 TTY 探测器 */
    private static $terminalDetector = null;

    public static function setTerminalDetector(?callable $detector): void
    {
        self::$terminalDetector = $detector;
    }

    public static function stdoutIsInteractive(): bool
    {
        if (self::$terminalDetector !== null) {
            return (bool) (self::$terminalDetector)();
        }
        return defined('STDOUT') && function_exists('stream_isatty') && stream_isatty(STDOUT);
    }

    /**
     * 完整初始化：7 个 Seeder 共用一个顶层事务。
     * @param object[] $seeders 需实现 execute(SeedContext): array
     */
    public static function runBatch(array $seeders, ?callable $writer = null): void
    {
        self::run($seeders, $writer);
    }

    public static function runSingle(object $seeder, ?callable $writer = null): void
    {
        self::run([$seeder], $writer);
    }

    /**
     * @param object[] $seeders
     */
    private static function run(array $seeders, ?callable $writer): void
    {
        $attempt = 1;
        while (true) {
            $context = new SeedContext();
            $messages = [];
            $committed = false;

            try {
                Db::startTrans();
                foreach ($seeders as $seeder) {
                    if (!method_exists($seeder, 'executeSteps')) {
                        throw new RuntimeException('Seeder 缺少 executeSteps(): ' . get_class($seeder));
                    }
                    $result = $seeder->executeSteps($context);
                    if (is_array($result)) {
                        foreach ($result as $line) {
                            $messages[] = (string) $line;
                        }
                    }
                }
                Db::commit();
                $committed = true;
            } catch (Throwable $e) {
                $recovered = self::rollbackAndNormalize();
                $code = seederMysqlErrorCode($e);

                if ($recovered && $attempt === 1 && in_array($code, [1062, 1213], true)) {
                    $attempt = 2;
                    // 丢弃 messages 与候选密码（新 context），从第一个 Seeder 重跑
                    continue;
                }
                throw $e;
            }

            if (!$committed) {
                throw new RuntimeException('Seeder 事务状态异常：未提交也未抛出异常');
            }

            // 输出阶段：物理上位于事务 try/catch 之外；失败不回滚、不重试
            self::flush($messages, $context, $writer);
            return;
        }
    }

    /** @return bool 事务状态是否已恢复干净，可用于重试 */
    private static function rollbackAndNormalize(): bool
    {
        try {
            Db::rollback();
        } catch (Throwable $e) {
            return false;
        }

        try {
            $pdo = Db::connect()->getPdo();
            if ($pdo->inTransaction()) {
                Db::rollback();
            }
            if ($pdo->inTransaction()) {
                return false;
            }
        } catch (Throwable $e) {
            return false;
        }
        return true;
    }

    /** @param string[] $messages */
    private static function flush(array $messages, SeedContext $context, ?callable $writer): void
    {
        $writer ??= static function (string $text): int|false {
            return defined('STDOUT') ? fwrite(STDOUT, $text) : false;
        };

        $buffer = implode(PHP_EOL, $messages);
        if ($buffer !== '') {
            $buffer .= PHP_EOL;
            if (self::writeAll($writer, $buffer) === false) {
                throw new RuntimeException(self::outputFailureMessage($context));
            }
        }

        if ($context->candidatePassword !== null && $context->adminCreated) {
            $secret = '[admin] initial password: ' . $context->candidatePassword . PHP_EOL;
            if (self::writeAll($writer, $secret) === false) {
                throw new RuntimeException(self::outputFailureMessage($context));
            }
        }
    }

    /** 检测 fwrite 返回 false / 部分写入；返回 false 表示失败。 */
    private static function writeAll(callable $writer, string $text): bool
    {
        $offset = 0;
        $length = strlen($text);
        while ($offset < $length) {
            $chunk = substr($text, $offset);
            $written = $writer($chunk);
            if ($written === false || !is_int($written) || $written <= 0) {
                return false;
            }
            $offset += $written;
        }
        return true;
    }

    private static function outputFailureMessage(SeedContext $context): string
    {
        if ($context->passwordSource === 'random' && $context->adminCreated) {
            return '管理员已创建，但初始密码输出失败；初始密码无法再次获取，请走管理员密码重置流程。';
        }
        if ($context->passwordSource === 'env') {
            return '初始化已提交，但输出失败；环境变量提供的密码请从配置来源获取。';
        }
        return '初始化已提交，但普通输出失败；请核对初始化状态。';
    }
}

/** 从 ThinkORM 包装异常/原生 PDO 异常链中识别 MySQL 驱动错误码。 */
function seederMysqlErrorCode(Throwable $e): ?int
{
    $retryable = [1062, 1213, 1205];
    $current = $e;
    while ($current !== null) {
        if (method_exists($current, 'getData')) {
            try {
                $data = $current->getData();
                $code = $data['PDO Error Info']['Driver Error Code'] ?? null;
                if ($code !== null && is_numeric($code) && in_array((int) $code, $retryable, true)) {
                    return (int) $code;
                }
            } catch (Throwable $ignored) {
                // 包装异常结构异常：继续尝试异常链
            }
        }

        if ($current instanceof \PDOException && isset($current->errorInfo[1])) {
            $code = (int) $current->errorInfo[1];
            if (in_array($code, $retryable, true)) {
                return $code;
            }
        }

        $code = (int) $current->getCode();
        if (in_array($code, $retryable, true) && $current instanceof \PDOException) {
            return $code;
        }

        $current = $current->getPrevious();
    }
    return null;
}

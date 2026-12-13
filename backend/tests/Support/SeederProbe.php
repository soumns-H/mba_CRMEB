<?php
declare(strict_types=1);

/** 测试用 Seeder 探针：包装闭包，供 SeederBatchRunner 调用。 */
final class SeederProbe
{
    public int $runs = 0;

    /** @param callable(SeedContext): array $body */
    public function __construct(private $body)
    {
    }

    public function executeSteps(SeedContext $ctx): array
    {
        $this->runs++;
        return ($this->body)($ctx);
    }
}

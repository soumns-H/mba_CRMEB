<?php

namespace app\auth\Command;

use app\auth\Support\KeyStore;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/** 生成 RSA-3072 密钥并原子更新 registry（安全规则见 KeyStore）。 */
final class KeyGenerateCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('auth:keygen')
            ->addOption('kid', null, Option::VALUE_REQUIRED, 'key id')
            ->setDescription('Generate RSA-3072 key and register it');
    }

    protected function execute(Input $input, Output $output): int
    {
        $kid = (string) ($input->getOption('kid') ?: 'k' . gmdate('YmdHis'));

        try {
            $result = (new KeyStore())->generate(
                $kid,
                (string) config('jwt.key_dir'),
                (string) config('jwt.registry')
            );
        } catch (\Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return 1;
        }

        $output->writeln('created kid=' . $result['kid']);
        return 0;
    }
}

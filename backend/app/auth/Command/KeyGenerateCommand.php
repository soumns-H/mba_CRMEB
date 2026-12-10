<?php

namespace app\auth\Command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/** 生成 RSA-3072 密钥并更新 registry（旧 signing 自动降为 verify_only）。 */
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
        $dir = rtrim((string) config('jwt.key_dir'), '/\\');
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            $output->writeln('<error>无法创建密钥目录</error>');
            return 1;
        }

        $conf = (string) (getenv('OPENSSL_CONF') ?: '');
        if ($conf === '' || !is_file($conf)) {
            $guess = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'extras'
                . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf';
            if (is_file($guess)) {
                $conf = $guess;
            }
        }

        $opts = [
            'private_key_bits' => 3072,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        if ($conf !== '' && is_file($conf)) {
            $opts['config'] = $conf;
        }

        $res = openssl_pkey_new($opts);
        if ($res === false || !openssl_pkey_export($res, $private, null, $opts)) {
            $output->writeln('<error>密钥生成失败</error>');
            return 1;
        }
        $public = (string) openssl_pkey_get_details($res)['key'];

        $privFile = $kid . '.key.pem';
        $pubFile = $kid . '.pub.pem';
        file_put_contents($dir . '/' . $privFile, $private);
        file_put_contents($dir . '/' . $pubFile, $public);
        @chmod($dir . '/' . $privFile, 0600);
        @chmod($dir . '/' . $pubFile, 0644);

        $registryFile = (string) config('jwt.registry');
        $data = is_file($registryFile)
            ? json_decode((string) file_get_contents($registryFile), true)
            : ['keys' => []];
        if (!is_array($data) || !isset($data['keys'])) {
            $data = ['keys' => []];
        }

        foreach ($data['keys'] as $idx => $item) {
            if (($item['status'] ?? '') === 'signing') {
                $data['keys'][$idx]['status'] = 'verify_only';
            }
        }

        $data['keys'][] = [
            'kid'         => $kid,
            'status'      => 'signing',
            'public_key'  => $pubFile,
            'private_key' => $privFile,
            'bits'        => 3072,
            'not_before'  => gmdate('Y-m-d\TH:i:s\Z'),
            'not_after'   => gmdate('Y-m-d\TH:i:s\Z', time() + 15552000),
        ];

        file_put_contents(
            $registryFile,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
        @chmod($registryFile, 0644);

        $output->writeln("created kid={$kid}");
        return 0;
    }
}

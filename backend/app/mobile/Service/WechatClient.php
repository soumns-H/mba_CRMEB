<?php
declare(strict_types=1);

namespace app\mobile\Service;

use app\support\ApiException;

class WechatClient
{
    public function openid(string $code): string
    {
        $appid = (string) config('wechat.app_id');
        $secret = (string) config('wechat.secret');
        if ($appid === '' || $secret === '') {
            throw new ApiException('WECHAT_NOT_CONFIGURED', '微信小程序登录尚未配置', 503);
        }

        $query = http_build_query([
            'appid' => $appid, 'secret' => $secret, 'js_code' => $code,
            'grant_type' => 'authorization_code',
        ], '', '&', PHP_QUERY_RFC3986);
        $result = $this->exchange($query);
        $error = (int) ($result['errcode'] ?? 0);
        if (in_array($error, [40029, 40163], true)) {
            throw new ApiException('WECHAT_CODE_INVALID', '微信登录凭证无效或已过期，请重试', 401);
        }
        if (in_array($error, [40013, 40125], true)) {
            throw new ApiException('WECHAT_CREDENTIALS_INVALID', '微信小程序配置无效，请联系管理员', 503);
        }
        if ($error === 45011) {
            throw new ApiException('WECHAT_BUSY', '微信登录过于频繁，请稍后重试', 429);
        }
        $id = $result['openid'] ?? null;
        if ($error !== 0 || !is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $id)) {
            throw new ApiException('WECHAT_UNAVAILABLE', '微信登录暂不可用，请稍后重试', 502);
        }
        // 仅使用微信返回的 OpenID，session_key 不下发、不入库。
        return $id;
    }

    protected function exchange(string $query): array
    {
        $ch = curl_init('https://api.weixin.qq.com/sns/jscode2session?' . $query);
        // Windows 的 PHP/OpenSSL 常未自带 CA 文件。沿用系统信任链，显式配置的 CA 优先。
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA') && !ini_get('curl.cainfo')) {
            curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => (int) config('wechat.timeout'),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $result = is_string($body) ? json_decode($body, true) : null;
        if ($status !== 200 || !is_array($result)) {
            throw new ApiException('WECHAT_UNAVAILABLE', '微信服务连接失败，请稍后重试', 502);
        }
        return $result;
    }
}

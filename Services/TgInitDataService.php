<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Exception\BusinessException;

/**
 * Telegram Mini App initData 验签（官方契约）：
 * secret = HMAC_SHA256(botToken, "WebAppData")；hash = HMAC_SHA256(dataCheckString, secret)，
 * dataCheckString 为去除 hash 后按键名排序的 "k=v" 换行拼接；auth_date 防重放。
 */
final class TgInitDataService
{
    public const MAX_AGE = 86400;

    /**
     * @return array 解码后的 Telegram user 对象（含 id/first_name/username 等）
     */
    public function verify(string $initData, string $botToken, int $maxAge = self::MAX_AGE): array
    {
        if ($initData === '') {
            throw new BusinessException('uub_sms_initdata_missing', 7);
        }
        if ($botToken === '') {
            throw new BusinessException('uub_sms_bot_token_missing', 7);
        }
        /* 经真实数据验证的算法（与 tgWebValid 库一致）：
           1) 逐对切分后值 rawurldecode 参与签名串（官方文档示例的"保持编码"写法实测不匹配）
           2) secret = HMAC_SHA256(key="WebAppData", data=botToken)——注意与文档字面顺序相反
           3) 签名串保留 signature 字段、仅排除 hash，按 key 排序以 \n 连接 */
        $params = [];
        foreach (explode('&', $initData) as $pair) {
            $pos = strpos($pair, '=');
            if ($pos === false) {
                continue;
            }
            $params[substr($pair, 0, $pos)] = rawurldecode(substr($pair, $pos + 1));
        }
        $hash = (string)($params['hash'] ?? '');
        unset($params['hash']);
        if (strlen($hash) !== 64) {
            throw new BusinessException('uub_sms_initdata_invalid', 7);
        }
        ksort($params);
        $pairs = [];
        foreach ($params as $key => $value) {
            $pairs[] = $key . '=' . $value;
        }
        $secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);
        $calculated = hash_hmac('sha256', implode("\n", $pairs), $secretKey);
        if (!hash_equals($calculated, $hash)) {
            throw new BusinessException('uub_sms_initdata_mismatch', 7);
        }
        $authDate = (int)($params['auth_date'] ?? 0);
        if ($maxAge > 0 && $authDate > 0 && time() - $authDate > $maxAge) {
            throw new BusinessException('uub_sms_initdata_expired', 7);
        }
        $user = json_decode((string)($params['user'] ?? ''), true);
        if (!is_array($user) || (int)($user['id'] ?? 0) <= 0) {
            throw new BusinessException('uub_sms_initdata_invalid', 7);
        }
        return $user;
    }
}

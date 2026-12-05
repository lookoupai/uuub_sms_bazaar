<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Framework\Exception\BusinessException;
use Framework\Utils\FileHelper;

/**
 * 供需撮合业务配置：品类开关、审核模式、时效、禁止/灰色品类、命令权限与防刷参数。
 * 持久化为插件目录 config/sms.php（0600），写入采用锁 + 备份 + 临时文件原子替换
 * （模式对齐 uuub_ai_hub / well_cloud_storage 的既有实现）。
 */
final class SmsBazaarSettingsService
{
    use StatefulTrait;

    public const TRADE_TYPES = ['sms', 'account', 'mixed', 'other', 'email'];
    public const GRAY_LEVELS = ['allow', 'review', 'ban'];

    /** @var Container */
    private $container;

    /** @var array|null 进程内配置缓存；写入后置空重读 */
    private $config;

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /** @return array 完整配置 */
    public function configuration(): array
    {
        if ($this->config === null) {
            $this->config = self::normalizeConfig(is_file(self::configFile()) ? (array)require self::configFile() : []);
        }
        return $this->config;
    }

    /** @param array $input 后台设置表单输入 */
    public function saveSetting(array $input): void
    {
        $this->change(function (array $settings) use ($input): array {
            foreach (self::TRADE_TYPES as $type) {
                $settings['trade_switch'][$type] = !empty($input['trade_switch'][$type]) ? 1 : 0;
            }
            $settings['require_audit'] = !empty($input['require_audit']) ? 1 : 0;
            $settings['expire_hours'] = $this->range((int)($input['expire_hours'] ?? 0), 1, 720, 'expire_hours');
            $settings['post_permission'] = $this->range((int)($input['post_permission'] ?? 0), 0, 2, 'post_permission');
            $settings['match_top'] = $this->range((int)($input['match_top'] ?? 0), 1, 10, 'match_top');
            $settings['refresh_cooldown_hours'] = $this->range((int)($input['refresh_cooldown_hours'] ?? 0), 1, 72, 'refresh_cooldown');
            $settings['rematch_notify_hours'] = $this->range((int)($input['rematch_notify_hours'] ?? 0), 1, 168, 'rematch_notify');
            $settings['notify_hourly_cap'] = $this->range((int)($input['notify_hourly_cap'] ?? 0), 1, 100, 'notify_hourly_cap');
            $settings['publish_hourly_limit'] = $this->range((int)($input['publish_hourly_limit'] ?? 0), 0, 100, 'publish_hourly');
            $banned = [];
            foreach ((array)($input['banned_categories'] ?? []) as $code => $label) {
                $code = trim((string)$code);
                $label = trim((string)$label);
                if ($code === '' || preg_match('/[\x00-\x1f\x7f]/', $code . $label)) {
                    throw new BusinessException('uub_sms_bazaar_invalid_banned_category', 7);
                }
                $banned[$code] = $label;
            }
            $settings['banned_categories'] = $banned;
            $botToken = trim((string)($input['bot_token'] ?? ''));
            if (preg_match('/[\x00-\x1f\x7f]/', $botToken)) {
                throw new BusinessException('uub_sms_bazaar_invalid_bot_token', 7);
            }
            // 密钥类留空表示沿用原值（表单不回显）
            if ($botToken !== '') {
                $settings['bot_token'] = $botToken;
            }
            $gray = [];
            foreach ((array)($input['gray_categories'] ?? []) as $code => $level) {
                $code = trim((string)$code);
                if ($code === '' || !in_array($level, self::GRAY_LEVELS, true)) {
                    throw new BusinessException('uub_sms_bazaar_invalid_gray_category', 7);
                }
                $gray[$code] = $level;
            }
            $settings['gray_categories'] = $gray;
            /* webhook_secret 服务端生成（postSetupWebhook），不接收表单输入 */
            $chats = [];
            foreach (preg_split('/[\r\n,]+/', (string)($input['allowed_chats_text'] ?? '')) ?: [] as $chatId) {
                $chatId = trim($chatId);
                if ($chatId !== '' && preg_match('/^-?\d{1,20}$/D', $chatId)) {
                    $chats[] = $chatId;
                }
            }
            $settings['allowed_chats'] = array_values(array_unique($chats));
            $settings['channel_sync_enabled'] = !empty($input['channel_sync_enabled']) ? 1 : 0;
            $channels = [];
            foreach (preg_split('/[\r\n,]+/', (string)($input['channel_chat_ids_text'] ?? '')) ?: [] as $channelId) {
                $channelId = trim($channelId);
                if ($channelId !== '' && preg_match('/^-?\d{1,20}$/D', $channelId)) {
                    $channels[] = $channelId;
                }
            }
            $settings['channel_chat_ids'] = array_values(array_unique($channels));
            $settings['pipeline_enabled'] = !empty($input['pipeline_enabled']) ? 1 : 0;
            $settings['auto_alias_enabled'] = !empty($input['auto_alias_enabled']) ? 1 : 0;
            /* AI 自治档位：仅接受三档白名单（严格 0.8/均衡 0.65/激进 0.5），非法输入回落均衡档 */
            $aiMinProbability = (float)($input['ai_min_probability'] ?? 0.65);
            $settings['ai_min_probability'] = in_array($aiMinProbability, [0.5, 0.65, 0.8], true) ? $aiMinProbability : 0.65;
            $settings['ai_match_seed'] = !empty($input['ai_match_seed']) ? 1 : 0;
            $slug = trim((string)($input['miniapp_slug'] ?? ''));
            if (preg_match('/[\x00-\x1f\x7f]/', $slug) || strlen($slug) > 64) {
                throw new BusinessException('uub_sms_bazaar_invalid_slug', 7);
            }
            $settings['miniapp_slug'] = $slug;
            return $settings;
        });
    }

    /** webhook 密钥由服务端生成（postSetupWebhook 注册成功后固化），不接受表单输入 */
    public function saveWebhookSecret(string $secret): void
    {
        $this->change(function (array $settings) use ($secret): array {
            $settings['webhook_secret'] = $secret;
            return $settings;
        });
    }

    /** Bot 用户名由 getMe 拉取后固化（深链构造用），不接收表单输入 */
    public function saveBotUsername(string $username): void
    {
        $this->change(function (array $settings) use ($username): array {
            $settings['bot_username'] = $username;
            return $settings;
        });
    }

    private function range(int $value, int $min, int $max, string $field): int
    {
        if ($value < $min || $value > $max) {
            throw new BusinessException('uub_sms_bazaar_invalid_' . $field, 7);
        }
        return $value;
    }

    private static function configFile(): string
    {
        return APP_PATH . 'plugins/uub_sms_bazaar/config/sms.php';
    }

    /** @return array 补全缺省键 */
    private static function normalizeConfig(array $config): array
    {
        $config = $config + [
            'trade_switch' => [],
            'require_audit' => 0,
            'expire_hours' => 72,
            'banned_categories' => [],
            'gray_categories' => [],
            'post_permission' => 0,
            'match_top' => 3,
            'refresh_cooldown_hours' => 4,
            'rematch_notify_hours' => 24,
            'notify_hourly_cap' => 5,
            'publish_hourly_limit' => 10,
            'bot_token' => '',
            'webhook_secret' => '',
            'allowed_chats' => [],
            'channel_sync_enabled' => 0,
            'channel_chat_ids' => [],
            'pipeline_enabled' => 1,
            'auto_alias_enabled' => 1,
            'ai_min_probability' => 0.65,
            'ai_match_seed' => 0,
            'bot_username' => '',
            'miniapp_slug' => '',
        ];
        /* 内层 union：旧配置文件缺新品类键（如 email）时补默认，已存值不动 */
        $config['trade_switch'] = (array)$config['trade_switch']
            + ['sms' => 1, 'account' => 0, 'mixed' => 0, 'other' => 0, 'email' => 1];
        return $config;
    }

    private function change(callable $change): void
    {
        $file = self::configFile();
        if (!is_file($file)) {
            throw new \RuntimeException('uub_sms_bazaar_config_missing');
        }
        if (!FileHelper::lock($file, 30)) {
            throw new \RuntimeException('uub_sms_bazaar_settings_updating');
        }
        try {
            $settings = self::normalizeConfig((array)require $file);
            $settings = $change($settings);
            $backup = $file . '.backup.php';
            if (!FileHelper::copy($file, $backup) || !chmod($backup, 0600)) {
                throw new \RuntimeException('uub_sms_bazaar_settings_backup_failed');
            }
            $temporary = $file . '.pending-' . bin2hex(random_bytes(6)) . '.php';
            try {
                $bytes = "<?php\n\nreturn " . var_export($settings, true) . ";\n";
                if (FileHelper::filePutContentsTry($temporary, $bytes) !== strlen($bytes) || !chmod($temporary, 0600)
                    || !rename($temporary, $file)) {
                    throw new \RuntimeException('uub_sms_bazaar_settings_write_failed');
                }
            } finally {
                if (is_file($temporary)) {
                    FileHelper::unlink($temporary);
                }
            }
        } finally {
            FileHelper::unlock($file);
            $this->config = null;
        }
        \App\Core\Compile::flushCache();
        \Framework\Utils\Runtime::reload();
    }
}

<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Utils\HttpClient;
use Plugins\uuub_ai_hub\Support\HttpJson;

/**
 * Telegram 头像代理（三层降级）：
 * 1. Telegram 真实头像（getChat→getUserProfilePhotos→getFile→服务端下载缓存到本地公开目录）
 * 2. 随机头像 API（zxki.cn 实测稳定，每次不同图；用于 TG 无头像或未交互过的作者）
 * 3. 空串（前端默认图标兜底）
 * 下载 URL 含 Bot Token，绝不暴露给前端——服务端统一代理为 /upload/ 下的本地文件。
 */
final class AvatarService
{
    /** @var SmsBazaarSettingsService */
    private $settings;

    /** @var HttpClient */
    private $http;

    public function __construct(Container $container)
    {
        $this->settings = $container->get(SmsBazaarSettingsService::class);
        $this->http = $container->get(HttpClient::class);
    }

    /**
     * 获取头像 URL（本地缓存代理路径），已缓存的直接返回。
     * @return string 以 /upload/ 开头的 URL，或空串（前端默认图标）
     */
    public function avatarUrl(int $telegramId): string
    {
        /* 已缓存直接返回 */
        $cached = $this->cachedPath($telegramId);
        if ($cached !== '') {
            return $cached;
        }
        /* 1. TG 真实头像（Bot 需认识该用户） */
        $url = $this->fetchTelegramAvatar($telegramId);
        if ($url !== '') {
            return $this->cache($telegramId, $url);
        }
        /* 2. 随机头像 API（zxki.cn，实测稳定） */
        return $this->cache($telegramId, 'https://api.zxki.cn/api/sjtx');
    }

    /** @return string 本地公开路径，失败返回空串 */
    private function fetchTelegramAvatar(int $telegramId): string
    {
        $token = (string)($this->settings->configuration()['bot_token'] ?? '');
        if ($token === '') {
            return '';
        }
        try {
            $chat = HttpJson::post($this->http, ['api_key' => '', 'timeout' => 15],
                'https://api.telegram.org/bot' . $token . '/getChat', ['chat_id' => $telegramId]);
            $fileId = (string)($chat['result']['photo']['big_file_id'] ?? '');
            if ($fileId === '') {
                return '';
            }
            $file = HttpJson::post($this->http, ['api_key' => '', 'timeout' => 15],
                'https://api.telegram.org/bot' . $token . '/getFile', ['file_id' => $fileId]);
            $filePath = (string)($file['result']['file_path'] ?? '');
            if ($filePath === '') {
                return '';
            }
            $downloadUrl = 'https://api.telegram.org/file/bot' . $token . '/' . $filePath;
            /* 下载到本地公开目录 */
            $localPath = '/upload/avatar/tg_' . $telegramId . '.jpg';
            $fullPath = APP_PATH . 'public' . $localPath;
            $dir = dirname($fullPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            $img = @file_get_contents($downloadUrl);
            if ($img === false || strlen($img) < 100) {
                return '';
            }
            file_put_contents($fullPath, $img);
            return $localPath;
        } catch (\Throwable $ignored) {
            return '';
        }
    }

    /** 缓存 URL 到绑定表；无绑定记录只返回 URL 不持久化 */
    private function cache(int $telegramId, string $url): string
    {
        /* 随机头像每次不同——缓存实际图片避免每次变脸 */
        if (strpos($url, 'zxki') !== false) {
            $localPath = '/upload/avatar/rnd_' . $telegramId . '.jpg';
            $fullPath = APP_PATH . 'public' . $localPath;
            $img = @file_get_contents($url);
            if ($img !== false && strlen($img) > 100) {
                file_put_contents($fullPath, $img);
                $url = $localPath;
            }
        }
        try {
            $container = \App\Bootstrap::container();
            $binding = $container->get(SmsTgBindingService::class);
            $binding->saveAvatarUrl($telegramId, $url);
        } catch (\Throwable $ignored) {
        }
        return $url;
    }

    private function cachedPath(int $telegramId): string
    {
        try {
            $container = \App\Bootstrap::container();
            $binding = $container->get(SmsTgBindingService::class);
            $row = $binding->readByTelegramId($telegramId);
            $url = (string)($row['avatar_url'] ?? '');
            if ($url !== '' && is_file(APP_PATH . 'public' . $url)) {
                return $url;
            }
        } catch (\Throwable $ignored) {
        }
        return '';
    }
}

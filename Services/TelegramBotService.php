<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Framework\Logger\LoggerInterface;
use Framework\Utils\HttpClient;
use Plugins\uuub_ai_hub\Support\HttpJson;

/**
 * Telegram Bot API 通道（群命令回贴、私聊通知、webhook 注册）。
 * 发送失败只记日志不抛出——Bot 通道不得影响主业务（v3 原则 5）。
 */
final class TelegramBotService
{
    use StatefulTrait;

    /** @var SmsBazaarSettingsService */
    private $settings;

    /** @var Container */
    private $container;

    /** @var HttpClient */
    private $http;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(Container $container)
    {
        $this->container = $container;
        $this->settings = $container->get(SmsBazaarSettingsService::class);
        $this->http = $container->get(HttpClient::class);
        $this->logger = $container->get(LoggerInterface::class);
    }

    /** @return array API 调用结果（ok/result）；Token 未配置返回 ['ok' => false] */
    public function call(string $method, array $payload): array
    {
        $this->clearStates();
        $token = (string)($this->settings->configuration()['bot_token'] ?? '');
        if ($token === '') {
            return ['ok' => false, 'description' => 'bot_token_missing'];
        }
        try {
            $body = HttpJson::post($this->http, ['api_key' => '', 'timeout' => 20],
                'https://api.telegram.org/bot' . $token . '/' . $method, $payload);
        } catch (\Throwable $error) {
            $this->logger->error('uub_sms_bazaar bot api ' . $method . ' failed: ' . $error->getMessage());
            return ['ok' => false, 'description' => $error->getMessage()];
        }
        return is_array($body) ? $body : ['ok' => false];
    }

    /** 群/私聊文本消息；$keyboard 为 inline 键盘数组（可选） */
    public function sendMessage(int $chatId, string $text, int $replyToMessageId = 0, array $keyboard = []): void
    {
        $payload = ['chat_id' => $chatId, 'text' => mb_substr($text, 0, 4000, 'UTF-8')];
        if ($replyToMessageId > 0) {
            $payload['reply_to_message_id'] = $replyToMessageId;
        }
        if ($keyboard) {
            $payload['reply_markup'] = ['inline_keyboard' => $keyboard];
        }
        $this->call('sendMessage', $payload);
    }

    /**
     * 作者档案（显示名/用户名/简介）。Bot API 对"见过"的用户（私聊过或在群内发过消息）
     * 返回 getChat 完整档案含 bio；未见过返回 chat not found → 空数组。
     * @return array ['first_name','last_name','username','bio']，失败返回空数组
     */
    public function userProfile(int $telegramId): array
    {
        $result = $this->call('getChat', ['chat_id' => $telegramId]);
        $chat = is_array($result['result'] ?? null) ? $result['result'] : [];
        if ($chat === []) {
            return [];
        }
        return [
            'first_name' => mb_substr((string)($chat['first_name'] ?? ''), 0, 64, 'UTF-8'),
            'last_name' => mb_substr((string)($chat['last_name'] ?? ''), 0, 64, 'UTF-8'),
            'username' => mb_substr((string)($chat['username'] ?? ''), 0, 64, 'UTF-8'),
            'bio' => mb_substr((string)($chat['bio'] ?? ''), 0, 255, 'UTF-8'),
        ];
    }

    /** @return array getChatMember 结果（含 status: creator/administrator/member/...），失败返回空 */
    public function chatMember(int $chatId, int $userId): array
    {
        $result = $this->call('getChatMember', ['chat_id' => $chatId, 'user_id' => $userId]);
        return is_array($result['result'] ?? null) ? $result['result'] : [];
    }

    /** @return array setWebhook 结果 */
    public function setWebhook(string $url, string $secret): array
    {
        return $this->call('setWebhook', ['url' => $url, 'secret_token' => $secret,
            'allowed_updates' => ['message'], 'drop_pending_updates' => true]);
    }

    public function webhookInfo(): array
    {
        $result = $this->call('getWebhookInfo', []);
        return is_array($result['result'] ?? null) ? $result['result'] : [];
    }

    /** 私聊打开 Mini App 的按钮键盘；按钮文案由调用方按语言包传入 */
    public function miniAppKeyboard(string $url, string $label): array
    {
        return [[['text' => $label, 'web_app' => ['url' => $url]]]];
    }

    /** 注册客户端命令菜单（输入 / 弹出说明）；命令清单固定，说明文案由调用方按语言包传入；失败静默（call 已吞错） */
    public function syncCommands(array $descriptions): void
    {
        $this->call('setMyCommands', ['commands' => [
            ['command' => 'post', 'description' => (string)($descriptions['post'] ?? '')],
            ['command' => 'match', 'description' => (string)($descriptions['match'] ?? '')],
            ['command' => 'help', 'description' => (string)($descriptions['help'] ?? '')],
        ]]);
    }

    /** Bot 用户名（配置缓存优先，缺失时 getMe 拉取并固化），深链构造用 */
    public function botUsername(): string
    {
        $config = $this->settings->configuration();
        $username = (string)($config['bot_username'] ?? '');
        if ($username !== '') {
            return $username;
        }
        $result = $this->call('getMe', []);
        $username = (string)($result['result']['username'] ?? '');
        if ($username !== '') {
            try {
                $this->settings->saveBotUsername($username);
            } catch (\Throwable $ignored) {
            }
        }
        return $username;
    }

    /**
     * 条目深链：BotFather 配置了 Mini App 短名（miniapp_slug）时生成
     * https://t.me/{bot}/{slug}?startapp={param}（群/频道/私聊均可点开 Mini App 并携带定位参数）；
     * 未配置时回退 Web 直链（浏览器可开，详情公开读）。
     */
    public function itemLink(string $param): string
    {
        $config = $this->settings->configuration();
        $slug = (string)($config['miniapp_slug'] ?? '');
        $username = $this->botUsername();
        if ($slug !== '' && $username !== '') {
            return 'https://t.me/' . $username . '/' . $slug . '?startapp=' . rawurlencode($param);
        }
        $appConfig = $this->container->get('appConfig');
        return rtrim((string)($appConfig['domain'] ?? ''), '/') . '/smsApp?item=' . rawurlencode($param);
    }
}

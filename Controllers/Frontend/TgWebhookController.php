<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Controllers\Frontend;

use App\Controllers\Base\BaseController;
use Framework\Http\Interfaces\ResponseInterface;
use Framework\Http\Interfaces\ServerRequestInterface;
use Plugins\uub_sms_bazaar\Services\IngestService;
use Plugins\uub_sms_bazaar\Services\MatchService;
use Plugins\uub_sms_bazaar\Services\NotifyService;
use Plugins\uub_sms_bazaar\Services\SmsBazaarSettingsService;
use Plugins\uub_sms_bazaar\Services\TelegramBotService;

/**
 * Telegram Bot webhook 入口。
 * 鉴权：Telegram 每次回调携带 X-Telegram-Bot-Api-Secret-Token 头（setWebhook 时约定），
 * 与本路由自身的密钥校验等价于访客令牌（更强：每请求全量 HMAC 级随机密钥比对），
 * 故不声明框架 requiresToken（机器回调无法携带 IP/UA 绑定的短时令牌）。
 * 必须快速 200 应答，处理失败一律吞掉记日志，避免 Telegram 重试风暴。
 */
final class TgWebhookController extends BaseController
{
    public function webhook(ServerRequestInterface $request): ResponseInterface
    {
        $config = $this->container->get(SmsBazaarSettingsService::class)->configuration();
        $secret = (string)($config['webhook_secret'] ?? '');
        $header = trim($request->getHeaderLine('X-Telegram-Bot-Api-Secret-Token'));
        if ($secret === '' || $header === '' || !hash_equals($secret, $header)) {
            /* 不泄露校验细节，一律 200 空结果 */
            return $this->successMessage('ok');
        }
        $update = json_decode((string)$request->getBody(), true);
        if (is_array($update)) {
            try {
                $this->dispatch($update);
            } catch (\Throwable $error) {
                $this->container->get(\Framework\Logger\LoggerInterface::class)
                    ->error('uub_sms_bazaar webhook: ' . $error->getMessage());
            }
        }
        return $this->successMessage('ok');
    }

    /** @param array $update Telegram Update 对象 */
    private function dispatch(array $update): void
    {
        $message = $update['message'] ?? null;
        if (!is_array($message)) {
            return;
        }
        $isPrivateForward = (string)($message['chat']['type'] ?? '') === 'private'
            && isset($message['forward_origin']) && is_array($message['forward_origin']);
        $text = trim((string)($message['text'] ?? ''));
        if ($isPrivateForward && $text === '') {
            $text = trim((string)($message['caption'] ?? ''));
        }
        if ($text === '') {
            if ($isPrivateForward) {
                $this->container->get(TelegramBotService::class)->sendMessage((int)$message['chat']['id'],
                    $this->language->get('uub_sms_bot_forward_text_missing'), (int)$message['message_id']);
            }
            return;
        }
        if ($isPrivateForward) {
            $author = $this->forwardedAuthor($message['forward_origin']);
            if ($author === []) {
                $this->container->get(TelegramBotService::class)->sendMessage((int)$message['chat']['id'],
                    $this->language->get('uub_sms_bot_forward_author_missing'), (int)$message['message_id']);
                return;
            }
            $this->handlePost($message, $text, IngestService::SOURCE_PRIVATE_TEXT, $author);
            return;
        }
        /* 命令形如 /post 或 /post@bot_name；@bot 仅群内消歧不属于参数，只按空白拆分命令与参数，
           否则裸发 /post@bot_name 会把 bot 名当成内容误入采集队列 */
        $command = '';
        $argument = '';
        if (strpos($text, '/') === 0) {
            $parts = preg_split('/\s+/', substr($text, 1), 2);
            $command = strtolower(explode('@', (string)($parts[0] ?? ''), 2)[0]);
            $argument = trim((string)($parts[1] ?? ''));
        }
        if ($command === '') {
            /* 私聊免命令：直接粘贴广告文本即视为 /post 采集（群内仍需命令触发，防刷屏误收） */
            if ((string)($message['chat']['type'] ?? '') === 'private') {
                $this->handlePost($message, $text, IngestService::SOURCE_PRIVATE_TEXT);
            }
            return;
        }
        if (in_array($command, ['start', 'help'], true)) {
            $this->handleStartHelp($message);
            return;
        }
        if (!$this->allowed($message)) {
            return;
        }
        if ($command === 'post') {
            $this->handlePost($message, $argument);
        } elseif ($command === 'match') {
            $this->handleMatch($message, $argument);
        }
    }

    /** @param array $origin Telegram MessageOrigin；只有可见个人作者才能安全归属 */
    private function forwardedAuthor(array $origin): array
    {
        if ((string)($origin['type'] ?? '') !== 'user' || !is_array($origin['sender_user'] ?? null)) {
            return [];
        }
        $user = $origin['sender_user'];
        $telegramId = (int)($user['id'] ?? 0);
        if ($telegramId <= 0) {
            return [];
        }
        return ['id' => $telegramId, 'username' => (string)($user['username'] ?? '')];
    }

    private function handleStartHelp(array $message): void
    {
        $chatId = (int)$message['chat']['id'];
        $bot = $this->container->get(TelegramBotService::class);
        $appConfig = $this->container->get('appConfig');
        $appUrl = rtrim((string)($appConfig['domain'] ?? ''), '/') . '/smsApp';
        $bot->sendMessage($chatId,
            $this->language->get('uub_sms_bot_help'),
            0, $bot->miniAppKeyboard($appUrl, $this->language->get('uub_sms_bot_open_market')));
    }

    /** @param string $argument 命令后文本或私聊转发正文；回复采集时正文取被回复消息 */
    private function handlePost(array $message, string $argument, ?int $sourceType = null,
        ?array $authorOverride = null): void
    {
        $chatId = (int)$message['chat']['id'];
        $bot = $this->container->get(TelegramBotService::class);
        $isReply = $authorOverride === null
            && isset($message['reply_to_message']) && is_array($message['reply_to_message']);
        if (!$isReply && $argument === '') {
            $bot->sendMessage($chatId, $this->language->get('uub_sms_bot_post_usage'), (int)$message['message_id']);
            return;
        }
        /* 正文唯一解析出口：回复取被回复文本，否则取命令后参数（落库原文不含命令与 @bot 后缀） */
        $content = $isReply
            ? trim((string)($message['reply_to_message']['text'] ?? $message['reply_to_message']['caption'] ?? ''))
            : $argument;
        try {
            $ingestId = $this->container->get(IngestService::class)
                ->ingestFromCommand($message, $isReply, $content, $sourceType, $authorOverride);
        } catch (\Framework\Exception\BusinessException $error) {
            $bot->sendMessage($chatId, $this->language->get($error->getMessage()), (int)$message['message_id']);
            return;
        }
        $bot->sendMessage($chatId,
            $this->language->get('uub_sms_bot_ingest_accepted', ['id' => (string)$ingestId]), (int)$message['message_id']);
    }

    private function handleMatch(array $message, string $argument): void
    {
        $chatId = (int)$message['chat']['id'];
        $bot = $this->container->get(TelegramBotService::class);
        $source = $message['reply_to_message'] ?? null;
        /* 回复采集匹配被回复文本；无回复仅认命令后的参数（/match@bot 的 bot 名不是内容） */
        $text = is_array($source) ? trim((string)($source['text'] ?? $source['caption'] ?? '')) : $argument;
        if ($text === '') {
            $bot->sendMessage($chatId, $this->language->get('uub_sms_bot_match_usage'), (int)$message['message_id']);
            return;
        }
        $config = $this->container->get(SmsBazaarSettingsService::class)->configuration();
        /* 需求归属原作者（通知归属铁则）：撮合结果排除作者自己的货源 */
        $authorSource = is_array($source) ? $source : $message;
        $rows = $this->container->get(MatchService::class)->match($text, (int)($config['match_top'] ?? 3),
            (int)($authorSource['from']['id'] ?? 0));
        if (!$rows) {
            $bot->sendMessage($chatId, $this->language->get('uub_sms_bot_match_empty'), (int)$message['message_id']);
            return;
        }
        /* 匹配的同时把求购挂为开放需求（v2 流程 B；原作者可达时才挂，24h 近似去重） */
        $demandNote = '';
        $keyboard = [];
        $botService = $this->container->get(TelegramBotService::class);
        try {
            $demand = $this->container->get(IngestService::class)->registerDemandFromMatch($message, $text);
            if (!empty($demand['created'])) {
                $demandNote = "\n" . $this->language->get('uub_sms_bot_demand_listed',
                    ['hours' => (string)(int)($config['expire_hours'] ?? 72)]);
                $keyboard[] = [['text' => $this->language->get('uub_sms_btn_view_demand'),
                    'url' => $botService->itemLink('D' . (int)$demand['id'])]];
            }
        } catch (\Throwable $ignored) {
            /* 挂需求失败不影响匹配结果返回 */
        }
        $notify = $this->container->get(NotifyService::class);
        $bot->sendMessage($chatId, $notify->matchedListingsText($rows) . $demandNote, (int)$message['message_id'],
            array_merge($keyboard, $notify->matchedListingsKeyboard($rows)));
    }

    /** 命令权限：0 全员 / 1 仅群管理员 / 2 白名单群（配置） */
    private function allowed(array $message): bool
    {
        $config = $this->container->get(SmsBazaarSettingsService::class)->configuration();
        $mode = (int)($config['post_permission'] ?? 0);
        $chatId = (int)($message['chat']['id'] ?? 0);
        if ($mode === 2) {
            return in_array((string)$chatId, array_map('strval', (array)($config['allowed_chats'] ?? [])), true);
        }
        if ($mode === 1) {
            $member = $this->container->get(TelegramBotService::class)
                ->chatMember($chatId, (int)($message['from']['id'] ?? 0));
            return in_array((string)($member['status'] ?? ''), ['creator', 'administrator'], true);
        }
        return true;
    }
}

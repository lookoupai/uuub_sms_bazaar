<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use App\Services\Auth\UserService;
use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Framework\Exception\BusinessException;
use Framework\Utils\SafeHelper;

/**
 * Mini App 身份服务：initData 验签 → 绑定或自动建号（tg_ 用户名 + 合成邮箱）→ 认领历史记录。
 * 群消息作者不建占位用户；主动打开 Mini App 的用户是真实用户，首次验证即建号（对齐 social_login 先例）。
 */
final class TelegramAuthService
{
    use StatefulTrait;

    public const MEMBER_GROUP_ID = 101;

    /** @var SmsBazaarSettingsService */
    private $settings;

    /** @var TgInitDataService */
    private $initData;

    /** @var SmsTgBindingService */
    private $binding;

    /** @var SmsListingService */
    private $listing;

    /** @var SmsDemandService */
    private $demand;

    /** @var UserService */
    private $userService;

    public function __construct(Container $container)
    {
        $this->settings = $container->get(SmsBazaarSettingsService::class);
        $this->initData = $container->get(TgInitDataService::class);
        $this->binding = $container->get(SmsTgBindingService::class);
        $this->listing = $container->get(SmsListingService::class);
        $this->demand = $container->get(SmsDemandService::class);
        $this->userService = $container->get(UserService::class);
    }

    /**
     * 验签并确保绑定；首次访问自动创建站内账号。$ip 为 BaseController 提供的二进制编码 IP。
     *
     * @return array ['user' => 站内用户行, 'telegram_id' => int, 'tg_user' => TG user 对象]
     */
    public function authenticate(string $initData, string $ip): array
    {
        $this->clearStates();
        $botToken = (string)($this->settings->configuration()['bot_token'] ?? '');
        if ($botToken === '') {
            throw new BusinessException('uub_sms_bot_token_missing', 7);
        }
        $tgUser = $this->initData->verify($initData, $botToken);
        $telegramId = (int)$tgUser['id'];
        $binding = $this->binding->readByTelegramId($telegramId);
        if ($binding && (int)$binding['user_id'] > 0) {
            $user = $this->userService->read((int)$binding['user_id']);
            if ($user) {
                $this->binding->touch($telegramId);
                return ['user' => $user, 'telegram_id' => $telegramId, 'tg_user' => $tgUser];
            }
        }
        $userId = $this->createTgUser($telegramId, $ip);
        $this->binding->bind($telegramId, $userId);
        return ['user' => $this->userService->read($userId), 'telegram_id' => $telegramId, 'tg_user' => $tgUser];
    }

    /** 认领历史记录：该 TG 身份名下未认领内容归属到站内用户 */
    public function claim(int $telegramId, int $userId): array
    {
        $this->clearStates();
        return [
            'listings' => $this->listing->claimByTg($telegramId, $userId),
            'demands'  => $this->demand->claimByTg($telegramId, $userId),
        ];
    }

    /** 是否有可认领记录（供 tgAuth 返回提示） */
    public function hasClaimable(int $telegramId): bool
    {
        return $this->listing->hasClaimable($telegramId);
    }

    private function createTgUser(int $telegramId, string $ip): int
    {
        $base = 'tg_' . $telegramId;
        $suffix = '';
        // tg_ 前缀撞名时追加随机后缀（char(32) 限长）
        while ($this->userService->readByUsername($base . $suffix)) {
            $suffix = '_' . SafeHelper::randomStr(4);
        }
        $now = time();
        $userId = $this->userService->insert([
            'username'   => $base . $suffix,
            'email'      => substr('tg' . $telegramId . '@tg.local', 0, 40),
            'password'   => password_hash(SafeHelper::randomStr(32), PASSWORD_BCRYPT, ['cost' => 12]),
            'salt'       => SafeHelper::randomStr(16),
            'group_id'   => self::MEMBER_GROUP_ID,
            'create_ip'  => $ip,
            'created_at' => $now,
            'logins'     => 1,
            'login_date' => $now,
            'login_ip'   => $ip,
        ]);
        if ($userId <= 0) {
            throw new BusinessException('uub_sms_user_create_failed', 7);
        }
        return (int)$userId;
    }
}

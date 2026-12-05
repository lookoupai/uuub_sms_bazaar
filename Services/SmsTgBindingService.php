<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Plugins\uub_sms_bazaar\Models\SmsTgBindingModel;

/**
 * sms_tg_binding 表的原子服务：telegram_id 与站内用户的绑定关系。
 */
final class SmsTgBindingService
{
    use StatefulTrait;

    /** @var SmsTgBindingModel */
    private $model;

    public function __construct(Container $container)
    {
        $this->model = $container->get(SmsTgBindingModel::class);
    }

    /** @return array 无绑定返回空数组 */
    public function readByTelegramId(int $telegramId): array
    {
        $this->clearStates();
        return $this->model->read(['telegram_id' => $telegramId]);
    }

    /** @return array 按 user_id 反查绑定（通知收件身份归一用），无绑定返回空数组 */
    public function readByUserId(int $userId): array
    {
        $this->clearStates();
        return $this->model->read(['user_id' => $userId]);
    }

    /** 首次绑定；已存在则更新归属并刷新时间 */
    public function bind(int $telegramId, int $userId): void
    {
        $this->clearStates();
        $now = time();
        if ($this->model->update(['telegram_id' => $telegramId], ['user_id' => $userId, 'last_seen_at' => $now]) > 0) {
            return;
        }
        try {
            $this->model->insert(['telegram_id' => $telegramId, 'user_id' => $userId, 'bound_at' => $now, 'last_seen_at' => $now]);
        } catch (\Throwable $ignored) {
            // 并发首绑唯一键冲突，退回更新
            $this->model->update(['telegram_id' => $telegramId], ['user_id' => $userId, 'last_seen_at' => $now]);
        }
    }

    /** 头像 URL 持久化（AvatarService 调用） */
    public function saveAvatarUrl(int $telegramId, string $url): void
    {
        $this->clearStates();
        $this->model->update(['telegram_id' => $telegramId], ['avatar_url' => mb_substr($url, 0, 255, 'UTF-8')]);
    }

    /**
     * 作者档案快照（显示名/bio）持久化。绑定表按 telegram_id 为自然主键：
     * 未绑定站内用户的采集作者也会建行（user_id=0），供详情参考块与 AI 解析上下文共用。
     */
    public function saveProfile(int $telegramId, string $displayName, string $bio): void
    {
        $this->clearStates();
        $data = ['display_name' => mb_substr(trim($displayName), 0, 128, 'UTF-8'),
            'bio' => mb_substr(trim($bio), 0, 255, 'UTF-8'), 'profile_updated_at' => time()];
        if ($this->model->update(['telegram_id' => $telegramId], $data) > 0) {
            return;
        }
        try {
            $this->model->insert(['telegram_id' => $telegramId, 'user_id' => 0,
                'avatar_url' => '', 'bound_at' => 0, 'last_seen_at' => 0] + $data);
        } catch (\Throwable $ignored) {
            // 并发首写唯一键冲突，退回更新
            $this->model->update(['telegram_id' => $telegramId], $data);
        }
    }

    public function touch(int $telegramId): void
    {
        $this->clearStates();
        $this->model->update(['telegram_id' => $telegramId], ['last_seen_at' => time()]);
    }
}

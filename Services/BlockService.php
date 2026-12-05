<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Framework\Exception\BusinessException;

/**
 * 拉黑业务（Phase 3）：个人维度屏蔽，公开信息流对已登录用户过滤被拉黑者内容。
 */
final class BlockService
{
    use StatefulTrait;

    /** @var SmsBlockService */
    private $block;

    /** @var SmsTgBindingService */
    private $binding;

    public function __construct(Container $container)
    {
        $this->block = $container->get(SmsBlockService::class);
        $this->binding = $container->get(SmsTgBindingService::class);
    }

    /** 拉黑：按 TG 身份或站内用户（至少其一），禁止自拉黑 */
    public function block(array $auth, int $targetTgId, int $targetUserId): void
    {
        $this->clearStates();
        $userId = (int)$auth['user']['id'];
        $myTgId = (int)$auth['telegram_id'];
        if ($targetTgId <= 0 && $targetUserId <= 0) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        if (($targetTgId > 0 && $targetTgId === $myTgId) || ($targetUserId > 0 && $targetUserId === $userId)) {
            throw new BusinessException('uub_sms_review_self', 7);
        }
        /* 同一人的双身份归一：目标是绑定用户时以 tg 为主键记录 */
        if ($targetTgId <= 0) {
            $binding = $this->binding->readByUserId($targetUserId);
            $targetTgId = (int)($binding['telegram_id'] ?? 0);
        }
        try {
            $this->block->insert([
                'user_id' => $userId,
                'blocked_user_id' => $targetUserId,
                'blocked_tg_id' => $targetTgId,
                'reason' => '',
                'created_at' => time(),
            ]);
        } catch (\Throwable $ignored) {
            /* 已拉黑（唯一键）：幂等 */
        }
    }

    public function unblock(array $auth, int $targetTgId, int $targetUserId): void
    {
        $this->clearStates();
        $this->block->remove((int)$auth['user']['id'], $targetUserId, $targetTgId);
    }

    /** 我的拉黑清单（含可读身份） */
    public function listFor(array $auth): array
    {
        $this->clearStates();
        $items = [];
        foreach ($this->block->listByUser((int)$auth['user']['id']) as $row) {
            $items[] = [
                'blocked_user_id' => (int)$row['blocked_user_id'],
                'blocked_tg_id' => (int)$row['blocked_tg_id'],
                'created_at' => (int)$row['created_at'],
            ];
        }
        return $items;
    }

    /** 过滤助手：从行集合中剔除被当前用户拉黑的作者 */
    public function filterRows(array $auth, array $rows): array
    {
        $this->clearStates();
        $blockedUsers = [];
        $blockedTgs = [];
        foreach ($this->block->listByUser((int)$auth['user']['id']) as $row) {
            if ((int)$row['blocked_user_id'] > 0) {
                $blockedUsers[] = (int)$row['blocked_user_id'];
            }
            if ((int)$row['blocked_tg_id'] > 0) {
                $blockedTgs[] = (int)$row['blocked_tg_id'];
            }
        }
        if (!$blockedUsers && !$blockedTgs) {
            return $rows;
        }
        return array_values(array_filter($rows, function ($row) use ($blockedUsers, $blockedTgs) {
            $u = (int)($row['user_id'] ?? 0);
            $t = (int)($row['author_tg_id'] ?? 0);
            if ($u > 0 && in_array($u, $blockedUsers, true)) {
                return false;
            }
            if ($t > 0 && in_array($t, $blockedTgs, true)) {
                return false;
            }
            return true;
        }));
    }
}

<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Plugins\uub_sms_bazaar\Models\SmsNotifyLedgerModel;

/**
 * sms_notify_ledger 表的原子服务：通知防轰炸的计数核心。
 * 发送前依次检查：每小时全事件上限 → 同指纹抑制窗口 → 事件专属间隔（反匹配）。
 */
final class SmsNotifyLedgerService
{
    use StatefulTrait;

    public const EVENT_REVIEW = 0;
    public const EVENT_DEMAND_MATCH = 1;
    public const EVENT_SYSTEM = 2;

    /** @var SmsNotifyLedgerModel */
    private $model;

    public function __construct(Container $container)
    {
        $this->model = $container->get(SmsNotifyLedgerModel::class);
    }

    public function insert(array $row): int
    {
        $this->clearStates();
        return (int)$this->model->insert($row);
    }

    /** 收件人在 $since 之后某事件的通知条数 */
    public function countByEvent(int $userId, int $telegramId, int $eventType, int $since): int
    {
        $this->clearStates();
        $condition = ['event_type' => $eventType, 'notified_at' => ['>=' => $since]];
        if ($userId > 0) {
            $condition['recipient_user_id'] = $userId;
        } elseif ($telegramId > 0) {
            $condition['recipient_tg_id'] = $telegramId;
        } else {
            return 0;
        }
        return count($this->model->find($condition, [], 1, 1000));
    }

    /** 收件人在 $since 之后收到的全部事件条数（每小时兜底上限用） */
    public function countAll(int $userId, int $telegramId, int $since): int
    {
        $this->clearStates();
        $condition = ['notified_at' => ['>=' => $since]];
        if ($userId > 0) {
            $condition['recipient_user_id'] = $userId;
        } elseif ($telegramId > 0) {
            $condition['recipient_tg_id'] = $telegramId;
        } else {
            return 0;
        }
        return count($this->model->find($condition, [], 1, 1000));
    }

    /** 收件人在窗口内是否已收到同指纹内容（用户自配抑制窗口） */
    public function hasSameFingerprint(int $userId, int $telegramId, string $fingerprint, int $since): bool
    {
        $this->clearStates();
        if ($fingerprint === '') {
            return false;
        }
        $condition = ['fingerprint' => $fingerprint, 'notified_at' => ['>=' => $since]];
        if ($userId > 0) {
            $condition['recipient_user_id'] = $userId;
        } elseif ($telegramId > 0) {
            $condition['recipient_tg_id'] = $telegramId;
        } else {
            return false;
        }
        return (bool)$this->model->find($condition, [], 1, 1);
    }
}

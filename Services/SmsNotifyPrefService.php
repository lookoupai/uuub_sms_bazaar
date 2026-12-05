<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Plugins\uub_sms_bazaar\Models\SmsNotifyPrefModel;

/**
 * sms_notify_pref 表的原子服务：无记录按全开 + 默认抑制窗口处理。
 */
final class SmsNotifyPrefService
{
    use StatefulTrait;

    public const WINDOW_CHOICES = [0, 6, 12, 24, 48];

    /** @var SmsNotifyPrefModel */
    private $model;

    public function __construct(Container $container)
    {
        $this->model = $container->get(SmsNotifyPrefModel::class);
    }

    /** @return array 含默认值补全 */
    public function readByUserId(int $userId): array
    {
        $this->clearStates();
        $row = $this->model->read(['user_id' => $userId]);
        return $row ? $row : ['user_id' => $userId, 'notify_review' => 1, 'notify_demand_match' => 1,
            'notify_system' => 1, 'dedup_window_hours' => 24];
    }

    public function save(int $userId, int $review, int $match, int $system, int $window): void
    {
        $this->clearStates();
        $update = ['notify_review' => $review === 1 ? 1 : 0, 'notify_demand_match' => $match === 1 ? 1 : 0,
            'notify_system' => $system === 1 ? 1 : 0, 'dedup_window_hours' => $window, 'updated_at' => time()];
        if ($this->model->update(['user_id' => $userId], $update) > 0) {
            return;
        }
        try {
            $this->model->insert($update + ['user_id' => $userId]);
        } catch (\Throwable $ignored) {
            // 并发首存唯一键冲突，退回更新
            $this->model->update(['user_id' => $userId], $update);
        }
    }
}

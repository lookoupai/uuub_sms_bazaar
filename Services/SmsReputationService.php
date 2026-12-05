<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Plugins\uub_sms_bazaar\Models\SmsReputationModel;

/**
 * sms_reputation 表的原子服务：评价驱动的信誉聚合（冗余计数，读不走实时 COUNT）。
 */
final class SmsReputationService
{
    use StatefulTrait;

    /** @var SmsReputationModel */
    private $model;

    public function __construct(Container $container)
    {
        $this->model = $container->get(SmsReputationModel::class);
    }

    /** @return array 无记录返回空数组 */
    public function readByTelegramId(int $telegramId): array
    {
        $this->clearStates();
        return $this->model->read(['telegram_id' => $telegramId]);
    }

    /** 评价写入后的聚合更新：总数 +1，好评另加 good_count */
    public function bump(int $telegramId, int $userId, bool $isGood): void
    {
        $this->clearStates();
        $update = ['review_count+' => 1, 'user_id' => max(0, $userId), 'updated_at' => time()];
        if ($isGood) {
            $update['good_count+'] = 1;
        }
        if ($this->model->update(['telegram_id' => $telegramId], $update) > 0) {
            return;
        }
        try {
            $this->model->insert([
                'telegram_id' => $telegramId,
                'user_id' => max(0, $userId),
                'review_count' => 1,
                'good_count' => $isGood ? 1 : 0,
                'updated_at' => time(),
            ]);
        } catch (\Throwable $ignored) {
            $this->model->update(['telegram_id' => $telegramId], $update);
        }
    }
}

<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Plugins\uub_sms_bazaar\Models\SmsReviewModel;

/**
 * sms_review 表的原子服务：评价写入与按目标读取。
 */
final class SmsReviewService
{
    use StatefulTrait;

    /** @var SmsReviewModel */
    private $model;

    public function __construct(Container $container)
    {
        $this->model = $container->get(SmsReviewModel::class);
    }

    /** @return int 新评价 ID；唯一键冲突（同一评价人对同一目标+货源）抛出由调用方转译 */
    public function insert(array $row): int
    {
        $this->clearStates();
        return (int)$this->model->insert($row);
    }

    /** 某目标的正常评价（游标分页，走 idx_srev_to_user / idx_srev_to_tg） */
    public function listForTarget(int $toUserId, int $toTgId, int $cursorId, int $limit): array
    {
        $this->clearStates();
        if ($toUserId > 0) {
            $condition = ['to_user_id' => $toUserId];
        } elseif ($toTgId > 0) {
            $condition = ['to_tg_id' => $toTgId];
        } else {
            return [];
        }
        if ($cursorId > 0) {
            $condition['id'] = ['<' => $cursorId];
        }
        $condition['status'] = 0;
        return $this->model->find($condition, ['id' => -1], 1, $limit);
    }
}

<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Plugins\uub_sms_bazaar\Models\SmsBlockModel;

/**
 * sms_block 表的原子服务：个人维度拉黑。
 */
final class SmsBlockService
{
    use StatefulTrait;

    /** @var SmsBlockModel */
    private $model;

    public function __construct(Container $container)
    {
        $this->model = $container->get(SmsBlockModel::class);
    }

    public function insert(array $row): int
    {
        $this->clearStates();
        return (int)$this->model->insert($row);
    }

    /** @return int 受影响行数 */
    public function remove(int $userId, int $blockedUserId, int $blockedTgId): int
    {
        $this->clearStates();
        $condition = ['user_id' => $userId];
        if ($blockedUserId > 0) {
            $condition['blocked_user_id'] = $blockedUserId;
        }
        if ($blockedTgId > 0) {
            $condition['blocked_tg_id'] = $blockedTgId;
        }
        return $this->model->delete($condition);
    }

    /** 我的拉黑清单 */
    public function listByUser(int $userId, int $limit = 100): array
    {
        $this->clearStates();
        return $this->model->find(['user_id' => $userId], ['id' => -1], 1, $limit);
    }

    /** 拉黑的 TG 身份集合（feed 过滤用，单用户量小） */
    public function blockedTgIds(int $userId): array
    {
        $this->clearStates();
        $ids = [];
        foreach ($this->model->find(['user_id' => $userId], [], 1, 500) as $row) {
            if ((int)$row['blocked_tg_id'] > 0) {
                $ids[] = (int)$row['blocked_tg_id'];
            }
        }
        return $ids;
    }
}

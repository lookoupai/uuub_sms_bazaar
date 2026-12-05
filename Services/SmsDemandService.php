<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Plugins\uub_sms_bazaar\Models\SmsDemandModel;

/**
 * sms_demand 表的原子服务：需求列表游标读取与认领归属更新。
 */
final class SmsDemandService
{
    use StatefulTrait;

    /** @var SmsDemandModel */
    private $model;

    public function __construct(Container $container)
    {
        $this->model = $container->get(SmsDemandModel::class);
    }

    /**
     * 需求列表：条件键序对齐 idx_smd_status_trade 前缀。
     *
     * @return array
     */
    public function feed(int $cursorId, int $limit, int $tradeType, string $country, string $service): array
    {
        $this->clearStates();
        $condition = [];
        if ($tradeType >= 0) {
            $condition['trade_type'] = $tradeType;
        }
        if ($country !== '') {
            $condition['country_iso2'] = strtoupper($country);
        }
        if ($service !== '') {
            $condition['canonical_service'] = $service;
        }
        $condition['status'] = 1;
        $condition['expire_at'] = ['>' => time()];
        if ($cursorId > 0) {
            $condition['id'] = ['<' => $cursorId];
        }
        return $this->model->find($condition, ['id' => -1], 1, $limit);
    }

    /** @return array 仅开放状态对外可见 */
    public function readOpen(int $id): array
    {
        $this->clearStates();
        return $this->model->read(['id' => $id, 'status' => 1]);
    }

    /** 认领：返回受影响行数 */
    public function claimByTg(int $telegramId, int $userId): int
    {
        $this->clearStates();
        return $this->model->update(['author_tg_id' => $telegramId, 'user_id' => 0], ['user_id' => $userId, 'updated_at' => time()]);
    }

    public function insert(array $row): int
    {
        $this->clearStates();
        return (int)$this->model->insert($row);
    }

    /** @return array 含任意状态 */
    public function readById(int $id): array
    {
        $this->clearStates();
        return $this->model->read(['id' => $id]);
    }

    /** 属主条件更新，返回受影响行数 */
    public function updateByOwner(int $id, int $userId, array $update): int
    {
        $this->clearStates();
        return $this->model->update(['id' => $id, 'user_id' => $userId], $update);
    }

    /** 某用户 $since 之后创建的记录（防刷检查） */
    public function findByUserSince(int $userId, int $since, int $limit = 60): array
    {
        $this->clearStates();
        return $this->model->find(['user_id' => $userId, 'created_at' => ['>=' => $since]], ['id' => -1], 1, $limit);
    }

    /** 混合流游标页：created_at < ts + 可选筛选（品类/国家/服务），未过期，时间倒序 */
    public function feedBefore(int $ts, int $limit, int $tradeType = -1, string $country = '', string $service = ''): array
    {
        $this->clearStates();
        $condition = ['status' => 1, 'expire_at' => ['>' => time()]];
        if ($ts > 0) {
            $condition['created_at'] = ['<' => $ts];
        }
        if ($tradeType >= 0) {
            $condition['trade_type'] = $tradeType;
        }
        if ($country !== '') {
            $condition['country_iso2'] = strtoupper($country);
        }
        if ($service !== '') {
            $condition['canonical_service'] = $service;
        }
        return $this->model->find($condition, ['id' => -1], 1, $limit);
    }

    /** 某TG身份 $since 之后挂出的需求（/match 自动挂需求的近似去重，走 idx_smd_tg） */
    public function findByUserTgSince(int $telegramId, int $since, int $limit = 30): array
    {
        $this->clearStates();
        return $this->model->find(['author_tg_id' => $telegramId, 'created_at' => ['>=' => $since]], ['id' => -1], 1, $limit);
    }

    /** 我的发布（任意状态） */
    public function findByUser(int $userId, int $limit = 50): array
    {
        $this->clearStates();
        return $this->model->find(['user_id' => $userId], ['id' => -1], 1, $limit);
    }
}

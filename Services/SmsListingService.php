<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Plugins\uub_sms_bazaar\Models\SmsListingModel;

/**
 * sms_listing 表的原子服务：信息流游标读取、详情与认领归属更新。
 */
final class SmsListingService
{
    use StatefulTrait;

    /** @var SmsListingModel */
    private $model;

    public function __construct(Container $container)
    {
        $this->model = $container->get(SmsListingModel::class);
    }

    /**
     * 信息流：条件键序对齐 idx_sml_trade_country_service 前缀；无筛选时仅 status 走 idx_sml_status_pinned_refresh。
     * 未过期（expire_at > now）才可见。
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

    /** @return array 仅正常状态对外可见 */
    public function readPublished(int $id): array
    {
        $this->clearStates();
        return $this->model->read(['id' => $id, 'status' => 1]);
    }

    /** 认领：把该 TG 身份名下未认领的货源归属到站内用户，返回受影响行数 */
    public function claimByTg(int $telegramId, int $userId): int
    {
        $this->clearStates();
        return $this->model->update(['author_tg_id' => $telegramId, 'user_id' => 0], ['user_id' => $userId, 'updated_at' => time()]);
    }

    /** 是否存在可认领记录（避免实时 COUNT） */
    public function hasClaimable(int $telegramId): bool
    {
        $this->clearStates();
        return (bool)$this->model->find(['author_tg_id' => $telegramId, 'user_id' => 0], [], 1, 1);
    }

    public function insert(array $row): int
    {
        $this->clearStates();
        return (int)$this->model->insert($row);
    }

    /** @return array 含任意状态（编辑/刷新/下架前的属主校验读取） */
    public function readById(int $id): array
    {
        $this->clearStates();
        return $this->model->read(['id' => $id]);
    }

    /** 属主条件更新（id + user_id），返回受影响行数 */
    public function updateByOwner(int $id, int $userId, array $update): int
    {
        $this->clearStates();
        return $this->model->update(['id' => $id, 'user_id' => $userId], $update);
    }

    /** 某用户 $since 之后创建的记录（防刷检查：限频与近重复比对，行数少无需 COUNT） */
    public function findByUserSince(int $userId, int $since, int $limit = 60): array
    {
        $this->clearStates();
        return $this->model->find(['user_id' => $userId, 'created_at' => ['>=' => $since]], ['id' => -1], 1, $limit);
    }

    /** 我的发布（任意状态） */
    public function findByUser(int $userId, int $limit = 50): array
    {
        $this->clearStates();
        return $this->model->find(['user_id' => $userId], ['id' => -1], 1, $limit);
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

    /** AI 补全扫描：最近 48h 的快速发布记录（attrs 含 ai_pending 标记，内存过滤） */
    public function pendingAi(int $limit = 30): array
    {
        $this->clearStates();
        $rows = $this->model->find([
            'status' => 1,
            'created_at' => ['>=' => time() - 86400 * 2],
        ], ['id' => -1], 1, 200);
        $pending = [];
        foreach ($rows as $row) {
            if (count($pending) >= $limit) {
                break;
            }
            $attrs = (string)($row['attrs'] ?? '');
            if ($attrs !== '' && strpos($attrs, 'ai_pending') !== false) {
                $decoded = unserialize($attrs, ['allowed_classes' => false]);
                if (is_array($decoded) && !empty($decoded['ai_pending'])) {
                    $pending[] = $row;
                }
            }
        }
        return $pending;
    }
}

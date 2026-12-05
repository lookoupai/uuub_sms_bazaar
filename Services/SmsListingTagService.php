<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Plugins\uub_sms_bazaar\Models\SmsListingTagModel;

/**
 * sms_listing_tag 表的原子服务：详情页标签批量读取（两段式查询替代 JOIN）。
 */
final class SmsListingTagService
{
    use StatefulTrait;

    /** @var SmsListingTagModel */
    private $model;

    public function __construct(Container $container)
    {
        $this->model = $container->get(SmsListingTagModel::class);
    }

    /** @return array 指定货源的正常标签 */
    public function findByListingIds(array $listingIds): array
    {
        $this->clearStates();
        $listingIds = array_values(array_map('intval', $listingIds));
        if (!$listingIds) {
            return [];
        }
        return $this->model->find(['listing_id' => $listingIds, 'status' => 0], ['listing_id' => 1], 1, count($listingIds) * 8);
    }

    public function insert(array $row): int
    {
        $this->clearStates();
        return (int)$this->model->insert($row);
    }

    /** 撮合召回用：按 canonical 取正常标签行的 listing_id 集合（走 idx_smt_canonical） */
    public function listingIdsByCanonical(string $canonical, int $limit = 200): array
    {
        $this->clearStates();
        if ($canonical === '') {
            return [];
        }
        $ids = [];
        foreach ($this->model->find(['canonical' => $canonical, 'status' => 0], ['listing_id' => -1], 1, $limit) as $row) {
            $ids[] = (int)$row['listing_id'];
        }
        return $ids;
    }
}

<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;

/**
 * 混合信息流（仿推特单流）：货源/需求按时间归并混排，角标区分供/求。
 * 游标 = 上一页末条的 created_at（纯时间戳）；下一页条件 created_at < ts。
 * 同秒边界：极小概率漏同秒条目（当前写入量级可接受，数据量大后升级双键游标）。
 */
final class FeedService
{
    use StatefulTrait;

    /** @var SmsListingService */
    private $listing;

    /** @var SmsDemandService */
    private $demand;

    /** @var BlockService */
    private $block;

    public function __construct(Container $container)
    {
        $this->listing = $container->get(SmsListingService::class);
        $this->demand = $container->get(SmsDemandService::class);
        $this->block = $container->get(BlockService::class);
    }

    /**
     * @param string $cursor 纯时间戳；空取第一页
     * @param string $kind   all|supply|demand
     * @return array ['items' => [...], 'cursor' => string]
     */
    public function mixed(string $cursor, int $limit, string $kind = 'all', ?array $auth = null,
                          int $tradeType = -1, string $country = '', string $service = ''): array
    {
        $this->clearStates();
        $ts = preg_match('/^\d+$/', $cursor) === 1 ? (int)$cursor : 0;
        $supply = $kind !== 'demand' ? $this->listing->feedBefore($ts, $limit, $tradeType, $country, $service) : [];
        $demand = $kind !== 'supply' ? $this->demand->feedBefore($ts, $limit, $tradeType, $country, $service) : [];
        /* 拉黑过滤在归并前的原始行上做（行含 user_id/author_tg_id 键） */
        if ($auth !== null) {
            $supply = $this->block->filterRows($auth, $supply);
            $demand = $this->block->filterRows($auth, $demand);
        }
        $merged = [];
        $si = 0;
        $di = 0;
        while (count($merged) < $limit && ($si < count($supply) || $di < count($demand))) {
            $s = $si < count($supply) ? $supply[$si] : null;
            $d = $di < count($demand) ? $demand[$di] : null;
            /* 时间倒序归并；并列时货源优先保证稳定 */
            if ($d === null || ($s !== null && (int)$s['created_at'] >= (int)$d['created_at'])) {
                $merged[] = ['type' => 'supply', 'row' => $s];
                $si++;
            } else {
                $merged[] = ['type' => 'demand', 'row' => $d];
                $di++;
            }
        }
        $items = [];
        foreach ($merged as $entry) {
            $items[] = $this->formatCard($entry['type'], $entry['row']);
        }
        $nextCursor = '';
        if ($si < count($supply) || $di < count($demand)) {
            $nextCursor = (string)(int)$merged[count($merged) - 1]['row']['created_at'];
        }
        return ['items' => $items, 'cursor' => $nextCursor];
    }

    /** 卡片统一形态：type(supply|demand) + 展示字段 */
    private function formatCard(string $type, array $row): array
    {
        if ($type === 'supply') {
            return ['type' => 'supply', 'id' => (int)$row['id'], 'trade_type' => (int)$row['trade_type'],
                'country' => (string)$row['country_iso2'], 'service' => (string)$row['canonical_service'],
                'title' => (string)$row['title'], 'description' => (string)$row['description'], 'price_min' => (float)$row['price_min'], 'price_max' => (float)$row['price_max'],
                'currency' => (string)$row['currency'], 'contact' => (string)$row['contact'],
                'author_tg_id' => (int)$row['author_tg_id'], 'expire_at' => (int)$row['expire_at'], 'created_at' => (int)$row['created_at']];
        }
        return ['type' => 'demand', 'id' => (int)$row['id'], 'trade_type' => (int)$row['trade_type'],
            'country' => (string)$row['country_iso2'], 'service' => (string)$row['canonical_service'],
            'description' => (string)$row['description'], 'budget_max' => (float)$row['budget_max'],
            'currency' => (string)$row['currency'], 'quantity' => (int)$row['quantity'],
            'need_second' => (int)$row['need_second'], 'contact' => (string)$row['contact'],
            'author_tg_id' => (int)$row['author_tg_id'], 'expire_at' => (int)$row['expire_at'], 'created_at' => (int)$row['created_at']];
    }
}

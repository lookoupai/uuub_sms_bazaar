<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;

/**
 * 撮合引擎（Phase 1 L0 降级模式）：别名表实体抽取 + 规则打分。
 * Phase 2 接 AI 流水线后，抽取层换 jev intent + L2 extract，打分框架不变。
 */
final class MatchService
{
    use StatefulTrait;

    /** @var EntityAliasService */
    private $alias;

    /** @var SmsListingService */
    private $listing;

    /** @var SmsListingTagService */
    private $tags;

    /** @var SmsDemandService */
    private $demand;

    public function __construct(Container $container)
    {
        $this->alias = $container->get(EntityAliasService::class);
        $this->listing = $container->get(SmsListingService::class);
        $this->tags = $container->get(SmsListingTagService::class);
        $this->demand = $container->get(SmsDemandService::class);
    }

    /**
     * 自动打标：从文本抽取平台/类目 canonical 集合（别名库 L0），供上架时写入 tag 表。
     * 排除 $exclude（主服务已单列）；最多 10 个。
     *
     * @return string[]
     */
    public function tagsForText(string $text, string $exclude = ''): array
    {
        $this->clearStates();
        $entities = $this->extractEntities($text);
        $tags = array_merge($entities['platforms'], $entities['categories']);
        $tags = array_values(array_unique(array_diff($tags, [$exclude])));
        return array_slice($tags, 0, 10);
    }

    /** 撮合种子值清洗：仅保留非空字符串（AI 归一字段可能混入 null/数字） */
    private function seedValues(array $values): array
    {
        $clean = [];
        foreach ($values as $value) {
            if (is_string($value) && $value !== '') {
                $clean[] = $value;
            }
        }
        return $clean;
    }

    /**
     * L0 实体抽取：别名表逐条扫描文本（长别名优先避免"美国"被"国"类截断误命中）。
     * 纯 ASCII 别名（wa/tg/+84 区号等）加词边界锚定：紧邻字母/数字/_/@/+ 的出现作废，
     * 防 @用户名内部误命中（如 @wangtianyou_bot 里的 wa 幽灵命中 whatsapp 平台）。
     *
     * @return array ['countries' => string[], 'platforms' => string[], 'categories' => string[]]
     */
    public function extractEntities(string $text): array
    {
        $this->clearStates();
        $result = ['countries' => [], 'platforms' => [], 'categories' => []];
        if ($text === '') {
            return $result;
        }
        $normalized = mb_strtolower($text, 'UTF-8');
        $aliases = $this->alias->activeByTypes([EntityAliasService::TYPE_CATEGORY, EntityAliasService::TYPE_PLATFORM, EntityAliasService::TYPE_COUNTRY]);
        /* 按别名长度倒序，长词优先 */
        usort($aliases, function ($a, $b) {
            return strlen((string)$b['alias']) <=> strlen((string)$a['alias']);
        });
        $usedRanges = [];
        foreach ($aliases as $row) {
            $needle = mb_strtolower((string)$row['alias'], 'UTF-8');
            if ($needle === '') {
                continue;
            }
            if (preg_match('/^[a-z0-9+]+$/', $needle) === 1) {
                /* 锚定正则一次定位首个合法命中：无效位置（用户名/单词内部）由前后断言自动跳过 */
                if (preg_match('/(?<![a-z0-9_@+])' . preg_quote($needle, '/') . '(?![a-z0-9_@+])/', $normalized, $m, PREG_OFFSET_CAPTURE) !== 1) {
                    continue;
                }
                $pos = (int)$m[0][1];
                $end = $pos + strlen($needle);
            } else {
                /* UTF-8 自同步：字节级 strpos 不会在多字节字符内部假命中 */
                $pos = strpos($normalized, $needle);
                if ($pos === false) {
                    continue;
                }
                $end = $pos + strlen($needle);
            }
            /* 已被更长别名覆盖的区间跳过（简单区间去重，统一字节偏移口径） */
            $overlap = false;
            foreach ($usedRanges as $range) {
                if ($pos < $range[1] && $range[0] < $end) {
                    $overlap = true;
                    break;
                }
            }
            if ($overlap) {
                continue;
            }
            $usedRanges[] = [$pos, $end];
            $type = (int)$row['entity_type'];
            if ($type === EntityAliasService::TYPE_COUNTRY) {
                $result['countries'][] = strtoupper((string)$row['canonical']);
            } elseif ($type === EntityAliasService::TYPE_PLATFORM) {
                $result['platforms'][] = (string)$row['canonical'];
                if ((string)$row['parent'] !== '') {
                    $result['categories'][] = (string)$row['parent'];
                }
            } else {
                $result['categories'][] = (string)$row['canonical'];
            }
        }
        $result['countries'] = array_values(array_unique($result['countries']));
        $result['platforms'] = array_values(array_unique($result['platforms']));
        $result['categories'] = array_values(array_unique($result['categories']));
        return $result;
    }

    /**
     * 规则撮合：候选集按服务/国家索引捞取后内存打分。
     *
     * @return array 按分排序的 listing 行（附 score）
     */
    public function match(string $text, int $limit, int $excludeAuthorTgId = 0, array $seed = []): array
    {
        $this->clearStates();
        $entities = $this->extractEntities($text);
        if ($seed) {
            /* AI 归一字段参与撮合（后台 ai_match_seed 开关，仅需求发布侧传入）：
               并入抽取实体，弥补别名表认不出的新黑话；值统一做字符串清洗防脏数据 */
            $entities['countries'] = array_values(array_unique(array_merge(
                $entities['countries'], $this->seedValues((array)($seed['countries'] ?? [])))));
            $entities['platforms'] = array_values(array_unique(array_merge(
                $entities['platforms'], $this->seedValues((array)($seed['platforms'] ?? [])))));
        }
        $now = time();
        /* 候选集：平台/类目主字段 + tag 表两段式召回 + 近期活跃兜底，三路合并去重。
           近期兜底必须始终参与：服务未填明的类目级记录（canonical_service 空、无标签）
           只能靠它进候选，由打分过滤相关性 */
        $candidates = [];
        $seen = [];
        $services = array_merge($entities['platforms'], $entities['categories']);
        foreach ($services as $canonical) {
            foreach ($this->listing->feed(0, 100, -1, '', $canonical) as $row) {
                if (!isset($seen[$row['id']])) {
                    $seen[$row['id']] = true;
                    $candidates[] = $row;
                }
            }
            foreach ($this->tags->listingIdsByCanonical($canonical) as $listingId) {
                if (isset($seen[$listingId])) {
                    continue;
                }
                $row = $this->listing->readById($listingId);
                if ($row && (int)$row['status'] === 1) {
                    $seen[$listingId] = true;
                    $candidates[] = $row;
                }
            }
        }
        foreach ($this->listing->feed(0, 100, -1, '', '') as $row) {
            if (!isset($seen[$row['id']])) {
                $seen[$row['id']] = true;
                $candidates[] = $row;
            }
        }
        $scored = [];
        foreach ($candidates as $row) {
            if ((int)$row['expire_at'] > 0 && (int)$row['expire_at'] < $now) {
                continue;
            }
            /* 同作者自配豁免：需求作者自己的货源不进撮合结果（拆分同胞/一人供需两侧） */
            if ($excludeAuthorTgId > 0 && (int)($row['author_tg_id'] ?? 0) === $excludeAuthorTgId) {
                continue;
            }
            $score = $this->score($row, $entities, $now);
            /* 最低分阈值 3：至少一个强信号（国家精确/平台精确/多国家精确）才回复，
               避免纯新鲜度凑分的无关货源混入结果 */
            if ($score < 3) {
                continue;
            }
            $row['score'] = $score;
            $scored[] = $row;
        }
        usort($scored, function ($a, $b) {
            return $b['score'] <=> $a['score'];
        });
        return array_slice($scored, 0, max(1, $limit));
    }

    /**
     * 反向撮合：给定上架货源行，返回匹配的开放需求行。
     * 口径与 NotifyService::rematchNotify 一致：品类一致 + 国家（相等/货源GL/需求不限）+
     * 服务层级互认（servicesCompatible），取最新 $limit 条。
     *
     * @return array demand 行
     */
    public function matchDemands(array $listing, int $limit): array
    {
        $this->clearStates();
        $now = time();
        $country = (string)$listing['country_iso2'];
        $service = (string)$listing['canonical_service'];
        $listingAuthorTgId = (int)($listing['author_tg_id'] ?? 0);
        $matched = [];
        foreach ($this->demand->feed(0, 100, (int)$listing['trade_type'], '', '') as $row) {
            if (count($matched) >= max(1, $limit)) {
                break;
            }
            if ((int)$row['expire_at'] > 0 && (int)$row['expire_at'] < $now) {
                continue;
            }
            /* 同作者自配豁免：货源作者自己的求购不进反向匹配（拆分同胞/一人供需两侧） */
            if ($listingAuthorTgId > 0 && (int)($row['author_tg_id'] ?? 0) === $listingAuthorTgId) {
                continue;
            }
            $demandCountry = (string)$row['country_iso2'];
            /* 求购方国家为 GL（全球/不限）时豁免国家过滤——GL 是"不限国家"而非一个具体国家 */
            if ($demandCountry !== '' && $demandCountry !== 'GL' && $country !== 'GL' && $demandCountry !== $country) {
                continue;
            }
            if (!$this->alias->servicesCompatible($service, (string)$row['canonical_service'])) {
                continue;
            }
            $matched[] = $row;
        }
        return $matched;
    }

    /**
     * 同类货源：服务层级互认为硬条件（与 matchDemands 同口径，空服务按相容放行），
     * 国家相容 + 服务全等 + 新鲜度加分排序，排除自身；详情页"同类供应"区块用。
     * feed 已过滤 status=1 且未过期。
     *
     * @return array listing 行（附 rank）
     */
    public function similarListings(array $listing, int $limit): array
    {
        $this->clearStates();
        $ownId = (int)$listing['id'];
        $service = (string)$listing['canonical_service'];
        $ownCountries = $this->countriesOf($listing);
        $now = time();
        $scored = [];
        foreach ($this->listing->feed(0, 100, -1, '', '') as $row) {
            if ((int)$row['id'] === $ownId
                || !$this->alias->servicesCompatible($service, (string)$row['canonical_service'])) {
                continue;
            }
            $rowCountries = $this->countriesOf($row);
            $countryHit = $ownCountries === [] || $rowCountries === []
                || in_array('GL', $ownCountries, true) || in_array('GL', $rowCountries, true)
                || (bool)array_intersect($ownCountries, $rowCountries);
            $serviceExact = $service !== '' && (string)$row['canonical_service'] === $service;
            /* 强信号门槛：国家相容或服务全等至少其一——类目父子相容但跨国又跨服务的行（如 US whatsapp vs CN sms）不作为"同类" */
            if (!$countryHit && !$serviceExact) {
                continue;
            }
            $row['rank'] = ($countryHit ? 3 : 0)
                + ($serviceExact ? 2 : 0)
                + ($now - (int)$row['created_at'] < 86400 ? 1 : 0);
            $scored[] = $row;
        }
        usort($scored, function ($a, $b) {
            return $b['rank'] <=> $a['rank'];
        });
        return array_slice($scored, 0, max(1, $limit));
    }

    /**
     * 同类需求：服务层级互认为硬条件（同上），国家/品类相容加分排序，排除自身；
     * 详情页"同类需求"区块用（demand 无 attrs，国家按单码/GL 语义判定）。
     */
    public function similarDemands(array $demand, int $limit): array
    {
        $this->clearStates();
        $ownId = (int)$demand['id'];
        $service = (string)$demand['canonical_service'];
        $ownCountry = (string)$demand['country_iso2'];
        $ownTrade = (int)$demand['trade_type'];
        $now = time();
        $scored = [];
        foreach ($this->demand->feed(0, 100, -1, '', '') as $row) {
            if ((int)$row['id'] === $ownId
                || !$this->alias->servicesCompatible($service, (string)$row['canonical_service'])) {
                continue;
            }
            $rowCountry = (string)$row['country_iso2'];
            $countryHit = $ownCountry === '' || $rowCountry === ''
                || $ownCountry === 'GL' || $rowCountry === 'GL' || $ownCountry === $rowCountry;
            $serviceExact = $service !== '' && (string)$row['canonical_service'] === $service;
            /* 强信号门槛同 similarListings：纯类目相容且国家不同的需求不算"同类" */
            if (!$countryHit && !$serviceExact) {
                continue;
            }
            $row['rank'] = ($countryHit ? 3 : 0)
                + ($serviceExact ? 2 : 0)
                + ($ownTrade === (int)$row['trade_type'] ? 1 : 0)
                + ($now - (int)$row['created_at'] < 86400 ? 1 : 0);
            $scored[] = $row;
        }
        usort($scored, function ($a, $b) {
            return $b['rank'] <=> $a['rank'];
        });
        return array_slice($scored, 0, max(1, $limit));
    }

    /** v3 §十 规则分的 L0 简化：国家/服务/新鲜度/置顶；多国家货源（GL + attrs.countries）精确命中 */
    private function score(array $row, array $entities, int $now): int
    {
        $score = 0;
        $country = (string)$row['country_iso2'];
        if ($country === 'GL') {
            /* 多国家货源：attrs.countries 含需求国家 → 精确分；纯全球通配 → 部分分 */
            $listed = $this->countriesOf($row);
            if ($entities['countries'] && array_intersect($entities['countries'], $listed)) {
                $score += 3;
            } elseif ($entities['countries']) {
                $score += 1;
            }
        } elseif (in_array($country, $entities['countries'], true)) {
            $score += 3;
        }
        $service = (string)$row['canonical_service'];
        /* 平台精确与类目精确同权：sms/account/email 这类类目型服务由"接码"等类目词映射到
           categories，只有一并检查才能拿到精度分（旧逻辑只查 platforms，类目型货源在类目
           语境里永远 0 精度分，甚至不如 service 为空的记录） */
        if ($service !== '' && (in_array($service, $entities['platforms'], true)
                || in_array($service, $entities['categories'], true))) {
            $score += 3;
        } elseif ($service === '' && $entities['categories']) {
            $score += 1;
        }
        if ($now - (int)$row['created_at'] < 86400) {
            $score += 1;
        }
        $score += (int)$row['is_pinned'];
        return $score;
    }

    /** @return string[] 货源的国家集合：GL 时解 attrs.countries，否则 [country] */
    private function countriesOf(array $row): array
    {
        if ((string)$row['country_iso2'] !== 'GL') {
            return [(string)$row['country_iso2']];
        }
        $attrs = (string)($row['attrs'] ?? '');
        if ($attrs !== '') {
            $decoded = unserialize($attrs, ['allowed_classes' => false]);
            if (is_array($decoded) && !empty($decoded['countries']) && is_array($decoded['countries'])) {
                return array_map('strval', $decoded['countries']);
            }
        }
        return [];
    }
}

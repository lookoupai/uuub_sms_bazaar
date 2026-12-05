<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Framework\Exception\BusinessException;
use Plugins\uub_sms_bazaar\Support\ContentFingerprint;

/**
 * 发布业务：手选字段模式（Phase 0/C），经原子服务落库。
 * 防刷第一层：限频（publish_hourly_limit）+ 精确去重（md5）+ 近似去重（simhash 海明距离≤3，同作者 24h）。
 * AI 流水线（Phase 2）与管理员导入复用同一校验口径。
 */
final class PublishService
{
    use StatefulTrait;

    private const TRADE_KEYS = [0 => 'sms', 1 => 'account', 2 => 'mixed', 3 => 'other', 4 => 'email'];

    /** 有效期预设档位（天）：「我的」自助修改可选值，上限 90 天防长期陈货 */
    public const EXPIRY_DAY_CHOICES = [3, 7, 30, 90];

    /** @var SmsBazaarSettingsService */
    private $settings;

    /** @var SmsListingService */
    private $listing;

    /** @var SmsDemandService */
    private $demand;

    /** @var SmsListingTagService */
    private $tags;

    /** @var EntityAliasService */
    private $alias;

    /** @var NotifyService */
    private $notify;

    /** @var MatchService */
    private $match;

    public function __construct(Container $container)
    {
        $this->settings = $container->get(SmsBazaarSettingsService::class);
        $this->listing = $container->get(SmsListingService::class);
        $this->demand = $container->get(SmsDemandService::class);
        $this->tags = $container->get(SmsListingTagService::class);
        $this->alias = $container->get(EntityAliasService::class);
        $this->notify = $container->get(NotifyService::class);
        $this->match = $container->get(MatchService::class);
    }

    /**
     * @param array $auth TelegramAuthService::authenticate 结果（user/telegram_id）
     * @param array $input 表单输入
     *
     * @return array ['id' => int, 'status' => int]
     */
    /**
     * 一步快速发布（仿推特）：正文 + 联系方式立即上架。
     * L0 同步：实体抽取（国家/服务/标签）+ 归一 + 打标 + 防刷；title = 原文前 60 字。
     * AI 异步补全：attrs 携带 ai_pending 标记，由 cron enrich 任务精细抽取后覆盖 fallback 字段。
     *
     * @return array ['id' => int]
     */
    public function quickPublish(array $auth, string $text, string $contact): array
    {
        $this->clearStates();
        $config = $this->settings->configuration();
        if (empty($config['trade_switch']['sms'])) {
            throw new BusinessException('uub_sms_trade_disabled', 7);
        }
        $title = mb_substr(trim($text), 0, 60, 'UTF-8');
        if ($title === '') {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        /* 防刷复用：限频 + 24h 精确/近似去重 */
        $userId = (int)$auth['user']['id'];
        $now = time();
        $this->assertNotSpam($this->listing->findByUserSince($userId, $now - 86400), $title . ' ' . $text . ' ' . $contact);
        $this->assertRateLimit($userId, $config);
        /* L0 同步归一：国家/服务/标签全部来自别名库实体抽取 */
        $entities = $this->match->extractEntities($text);
        $countries = $entities['countries'];
        $country = count($countries) > 1 ? 'GL' : ($countries[0] ?? '');
        $service = $entities['platforms'][0] ?? '';
        $attrs = ['ai_pending' => 1];
        if (count($countries) > 1) {
            $attrs['countries'] = $countries;
        }
        $listingId = $this->listing->insert([
            'user_id' => $userId,
            'author_tg_id' => (int)$auth['telegram_id'],
            'role_tag' => 0,
            'trade_type' => 0,
            'country_iso2' => $country,
            'canonical_service' => $service,
            'title' => $title,
            'description' => mb_substr($text, 0, 500, 'UTF-8'),
            'attrs' => serialize($attrs),
            'price_min' => 0,
            'price_max' => 0,
            'currency' => 'USD',
            'stock_status' => 1,
            'support_second' => 2,
            'number_type' => 0,
            'contact' => $contact,
            'contact_key' => md5(ContentFingerprint::normalizeContact($contact)),
            'fingerprint' => ContentFingerprint::simhash($title . ' ' . $text . ' ' . $contact),
            'source_ingest_id' => 0,
            'source_type' => 4,
            'refresh_at' => $now,
            'status' => 1,
            'expire_at' => $now + (int)$config['expire_hours'] * 3600,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        /* 自动打标（L0） */
        foreach ($this->match->tagsForText($title . ' ' . $text . ' ' . $contact, $service) as $tagCode) {
            $this->tags->insert(['listing_id' => $listingId, 'canonical' => $tagCode, 'tag_type' => 0, 'status' => 0]);
        }
        /* 上架即推：频道同步（原文版）+ 反匹配（归一字段已可用）+ 回执 */
        $row = $this->listing->readById($listingId);
        $this->notify->rematchNotify($row);
        $this->notify->announceListing($row);
        return ['id' => $listingId];
    }

    /**
     * @param array $input 表单输入
     */
    public function publishListing(array $auth, array $input): array
    {
        $this->clearStates();
        $config = $this->settings->configuration();
        $tradeType = $this->assertTradeOpen((int)($input['trade_type'] ?? -1), $config);
        $title = $this->assertTitle((string)($input['title'] ?? ''));
        $contact = (string)($input['contact'] ?? '');
        if ($contact === '' || mb_strlen($contact, 'UTF-8') > 255) {
            throw new BusinessException('uub_sms_contact_required', 7);
        }
        $description = (string)($input['description'] ?? '');
        if (mb_strlen($description, 'UTF-8') > 500) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        list($priceMin, $priceMax) = $this->assertPrices($input);
        /* 国家支持多值（美国,英国 → 主字段 GL + attrs.countries 精确列表）；服务支持别名 */
        $countries = $this->alias->resolveCountries((string)($input['country'] ?? ''));
        $country = count($countries) > 1 ? 'GL' : ($countries[0] ?? '');
        $service = $this->alias->resolveService((string)($input['service'] ?? ''));
        $attrs = count($countries) > 1 ? ['countries' => $countries] : [];
        if (!in_array((int)($input['stock_status'] ?? 1), [0, 1, 2, 3], true)
            || !in_array((int)($input['support_second'] ?? 2), [0, 1, 2], true)
            || !in_array((int)($input['number_type'] ?? 0), [0, 1, 2, 3], true)
            || !in_array((int)($input['role_tag'] ?? 0), [0, 1], true)) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        $currency = strtoupper((string)($input['currency'] ?? 'USD'));
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        $tagCodes = [];
        foreach ((array)($input['tags'] ?? []) as $code) {
            $code = (string)$code;
            if (preg_match('/^[a-z0-9_]{1,64}$/D', $code) !== 1) {
                throw new BusinessException('uub_sms_param_invalid', 7);
            }
            $tagCodes[] = $code;
        }
        if (count($tagCodes) > 10) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        $now = time();
        $userId = (int)$auth['user']['id'];
        $this->assertNotSpam($this->listing->findByUserSince($userId, $now - 86400), $title . ' ' . $description . ' ' . $contact);
        $this->assertRateLimit($userId, $config);
        $row = [
            'user_id' => $userId,
            'author_tg_id' => (int)$auth['telegram_id'],
            'role_tag' => (int)($input['role_tag'] ?? 0),
            'trade_type' => $tradeType,
            'country_iso2' => $country,
            'canonical_service' => $service,
            'title' => $title,
            'description' => $description,
            'attrs' => $attrs ? serialize($attrs) : '',
            'price_min' => $priceMin,
            'price_max' => $priceMax,
            'currency' => $currency,
            'stock_status' => (int)($input['stock_status'] ?? 1),
            'support_second' => (int)($input['support_second'] ?? 2),
            'number_type' => (int)($input['number_type'] ?? 0),
            'contact' => $contact,
            'contact_key' => md5(ContentFingerprint::normalizeContact($contact)),
            'fingerprint' => ContentFingerprint::simhash($title . ' ' . $description . ' ' . $contact),
            'source_type' => 4,
            'refresh_at' => $now,
            'status' => !empty($config['require_audit']) ? 2 : 1,
            'expire_at' => $now + (int)$config['expire_hours'] * 3600,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $listingId = $this->listing->insert($row);
        /* 用户手填标签 + 文本自动打标（L0 实体抽取，零 AI 成本） */
        $tagCodes = array_values(array_unique(array_merge($tagCodes,
            $this->match->tagsForText($title . ' ' . $description . ' ' . $contact, $service))));
        $tagCodes = array_slice($tagCodes, 0, 10);
        foreach ($tagCodes as $code) {
            $this->tags->insert(['listing_id' => $listingId, 'canonical' => $code, 'tag_type' => 0, 'status' => 0]);
        }
        /* 频道同步 + 反匹配通知（审核模式时不通知，上架时再触发） */
        if ((int)$row['status'] === 1) {
            $this->notify->rematchNotify($this->listing->readById($listingId));
            $this->notify->announceListing($this->listing->readById($listingId));
        }
        return ['id' => $listingId, 'status' => $row['status']];
    }

    /** @return array ['id' => int] */
    public function publishDemand(array $auth, array $input): array
    {
        $this->clearStates();
        $config = $this->settings->configuration();
        $tradeType = $this->assertTradeOpen((int)($input['trade_type'] ?? -1), $config);
        $contact = (string)($input['contact'] ?? '');
        if ($contact === '' || mb_strlen($contact, 'UTF-8') > 255) {
            throw new BusinessException('uub_sms_contact_required', 7);
        }
        $description = (string)($input['description'] ?? '');
        if (mb_strlen($description, 'UTF-8') > 500) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        $countries = $this->alias->resolveCountries((string)($input['country'] ?? ''));
        /* 求购多国家 = 宽泛需求，主字段 GL 即可（无需 attrs，匹配语义为不限单一国家） */
        $country = count($countries) > 1 ? 'GL' : ($countries[0] ?? '');
        $service = $this->alias->resolveService((string)($input['service'] ?? ''));
        $budget = (float)($input['budget_max'] ?? 0);
        if ($budget < 0 || $budget > 999999.9999
            || !in_array((int)($input['need_second'] ?? 2), [0, 1, 2], true)) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        $now = time();
        $userId = (int)$auth['user']['id'];
        $this->assertNotSpam($this->demand->findByUserSince($userId, $now - 86400), $description . ' ' . $contact . ' ' . $country . ' ' . $service);
        $this->assertRateLimit($userId, $config);
        $row = [
            'user_id' => $userId,
            'author_tg_id' => (int)$auth['telegram_id'],
            'trade_type' => $tradeType,
            'country_iso2' => $country,
            'canonical_service' => $service,
            'budget_max' => $budget,
            'currency' => 'USD',
            'need_second' => (int)($input['need_second'] ?? 2),
            'quantity' => max(0, (int)($input['quantity'] ?? 0)),
            'description' => $description,
            'contact' => $contact,
            'contact_key' => md5(ContentFingerprint::normalizeContact($contact)),
            'fingerprint' => ContentFingerprint::simhash($description . ' ' . $contact . ' ' . $country . ' ' . $service),
            'source_type' => 4,
            'status' => 1,
            'expire_at' => $now + (int)$config['expire_hours'] * 3600,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $demandId = $this->demand->insert($row);
        /* 频道同步：Mini App 发布的求购同样进频道曝光 */
        $this->notify->announceDemand($this->demand->readById($demandId));
        return ['id' => $demandId];
    }

    public function editListing(int $userId, int $listingId, array $input): void
    {
        $this->clearStates();
        $row = $this->ownedListing($userId, $listingId);
        $update = ['updated_at' => time()];
        if (isset($input['title'])) {
            $update['title'] = $this->assertTitle((string)$input['title']);
        }
        foreach (['description', 'contact'] as $field) {
            if (isset($input[$field])) {
                $value = (string)$input[$field];
                if ($value === '' && $field === 'contact') {
                    throw new BusinessException('uub_sms_contact_required', 7);
                }
                if (mb_strlen($value, 'UTF-8') > ($field === 'description' ? 500 : 255)) {
                    throw new BusinessException('uub_sms_param_invalid', 7);
                }
                $update[$field] = $value;
            }
        }
        if (isset($input['contact'])) {
            $update['contact_key'] = md5(ContentFingerprint::normalizeContact((string)$input['contact']));
        }
        if (isset($input['stock_status'])) {
            if (!in_array((int)$input['stock_status'], [0, 1, 2, 3], true)) {
                throw new BusinessException('uub_sms_param_invalid', 7);
            }
            $update['stock_status'] = (int)$input['stock_status'];
        }
        if (isset($input['price_min']) || isset($input['price_max'])) {
            list($priceMin, $priceMax) = $this->assertPrices($input + ['price_min' => $row['price_min'], 'price_max' => $row['price_max']]);
            $update['price_min'] = $priceMin;
            $update['price_max'] = $priceMax;
        }
        $this->listing->updateByOwner($listingId, $userId, $update);
    }

    public function refreshListing(int $userId, int $listingId): void
    {
        $this->clearStates();
        $row = $this->ownedListing($userId, $listingId);
        $config = $this->settings->configuration();
        $cooldown = (int)$config['refresh_cooldown_hours'] * 3600;
        if (time() - (int)$row['refresh_at'] < $cooldown) {
            throw new BusinessException('uub_sms_refresh_cooldown', 7);
        }
        $now = time();
        // 刷新同时续期（业务语义：把货顶回前面并延长曝光窗口）
        $this->listing->updateByOwner($listingId, $userId, [
            'refresh_at' => $now,
            'expire_at' => $now + (int)$config['expire_hours'] * 3600,
            'updated_at' => $now,
        ]);
    }

    public function offlineListing(int $userId, int $listingId): void
    {
        $this->clearStates();
        $this->ownedListing($userId, $listingId);
        $this->listing->updateByOwner($listingId, $userId, ['status' => 0, 'updated_at' => time()]);
    }

    /** 自助修改有效期（预设档位，从当前时间起算；未下架的过期记录借此重新生效，与刷新机制独立） */
    public function setListingExpiry(int $userId, int $listingId, int $days): void
    {
        if (!in_array($days, self::EXPIRY_DAY_CHOICES, true)) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        $this->clearStates();
        $now = time();
        $this->listing->updateByOwner($listingId, $userId, ['expire_at' => $now + $days * 86400, 'updated_at' => $now]);
    }

    /** 需求自助修改有效期（口径同 setListingExpiry；未认领记录 user_id=0 不可管理，同 closeDemand） */
    public function setDemandExpiry(int $userId, int $demandId, int $days): void
    {
        if (!in_array($days, self::EXPIRY_DAY_CHOICES, true)) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        $this->clearStates();
        $row = $this->demand->readById($demandId);
        if (!$row || (int)$row['user_id'] !== $userId) {
            throw new BusinessException('uub_sms_not_owner', 7);
        }
        $now = time();
        $this->demand->updateByOwner($demandId, $userId, ['expire_at' => $now + $days * 86400, 'updated_at' => $now]);
    }

    /** 需求编辑（说明/联系方式/预算），属主校验同 closeDemand；联系方式变更同步重算 contact_key */
    public function editDemand(int $userId, int $demandId, array $input): void
    {
        $this->clearStates();
        $row = $this->demand->readById($demandId);
        if (!$row || (int)$row['user_id'] !== $userId) {
            throw new BusinessException('uub_sms_not_owner', 7);
        }
        $description = trim((string)($input['description'] ?? ''));
        if ($description === '' || mb_strlen($description, 'UTF-8') > 500) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        $contact = (string)($input['contact'] ?? '');
        if ($contact === '' || mb_strlen($contact, 'UTF-8') > 255) {
            throw new BusinessException('uub_sms_contact_required', 7);
        }
        $budget = (float)($input['budget_max'] ?? 0);
        if ($budget < 0 || $budget > 999999.9999) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        $this->demand->updateByOwner($demandId, $userId, [
            'description' => $description,
            'contact' => $contact,
            'contact_key' => md5(ContentFingerprint::normalizeContact($contact)),
            'budget_max' => $budget,
            'updated_at' => time(),
        ]);
    }

    public function closeDemand(int $userId, int $demandId): void
    {
        $this->clearStates();
        $row = $this->demand->readById($demandId);
        if (!$row || (int)$row['user_id'] !== $userId) {
            throw new BusinessException('uub_sms_not_owner', 7);
        }
        $this->demand->updateByOwner($demandId, $userId, ['status' => 0, 'updated_at' => time()]);
    }

    /** 我的页数据聚合 */
    public function my(array $auth): array
    {
        $this->clearStates();
        $userId = (int)$auth['user']['id'];
        return [
            'listings' => $this->listing->findByUser($userId),
            'demands' => $this->demand->findByUser($userId),
        ];
    }

    /** @return int 品类值，未开放抛业务异常 */
    private function assertTradeOpen(int $tradeType, array $config): int
    {
        if (!isset(self::TRADE_KEYS[$tradeType]) || empty($config['trade_switch'][self::TRADE_KEYS[$tradeType]])) {
            throw new BusinessException('uub_sms_trade_disabled', 7);
        }
        return $tradeType;
    }

    /** @return string 校验长度后的标题 */
    private function assertTitle(string $title): string
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title, 'UTF-8') > 200) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        return $title;
    }

    /** @return array [min, max] */
    private function assertPrices(array $input): array
    {
        $min = (float)($input['price_min'] ?? 0);
        $max = (float)($input['price_max'] ?? 0);
        if ($min < 0 || $max < 0 || $min > 999999.9999 || $max > 999999.9999 || ($max > 0 && $max < $min)) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        return [$min, $max];
    }

    /** 限频：近 1 小时发布数（货源+需求合计）达到上限即拒绝 */
    private function assertRateLimit(int $userId, array $config): void
    {
        $limit = (int)($config['publish_hourly_limit'] ?? 10);
        if ($limit <= 0) {
            return;
        }
        $since = time() - 3600;
        $recent = array_merge(
            $this->listing->findByUserSince($userId, $since, $limit),
            $this->demand->findByUserSince($userId, $since, $limit)
        );
        if (count($recent) >= $limit) {
            throw new BusinessException('uub_sms_rate_limited', 7);
        }
    }

    /** 精确与近似去重：同作者 24h 内同 md5 或 simhash 海明距离≤3 拒绝 */
    private function assertNotSpam(array $recentRows, string $content): void
    {
        $exact = ContentFingerprint::exact($content);
        $fingerprint = ContentFingerprint::simhash($content);
        foreach ($recentRows as $row) {
            $stored = (string)($row['title'] ?? '') . ' ' . (string)($row['description'] ?? '') . ' ' . (string)($row['contact'] ?? '');
            if (ContentFingerprint::exact($stored) === $exact) {
                throw new BusinessException('uub_sms_duplicate_content', 7);
            }
            if ((string)$row['fingerprint'] !== '' && ContentFingerprint::hamming((string)$row['fingerprint'], $fingerprint) <= 3) {
                throw new BusinessException('uub_sms_duplicate_content', 7);
            }
        }
    }

    /** 属主校验后的货源行 */
    private function ownedListing(int $userId, int $listingId): array
    {
        $row = $this->listing->readById($listingId);
        if (!$row || (int)$row['user_id'] !== $userId) {
            throw new BusinessException('uub_sms_not_owner', 7);
        }
        return $row;
    }
}

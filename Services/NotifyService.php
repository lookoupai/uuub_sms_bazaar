<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use App\Interfaces\LanguageLoaderInterface;
use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Plugins\uub_sms_bazaar\Support\ContentFingerprint;

/**
 * 通知业务：频道同步（新货源曝光）+ 反匹配通知（新货源命中开放需求时提醒求购者）。
 * 全部失败静默（Bot 通道不影响主业务）；私聊通知只对已 /start 用户生效（平台限制，见踩坑记录）。
 * 防轰炸链（v3 §11.2）：每小时兜底上限 → 同指纹抑制窗口（用户自配）→ 反匹配间隔 → 通知偏好。
 * Bot 文案统一走语言包（text()），语言跟随当前请求（Webhook=站点默认，API=发布者语言）。
 */
final class NotifyService
{
    use StatefulTrait;

    /** @var Container */
    private $container;

    /** @var SmsBazaarSettingsService */
    private $settings;

    /** @var TelegramBotService */
    private $bot;

    /** @var SmsDemandService */
    private $demand;

    /** @var SmsNotifyPrefService */
    private $pref;

    /** @var SmsNotifyLedgerService */
    private $ledger;

    /** @var SmsTgBindingService */
    private $binding;

    /** @var EntityAliasService */
    private $alias;

    /** @var LanguageLoaderInterface */
    private $language;

    public function __construct(Container $container)
    {
        $this->container = $container;
        $this->settings = $container->get(SmsBazaarSettingsService::class);
        $this->bot = $container->get(TelegramBotService::class);
        $this->demand = $container->get(SmsDemandService::class);
        $this->pref = $container->get(SmsNotifyPrefService::class);
        $this->ledger = $container->get(SmsNotifyLedgerService::class);
        $this->binding = $container->get(SmsTgBindingService::class);
        $this->alias = $container->get(EntityAliasService::class);
        $this->language = $container->get(LanguageLoaderInterface::class);
    }

    /**
     * Bot 文案取词（流水线/通知共用入口）。HTTP 请求语言包已由 LanguageMiddleware 加载；
     * CLI（bin/sms_pipeline.php）无中间件，此处按站点默认语言补加载一次。
     */
    /** @var \App\I18n\LanguageManager|null 专用前台语言包管理器（与请求包隔离，见 frontendLang()） */
    private $frontendLang = null;

    public function text(string $key, array $replacements = []): string
    {
        return (string)$this->frontendLang()->get($key, $replacements);
    }

    /**
     * 专用前台语言包管理器。背景：LanguageMiddleware 按路由首段装包——admin 请求
     * 只装 admin 包，Bot 文案（前台包键）经共享管理器取词必失败（语言包不存在）。
     * 此处自建实例装前台包，与请求包互不污染；语言跟随当前请求（LanguageMiddleware
     * 与 API 用户语言 reload 均写入 I18nDateFormatter），CLI 无请求 → 站点默认。
     */
    private function frontendLang(): \App\I18n\LanguageManager
    {
        if (!$this->frontendLang instanceof \App\I18n\LanguageManager) {
            $this->frontendLang = new \App\I18n\LanguageManager(
                $this->container->get('i18nConfig'),
                $this->container->get(\App\Services\System\KeyValueService::class)
            );
        }
        $locale = PHP_SAPI === 'cli'
            ? (string)($this->container->get('i18nConfig')['locale'] ?? 'zh')
            : strtolower((string)explode('-', (string)$this->container->get(\App\Utils\I18nDateFormatter::class)->getLocale())[0]);
        $this->frontendLang->loadLanguage($locale !== '' ? $locale : 'zh');
        return $this->frontendLang;
    }

    /** 服务层级兼容判定已上收至 EntityAliasService::servicesCompatible（撮合双向共用），此处直接调用 */

    /**
     * 上架/挂单回执（群内回贴 + 私聊作者）。
     * 归属铁则：通知只发给消息原作者；触发者（帮忙 /post /match 的人）不收任何私聊，
     * 除非原作者就是自己——此时受其「系统回执通知」偏好控制（Mini App 我的页可关）。
     * 作者未绑定站内账号（无偏好记录）按默认开启处理；私聊不可达静默失败。
     */
    public function publishNotice(array $listing, int $chatId, int $replyToMessageId, int $authorTgId, bool $isDemand): void
    {
        $this->clearStates();
        $kind = $isDemand ? 'demand' : 'supply';
        $title = $isDemand ? (string)$listing['description'] : (string)$listing['title'];
        if ($chatId !== 0) {
            $this->bot->sendMessage($chatId,
                $this->text('uub_sms_bot_publish_group_' . $kind, ['title' => $title]), $replyToMessageId,
                [[['text' => $this->text('uub_sms_bot_open_detail'),
                    'url' => $this->bot->itemLink(($isDemand ? 'D' : 'L') . (int)$listing['id'])]]]);
        }
        /* 私聊直发时 chatId 即作者本人会话（线程回执已送达），跳过重复私聊 */
        if ($authorTgId > 0 && $authorTgId !== $chatId && $this->systemNotifyAllowed($authorTgId)) {
            $this->bot->sendMessage($authorTgId,
                $this->text('uub_sms_bot_publish_author_' . $kind, ['title' => $title]));
        }
    }

    /** 作者的「系统回执通知」偏好：已绑定且关闭 → false；未绑定或开启 → true */
    private function systemNotifyAllowed(int $telegramId): bool
    {
        $binding = $this->binding->readByTelegramId($telegramId);
        $userId = (int)($binding['user_id'] ?? 0);
        if ($userId <= 0) {
            return true;
        }
        return (int)$this->pref->readByUserId($userId)['notify_system'] === 1;
    }

    /** 服务 canonical → 展示名：类目兜底词中文化（other→其他、sms→接码…），平台专名保持原样 */
    private function serviceLabel(string $canonical): string
    {
        $labels = ['sms' => '接码', 'account' => '账号', 'email' => '邮箱', 'kyc' => 'KYC',
            'payment' => '支付', 'other' => '其他'];
        return $labels[$canonical] ?? $canonical;
    }

    /** 货源行摘要（频道/私聊/撮合回贴共用）：[国家] 服务 标题 价格｜联系 */
    private function listingLine(array $row): string
    {
        $price = '';
        if ((float)$row['price_min'] > 0 || (float)$row['price_max'] > 0) {
            $price = ' ' . ((float)$row['price_min'] ?: (float)$row['price_max']) . '~' . ((float)$row['price_max'] ?: (float)$row['price_min']) . ' ' . $row['currency'];
        }
        return '[' . ($row['country_iso2'] ?: 'GL') . '] ' . ($this->serviceLabel((string)$row['canonical_service']) ?: '-')
            . ' ' . $row['title'] . $price . $this->text('uub_sms_bot_line_contact') . $row['contact'];
    }

    /** 需求行摘要（反向撮合回贴用）：[国家] 服务 求购：说明（预算）｜联系 */
    private function demandLine(array $row): string
    {
        $budget = (float)$row['budget_max'] > 0
            ? $this->text('uub_sms_bot_demand_budget', ['budget' => (string)$row['budget_max'], 'currency' => (string)$row['currency']])
            : '';
        return '[' . ($row['country_iso2'] ?: 'GL') . '] ' . ($this->serviceLabel((string)$row['canonical_service']) ?: '-')
            . $this->text('uub_sms_bot_demand_word') . mb_substr((string)$row['description'], 0, 80, 'UTF-8') . $budget . $this->text('uub_sms_bot_line_contact') . $row['contact'];
    }

    /** 货源上架文本（频道与私聊通知共用）；详情入口统一走消息按钮深链，不再拼纯文本链接 */
    private function listingText(array $row): string
    {
        return $this->text('uub_sms_bot_new_supply') . $this->listingLine($row);
    }

    /** 匹配货源列表文本（/match 与需求上架回贴共用格式） */
    public function matchedListingsText(array $rows): string
    {
        $lines = [$this->text('uub_sms_bot_match_supply_top', ['n' => (string)count($rows)])];
        foreach ($rows as $index => $row) {
            $lines[] = ($index + 1) . '. ' . $this->listingLine($row);
        }
        return implode("\n", $lines);
    }

    /** 匹配货源按钮：每条一个详情深链 */
    public function matchedListingsKeyboard(array $rows): array
    {
        $keyboard = [];
        foreach ($rows as $index => $row) {
            $keyboard[] = [['text' => ($index + 1) . '. ' . mb_substr((string)$row['title'], 0, 24, 'UTF-8'),
                'url' => $this->bot->itemLink('L' . (int)$row['id'])]];
        }
        return $keyboard;
    }

    /** 匹配需求列表文本（货源上架反向撮合回贴用） */
    public function matchedDemandsText(array $rows): string
    {
        $lines = [$this->text('uub_sms_bot_match_demand_top', ['n' => (string)count($rows)])];
        foreach ($rows as $index => $row) {
            $lines[] = ($index + 1) . '. ' . $this->demandLine($row);
        }
        return implode("\n", $lines);
    }

    /** 匹配需求按钮：每条一个详情深链 */
    public function matchedDemandsKeyboard(array $rows): array
    {
        $keyboard = [];
        foreach ($rows as $index => $row) {
            $keyboard[] = [['text' => ($index + 1) . '. ' . mb_substr((string)$row['description'], 0, 24, 'UTF-8'),
                'url' => $this->bot->itemLink('D' . (int)$row['id'])]];
        }
        return $keyboard;
    }

    /** 发布后撮合回贴：来源会话线程追加撮合结果（$isDemandAuthor=true 时 $rows 为货源行，反之为需求行）；chat_id=0 或无结果静默 */
    public function matchNotice(int $chatId, int $replyToMessageId, bool $isDemandAuthor, array $rows): void
    {
        if ($chatId === 0 || !$rows) {
            return;
        }
        if ($isDemandAuthor) {
            $this->bot->sendMessage($chatId, $this->matchedListingsText($rows), $replyToMessageId, $this->matchedListingsKeyboard($rows));
            return;
        }
        $this->bot->sendMessage($chatId, $this->matchedDemandsText($rows), $replyToMessageId, $this->matchedDemandsKeyboard($rows));
    }

    /** 采集流水线结果回执（拒绝/待审/缺联系方式，含私聊免命令场景）；chat_id=0（后台导入）静默 */
    public function pipelineNotice(int $chatId, int $replyToMessageId, string $text): void
    {
        if ($chatId === 0) {
            return;
        }
        $this->bot->sendMessage($chatId, $text, $replyToMessageId);
    }

    /** 频道同步：新货源推送到配置的频道/群（开关 + chat_ids），逐个发送互不影响 */
    public function announceListing(array $row): void
    {
        $this->clearStates();
        $config = $this->settings->configuration();
        if (empty($config['channel_sync_enabled'])) {
            return;
        }
        $text = $this->listingText($row);
        /* 详情深链按钮：群/频道/私聊均可直达 Mini App 详情页 */
        $keyboard = [[['text' => $this->text('uub_sms_bot_open_detail'), 'url' => $this->bot->itemLink('L' . (int)$row['id'])]]];
        foreach ((array)($config['channel_chat_ids'] ?? []) as $chatId) {
            $this->bot->sendMessage((int)$chatId, $text, 0, $keyboard);
        }
    }

    /** 频道同步：新求购推送（与货源同通道同格式，供需两端都进频道曝光） */
    public function announceDemand(array $row): void
    {
        $this->clearStates();
        $config = $this->settings->configuration();
        if (empty($config['channel_sync_enabled'])) {
            return;
        }
        $text = $this->text('uub_sms_bot_new_demand') . $this->demandLine($row);
        $keyboard = [[['text' => $this->text('uub_sms_bot_open_detail'), 'url' => $this->bot->itemLink('D' . (int)$row['id'])]]];
        foreach ((array)($config['channel_chat_ids'] ?? []) as $chatId) {
            $this->bot->sendMessage((int)$chatId, $text, 0, $keyboard);
        }
    }

    /**
     * 反匹配通知：新货源命中开放需求时私聊提醒求购者。
     * 匹配口径（层级对齐，与撮合引擎同语义）：品类一致 + 国家（相等/货源GL/需求不限）+
     * 服务（相等/任一方为空/**类目-平台父子互认**——类目级供给覆盖平台级需求，反之亦然）。
     * 每条需求每 rematch_notify_hours 至多被提醒一次；通知前查每小时上限/指纹窗口/用户偏好。
     */
    public function rematchNotify(array $listing): void
    {
        $this->clearStates();
        $config = $this->settings->configuration();
        $rematchHours = (int)($config['rematch_notify_hours'] ?? 24);
        $hourlyCap = (int)($config['notify_hourly_cap'] ?? 5);
        $tradeType = (int)($listing['trade_type'] ?? 0);
        $country = (string)($listing['country_iso2'] ?? '');
        $service = (string)($listing['canonical_service'] ?? '');
        $now = time();
        $listingAuthorTgId = (int)($listing['author_tg_id'] ?? 0);
        /* 候选：开放且未过期的需求，按最新取一批内存过滤（量级可控） */
        $candidates = $this->demand->feed(0, 100, $tradeType, '', '');
        $text = null;
        $notified = 0;
        foreach ($candidates as $demand) {
            if ($notified >= 10) {
                break;
            }
            if ((int)$demand['expire_at'] > 0 && (int)$demand['expire_at'] < $now) {
                continue;
            }
            $dCountry = (string)$demand['country_iso2'];
            $dService = (string)$demand['canonical_service'];
            /* 求购方国家为 GL（全球/不限）时豁免国家过滤（与 matchDemands 同口径） */
            if ($dCountry !== '' && $dCountry !== 'GL' && $country !== 'GL' && $dCountry !== $country) {
                continue;
            }
            if (!$this->alias->servicesCompatible($service, $dService)) {
                continue;
            }
            $demandUserId = (int)$demand['user_id'];
            $demandTgId = (int)$demand['author_tg_id'];
            /* 收件身份归一：台账去重与投递统一按 telegram_id 键（同一个人的 user_id 与
               tg_id 双记录曾导致重复通知——两条需求各自按键计数互不可见） */
            $recipientTgId = $demandTgId > 0 ? $demandTgId : 0;
            if ($recipientTgId <= 0 && $demandUserId > 0) {
                $binding = $this->binding->readByUserId($demandUserId);
                $recipientTgId = (int)($binding['telegram_id'] ?? 0);
            }
            if ($recipientTgId <= 0) {
                continue;
            }
            /* 同作者自配豁免：货源作者自己的求购不走私聊反匹配（与 matchDemands 同口径） */
            if ($listingAuthorTgId > 0 && $recipientTgId === $listingAuthorTgId) {
                continue;
            }
            /* 绑定用户查通知偏好；纯 TG 作者默认开（无偏好记录视为全开） */
            if ($demandUserId > 0
                && (int)$this->pref->readByUserId($demandUserId)['notify_demand_match'] !== 1) {
                continue;
            }
            /* 防轰炸链（统一 tg 键） */
            if ($this->ledger->countAll(0, $recipientTgId, $now - 3600) >= $hourlyCap) {
                continue;
            }
            if ($this->ledger->hasSameFingerprint(0, $recipientTgId,
                (string)$listing['fingerprint'], $now - max(1, (int)$this->pref->readByUserId(max(1, $demandUserId))['dedup_window_hours']) * 3600)) {
                continue;
            }
            if ($this->ledger->countByEvent(0, $recipientTgId, SmsNotifyLedgerService::EVENT_DEMAND_MATCH, $now - $rematchHours * 3600) >= 1) {
                continue;
            }
            if ($text === null) {
                $text = $this->listingText($listing);
            }
            $this->bot->sendMessage($recipientTgId, $this->text('uub_sms_bot_demand_matched') . $text, 0,
                [[['text' => $this->text('uub_sms_bot_open_detail'), 'url' => $this->bot->itemLink('L' . (int)$listing['id'])]]]);
            $this->ledger->insert([
                'recipient_user_id' => $demandUserId,
                'recipient_tg_id' => $recipientTgId,
                'event_type' => SmsNotifyLedgerService::EVENT_DEMAND_MATCH,
                'fingerprint' => (string)($listing['fingerprint'] ?? ''),
                'contact_key' => (string)($listing['contact_key'] ?? ''),
                'notified_at' => $now,
            ]);
            $notified++;
        }
    }
}

<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Controllers\Frontend;

use App\Controllers\Base\BaseController;
use Framework\Http\Interfaces\ResponseInterface;
use Framework\Http\Interfaces\ServerRequestInterface;
use Framework\Http\Psr7\RequestUtils;
use Plugins\uub_sms_bazaar\Services\BlockService;
use Plugins\uub_sms_bazaar\Services\EntityAliasService;
use Plugins\uub_sms_bazaar\Services\FeedService;
use Plugins\uub_sms_bazaar\Services\MatchService;
use Plugins\uub_sms_bazaar\Services\PublishService;
use Plugins\uub_sms_bazaar\Services\ReviewService;
use Plugins\uub_sms_bazaar\Services\SmsBazaarSettingsService;
use Plugins\uub_sms_bazaar\Services\SmsDemandService;
use Plugins\uub_sms_bazaar\Services\SmsListingService;
use Plugins\uub_sms_bazaar\Services\SmsTgBindingService;
use Plugins\uub_sms_bazaar\Services\SmsListingTagService;
use Plugins\uub_sms_bazaar\Services\SmsNotifyPrefService;
use Plugins\uuub_ai_translate\Services\TranslateService;
use Plugins\uub_sms_bazaar\Services\TelegramAuthService;
use Plugins\uub_sms_bazaar\Services\TgInitDataService;

/**
 * Mini App / 前台 JSON API。公开读接口无需身份；用户态接口以 X-Tg-Init-Data 头
 * 携带 initData 逐请求验签（无状态，规避 WebView 会话差异）。
 */
final class ApiSmsController extends BaseController
{
    private const PAGE_SIZE = 20;

    /** @var string 本请求已生效的翻译目标语言（initData 验签后回填；空串=未判定，回退路由属性） */
    private $appliedLocale = '';

    /** SPA UI 语言字典键清单（app() 宿主页与 meta() 共用同一份，去 uub_sms_ 前缀后下发给前端） */
    private const LANG_KEYS = [
        'app_title', 'tab_feed', 'tab_publish', 'tab_mine',
        'btn_all', 'btn_supply', 'btn_demand', 'btn_publish', 'btn_ai_parse', 'btn_quick_post', 'btn_submit',
        'btn_copy', 'btn_copied', 'btn_write_review', 'btn_submit_review', 'btn_block', 'btn_blocked', 'btn_unblock',
        'btn_claim', 'btn_refresh', 'btn_offline', 'btn_expiry', 'btn_edit', 'btn_save', 'btn_close', 'btn_back', 'btn_more',
        'btn_post_supply', 'btn_post_demand', 'btn_save_notify', 'btn_processing',
        'badge_supply', 'badge_demand', 'badge_second',
        'label_contact', 'label_budget', 'label_price', 'label_country', 'label_service', 'label_service_cat',
        'label_reputation', 'label_quantity', 'label_category', 'label_second', 'label_number_type', 'label_stock',
        'label_published', 'label_expire', 'label_review_verified', 'label_review_unverified', 'label_desc',
        'label_blocks', 'label_no_blocks', 'label_no_reviews', 'label_listing_offline', 'label_author_ref', 'label_author_bio',
        'label_demand_closed',
        'filter_all', 'filter_supply', 'filter_demand', 'filter_email', 'filter_trade_all', 'filter_country_all', 'filter_service_all',
        'second_yes', 'second_no', 'second_unknown', 'second_any', 'second_need', 'second_no_need', 'second_required',
        'num_type_unknown', 'num_type_real', 'num_type_voip', 'num_type_mixed', 'num_type_any',
        'stock_in', 'stock_low', 'stock_out', 'stock_ask',
        'related_supply', 'related_buyers', 'related_listings', 'related_demands',
        'h_notify', 'h_my_supply', 'h_my_demand', 'lbl_notify_review', 'lbl_notify_match', 'lbl_notify_system', 'hint_window',
        'window_off', 'window_hours', 'expiry_expired', 'expiry_days_left', 'expiry_set', 'day_unit', 'edit_title',
        'hint_claim_supply', 'hint_claim_demand', 'none_supply', 'none_demand',
        'ph_ai_text', 'ph_contact', 'ph_contact_short', 'ph_title', 'ph_country', 'ph_country_demand', 'ph_service',
        'ph_service_demand', 'ph_desc', 'ph_demand_desc', 'ph_price_min', 'ph_price_max', 'ph_budget', 'ph_quantity', 'ph_review',
        'advanced_summary',
        'loading', 'load_fail_retry', 'demand_prefix', 'unlimited', 'parse_fail', 'publish_fail', 'msg_failed',
        'msg_need_login', 'msg_need_text', 'msg_need_contact', 'msg_parsing', 'msg_parsed', 'msg_publishing',
        'msg_quick_published', 'msg_processing', 'msg_claim_ok', 'msg_review_ok', 'msg_review_ok_verified',
        'msg_block_ok', 'msg_copy_ok', 'msg_network_error', 'msg_network_detail', 'msg_load_fail',
        'msg_review_duplicate', 'msg_review_self', 'msg_not_owner', 'msg_rate_limited', 'msg_trade_disabled',
        'msg_contact_required', 'msg_duplicate_content', 'msg_refresh_cooldown', 'msg_initdata_missing', 'msg_no_initdata',
        'msg_ai_unavailable', 'msg_ai_budget',
        'score_good', 'score_mid', 'score_bad', 'anonymous', 'no_review_text', 'rep_good_pct', 'sep_colon',
    ];

    public function meta(ServerRequestInterface $request): ResponseInterface
    {
        /* 尽力按 Telegram 用户 language_code 切换本次请求语言包（只验签不建号；失败保持站点默认） */
        $locale = $this->applyLocaleFromInitData($request);
        $settings = $this->container->get(SmsBazaarSettingsService::class)->configuration();
        $aliases = $this->container->get(EntityAliasService::class)
            ->activeByTypes([EntityAliasService::TYPE_CATEGORY, EntityAliasService::TYPE_PLATFORM, EntityAliasService::TYPE_COUNTRY]);
        $categories = [];
        $platforms = [];
        $countries = [];
        foreach ($aliases as $row) {
            $item = ['canonical' => (string)$row['canonical'], 'parent' => (string)$row['parent'], 'alias' => (string)$row['alias']];
            if ((int)$row['entity_type'] === EntityAliasService::TYPE_CATEGORY) {
                $categories[] = $item;
            } elseif ((int)$row['entity_type'] === EntityAliasService::TYPE_PLATFORM) {
                $platforms[] = $item;
            } else {
                $countries[] = $item;
            }
        }
        // 访客 POST（tgAuth/claim/notifyPref）需携带 _token；此处签发
        $this->tokenService->captureContext($request);
        /* UI 语言字典：从插件语言包加载，key 去前缀传给 SPA */
        $lang = [];
        foreach (self::LANG_KEYS as $key) {
            $val = $this->language->get('uub_sms_' . $key);
            if ($val !== '' && is_string($val) && strpos($val, 'language pack does not exist') === false) {
                $lang[$key] = $val;
            }
        }
        return $this->noStore($this->successMessage('ok', 0, '', 0, [
            'trade_switch' => $settings['trade_switch'],
            'stock_status' => [0, 1, 2, 3],
            'number_type' => [0, 1, 2, 3],
            'support_second' => [0, 1, 2],
            'categories' => $categories,
            'platforms' => $platforms,
            'countries' => $countries,
            'guest_token' => $this->tokenService->generateToken(),
            'locale' => $locale !== '' ? $locale : (string)($this->request->getAttribute('locale') ?? 'zh'),
            'lang' => $lang,
        ]));
    }

    /** 动态接口禁止 CDN/浏览器缓存（token 绑定 IP+时效，缓存即失效） */
    private function noStore(\Framework\Http\Interfaces\ResponseInterface $response): \Framework\Http\Interfaces\ResponseInterface
    {
        return $response->withHeader('Cache-Control', 'no-store');
    }

    /** 混合信息流（仿推特单流）：supply/demand 混排角标区分；登录态过滤拉黑 */
    public function feed(ServerRequestInterface $request): ResponseInterface
    {
        $kind = (string)RequestUtils::param('kind', 'all');
        if (!in_array($kind, ['all', 'supply', 'demand'], true)) {
            $kind = 'all';
        }
        $auth = null;
        $initData = trim($request->getHeaderLine('X-Tg-Init-Data'));
        if ($initData !== '' || trim((string)RequestUtils::param('init_data', '', false)) !== '') {
            try {
                $auth = $this->authenticateByHeader($request);
            } catch (\Throwable $ignored) {
                $auth = null;
            }
        }
        $result = $this->container->get(FeedService::class)->mixed(
            (string)RequestUtils::param('cursor', ''), self::PAGE_SIZE, $kind, $auth,
            RequestUtils::param('trade_type', -1),
            (string)RequestUtils::param('country', ''),
            (string)RequestUtils::param('service', '', true));
        /* 浏览触发懒翻译：按实体类型分流收集（命中换文/附标记，缺失登记），保持归并顺序 */
        $locale = $this->effectiveLocale();
        $supply = [];
        $demand = [];
        foreach ($result['items'] as $index => $item) {
            if (($item['type'] ?? '') === 'supply') { $supply[$index] = $item; }
            else { $demand[$index] = $item; }
        }
        $supply = $this->container->get(TranslateService::class)->collect('sms_listing', $supply, $locale);
        $demand = $this->container->get(TranslateService::class)->collect('sms_demand', $demand, $locale);
        foreach ($supply as $index => $item) { $result['items'][$index] = $item; }
        foreach ($demand as $index => $item) { $result['items'][$index] = $item; }
        return $this->noStore($this->successMessage('ok', 0, '', 0, $result));
    }

    /** 一步快速发布：正文+联系方式立即上架（L0 同步归一打标），AI 异步补全字段 */
    public function postQuick(ServerRequestInterface $request): ResponseInterface
    {
        $owner = $this->authOrError($request);
        if ($owner instanceof ResponseInterface) {
            return $owner;
        }
        $text = trim((string)RequestUtils::param('text', '', false));
        $contact = trim((string)RequestUtils::param('contact', '', false));
        if ($text === '' || mb_strlen($text, 'UTF-8') > 2000
            || $contact === '' || mb_strlen($contact, 'UTF-8') > 255) {
            return $this->errorMessage($this->language->get('uub_sms_param_invalid'), 7);
        }
        try {
            $result = $this->container->get(PublishService::class)->quickPublish($owner, $text, $contact);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        return $this->successMessage('ok', 0, '', 0, $result);
    }

    public function listings(ServerRequestInterface $request): ResponseInterface
    {
        $rows = $this->container->get(SmsListingService::class)->feed(
            RequestUtils::param('cursor', 0),
            self::PAGE_SIZE,
            RequestUtils::param('trade_type', -1),
            RequestUtils::param('country', ''),
            RequestUtils::param('service', '', true)
        );
        /* 已登录用户：过滤被拉黑作者（游客不过滤——无身份依据） */
        $initData = trim($request->getHeaderLine('X-Tg-Init-Data'));
        if ($initData !== '' || trim((string)RequestUtils::param('init_data', '', false)) !== '') {
            try {
                $auth = $this->authenticateByHeader($request);
                $rows = $this->container->get(BlockService::class)->filterRows($auth, $rows);
            } catch (\Throwable $ignored) {
                /* 验签失败按游客处理（公开流） */
            }
        }
        $rows = $this->container->get(TranslateService::class)->collect('sms_listing', $rows, $this->effectiveLocale());
        return $this->noStore($this->successMessage('ok', 0, '', 0, [
            'items' => array_map([$this, 'formatListing'], $rows),
            'cursor' => count($rows) === self::PAGE_SIZE ? (int)$rows[self::PAGE_SIZE - 1]['id'] : 0,
        ]));
    }

    public function listingDetail(ServerRequestInterface $request): ResponseInterface
    {
        $id = RequestUtils::param('id', 0);
        $row = $id > 0 ? $this->container->get(SmsListingService::class)->readPublished((int)$id) : [];
        if (!$row) {
            return $this->errorMessage($this->language->get('uub_sms_listing_not_found'), 7);
        }
        $row = $this->container->get(TranslateService::class)->collect('sms_listing', $row, $this->effectiveLocale());
        $tags = $this->container->get(SmsListingTagService::class)->findByListingIds([(int)$row['id']]);
        $tagList = [];
        foreach ($tags as $tag) {
            $tagList[] = ['canonical' => (string)$tag['canonical'], 'type' => (int)$tag['tag_type']];
        }
        $listing = $this->formatListing($row);
        $listing['tags'] = $tagList;
        /* 信誉汇总（作者 TG 身份聚合） */
        $listing['reputation'] = $this->container->get(ReviewService::class)
            ->summaryFor((int)$row['user_id'], (int)$row['author_tg_id']);
        /* 发布者参考档案（显示名/bio 快照），AI 解析仅供参考，买家以人判为主 */
        $listing['author_profile'] = $this->authorProfile((int)$row['author_tg_id']);
        /* 相关推荐：同类供应 + 正在求购（卡片不带联系方式，点进详情再暴露） */
        $listing['related'] = $this->relatedPayload($row, true);
        return $this->noStore($this->successMessage('ok', 0, '', 0, $listing));
    }

    /** 需求详情（公开读，供深链详情页） */
    public function demandDetail(ServerRequestInterface $request): ResponseInterface
    {
        $id = RequestUtils::param('id', 0);
        $row = $id > 0 ? $this->container->get(SmsDemandService::class)->readOpen((int)$id) : [];
        if (!$row) {
            return $this->errorMessage($this->language->get('uub_sms_listing_not_found'), 7);
        }
        $row = $this->container->get(TranslateService::class)->collect('sms_demand', $row, $this->effectiveLocale());
        return $this->noStore($this->successMessage('ok', 0, '', 0, [
            'id' => (int)$row['id'],
            'trade_type' => (int)$row['trade_type'],
            'country' => (string)$row['country_iso2'],
            'service' => (string)$row['canonical_service'],
            'budget_max' => (float)$row['budget_max'],
            'currency' => (string)$row['currency'],
            'need_second' => (int)$row['need_second'],
            'quantity' => (int)$row['quantity'],
            'description' => (string)$row['description'],
            'contact' => (string)$row['contact'],
            'author_tg_id' => (int)$row['author_tg_id'],
            'author_profile' => $this->authorProfile((int)$row['author_tg_id']),
            'expire_at' => (int)$row['expire_at'],
            'created_at' => (int)$row['created_at'],
            /* 相关推荐：相关供应（/match 同款文本撮合）+ 同类需求 */
            'related' => $this->relatedPayload($row, false),
        ] + (isset($row['_translate']) ? ['_translate' => $row['_translate']] : [])));
    }

    public function demands(ServerRequestInterface $request): ResponseInterface
    {
        $rows = $this->container->get(SmsDemandService::class)->feed(
            RequestUtils::param('cursor', 0),
            self::PAGE_SIZE,
            RequestUtils::param('trade_type', -1),
            RequestUtils::param('country', ''),
            RequestUtils::param('service', '', true)
        );
        $rows = $this->container->get(TranslateService::class)->collect('sms_demand', $rows, $this->effectiveLocale());
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int)$row['id'],
                'trade_type' => (int)$row['trade_type'],
                'country' => (string)$row['country_iso2'],
                'service' => (string)$row['canonical_service'],
                'budget_max' => (float)$row['budget_max'],
                'currency' => (string)$row['currency'],
                'need_second' => (int)$row['need_second'],
                'quantity' => (int)$row['quantity'],
                'description' => (string)$row['description'],
                'contact' => (string)$row['contact'],
                'expire_at' => (int)$row['expire_at'],
                'created_at' => (int)$row['created_at'],
            ] + (isset($row['_translate']) ? ['_translate' => $row['_translate']] : []);
        }
        return $this->noStore($this->successMessage('ok', 0, '', 0, [
            'items' => $items,
            'cursor' => count($rows) === self::PAGE_SIZE ? (int)$rows[self::PAGE_SIZE - 1]['id'] : 0,
        ]));
    }

    public function tgAuth(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $auth = $this->authenticateByHeader($request);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        $telegramId = $auth['telegram_id'];
        return $this->successMessage('ok', 0, '', 0, [
            'telegram_id' => $telegramId,
            'user_id' => (int)$auth['user']['id'],
            'username' => (string)$auth['user']['username'],
            'first_name' => (string)($auth['tg_user']['first_name'] ?? ''),
            'tg_username' => (string)($auth['tg_user']['username'] ?? ''),
            'claimable' => $this->container->get(TelegramAuthService::class)->hasClaimable($telegramId),
        ]);
    }

    public function claim(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $auth = $this->authenticateByHeader($request);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        $counts = $this->container->get(TelegramAuthService::class)
            ->claim($auth['telegram_id'], (int)$auth['user']['id']);
        return $this->successMessage($this->language->get('uub_sms_claim_done'), 0, '', 0, $counts);
    }

    public function notifyPref(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $auth = $this->authenticateByHeader($request);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        $pref = $this->container->get(SmsNotifyPrefService::class)->readByUserId((int)$auth['user']['id']);
        return $this->successMessage('ok', 0, '', 0, [
            'notify_review' => (int)$pref['notify_review'],
            'notify_demand_match' => (int)$pref['notify_demand_match'],
            'notify_system' => (int)$pref['notify_system'],
            'dedup_window_hours' => (int)$pref['dedup_window_hours'],
            'window_choices' => SmsNotifyPrefService::WINDOW_CHOICES,
        ]);
    }

    public function postNotifyPref(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $auth = $this->authenticateByHeader($request);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        $window = RequestUtils::param('dedup_window_hours', 24);
        if (!in_array($window, SmsNotifyPrefService::WINDOW_CHOICES, true)) {
            return $this->errorMessage($this->language->get('uub_sms_param_invalid'), 7);
        }
        $this->container->get(SmsNotifyPrefService::class)->save(
            (int)$auth['user']['id'],
            RequestUtils::param('notify_review', 1),
            RequestUtils::param('notify_demand_match', 1),
            RequestUtils::param('notify_system', 1),
            (int)$window
        );
        return $this->successMessage($this->language->get('uub_sms_pref_saved'), 0);
    }

    /** 我的页聚合：认领提示 + 我的货源/需求 + 通知偏好 + 拉黑清单（单请求，避免突发触发 CC 防护） */
    public function my(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $auth = $this->authenticateByHeader($request);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        $mine = $this->container->get(PublishService::class)->my($auth);
        $listings = [];
        foreach ($mine['listings'] as $row) {
            $listing = $this->formatListing($row);
            $listing['status'] = (int)$row['status'];
            $listings[] = $listing;
        }
        $demands = [];
        foreach ($mine['demands'] as $row) {
            $demands[] = ['id' => (int)$row['id'], 'trade_type' => (int)$row['trade_type'], 'country' => (string)$row['country_iso2'],
                'service' => (string)$row['canonical_service'], 'budget_max' => (float)$row['budget_max'],
                'description' => (string)$row['description'], 'contact' => (string)$row['contact'],
                'status' => (int)$row['status'], 'expire_at' => (int)$row['expire_at'], 'created_at' => (int)$row['created_at']];
        }
        $telegramService = $this->container->get(TelegramAuthService::class);
        $pref = $this->container->get(SmsNotifyPrefService::class)->readByUserId((int)$auth['user']['id']);
        $blockItems = [];
        foreach ($this->container->get(BlockService::class)->listFor($auth) as $row) {
            $blockItems[] = ['blocked_user_id' => (int)$row['blocked_user_id'], 'blocked_tg_id' => (int)$row['blocked_tg_id'],
                'created_at' => (int)$row['created_at']];
        }
        return $this->noStore($this->successMessage('ok', 0, '', 0, [
            'telegram_id' => $auth['telegram_id'],
            'user_id' => (int)$auth['user']['id'],
            'username' => (string)$auth['user']['username'],
            'claimable' => $telegramService->hasClaimable($auth['telegram_id']),
            'listings' => $listings,
            'demands' => $demands,
            'notify' => ['notify_review' => (int)$pref['notify_review'], 'notify_demand_match' => (int)$pref['notify_demand_match'],
                'notify_system' => (int)$pref['notify_system'], 'dedup_window_hours' => (int)$pref['dedup_window_hours'],
                'window_choices' => SmsNotifyPrefService::WINDOW_CHOICES],
            'blocks' => $blockItems,
        ]));
    }

    public function postListing(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $auth = $this->authenticateByHeader($request);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        $input = [
            'trade_type' => RequestUtils::param('trade_type', 0),
            'title' => RequestUtils::param('title', '', false),
            'description' => RequestUtils::param('description', '', false),
            'contact' => RequestUtils::param('contact', '', false),
            'country' => RequestUtils::param('country', '', false),
            'service' => RequestUtils::param('service', '', false),
            'currency' => RequestUtils::param('currency', 'USD', false),
            'price_min' => RequestUtils::param('price_min', 0.0),
            'price_max' => RequestUtils::param('price_max', 0.0),
            'stock_status' => RequestUtils::param('stock_status', 1),
            'support_second' => RequestUtils::param('support_second', 2),
            'number_type' => RequestUtils::param('number_type', 0),
            'role_tag' => RequestUtils::param('role_tag', 0),
            'tags' => (array)RequestUtils::param('tags', []),
        ];
        try {
            $result = $this->container->get(PublishService::class)->publishListing($auth, $input);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        return $this->successMessage('ok', 0, '', 0, $result);
    }

    public function postListingEdit(ServerRequestInterface $request): ResponseInterface
    {
        $owner = $this->authOrError($request);
        if ($owner instanceof ResponseInterface) {
            return $owner;
        }
        $input = [];
        foreach (['title', 'description', 'contact'] as $field) {
            if (RequestUtils::param($field, null, false) !== null) {
                $input[$field] = RequestUtils::param($field, '', false);
            }
        }
        if (RequestUtils::param('stock_status', null) !== null) {
            $input['stock_status'] = RequestUtils::param('stock_status', 1);
        }
        if (RequestUtils::param('price_min', null) !== null) {
            $input['price_min'] = RequestUtils::param('price_min', 0.0);
        }
        if (RequestUtils::param('price_max', null) !== null) {
            $input['price_max'] = RequestUtils::param('price_max', 0.0);
        }
        try {
            $this->container->get(PublishService::class)->editListing((int)$owner['user']['id'], RequestUtils::param('id', 0), $input);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        return $this->successMessage('ok', 0);
    }

    public function postListingRefresh(ServerRequestInterface $request): ResponseInterface
    {
        $owner = $this->authOrError($request);
        if ($owner instanceof ResponseInterface) {
            return $owner;
        }
        try {
            $this->container->get(PublishService::class)->refreshListing((int)$owner['user']['id'], RequestUtils::param('id', 0));
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        return $this->successMessage('ok', 0);
    }

    public function postListingOffline(ServerRequestInterface $request): ResponseInterface
    {
        $owner = $this->authOrError($request);
        if ($owner instanceof ResponseInterface) {
            return $owner;
        }
        try {
            $this->container->get(PublishService::class)->offlineListing((int)$owner['user']['id'], RequestUtils::param('id', 0));
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        return $this->successMessage('ok', 0);
    }

    public function postListingExpiry(ServerRequestInterface $request): ResponseInterface
    {
        $owner = $this->authOrError($request);
        if ($owner instanceof ResponseInterface) {
            return $owner;
        }
        try {
            $this->container->get(PublishService::class)->setListingExpiry(
                (int)$owner['user']['id'], RequestUtils::param('id', 0), RequestUtils::param('days', 0));
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        return $this->successMessage('ok', 0);
    }

    public function postDemandExpiry(ServerRequestInterface $request): ResponseInterface
    {
        $owner = $this->authOrError($request);
        if ($owner instanceof ResponseInterface) {
            return $owner;
        }
        try {
            $this->container->get(PublishService::class)->setDemandExpiry(
                (int)$owner['user']['id'], RequestUtils::param('id', 0), RequestUtils::param('days', 0));
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        return $this->successMessage('ok', 0);
    }

    public function postDemandEdit(ServerRequestInterface $request): ResponseInterface
    {
        $owner = $this->authOrError($request);
        if ($owner instanceof ResponseInterface) {
            return $owner;
        }
        try {
            $this->container->get(PublishService::class)->editDemand((int)$owner['user']['id'],
                RequestUtils::param('id', 0), [
                    'description' => RequestUtils::param('description', '', false),
                    'contact' => RequestUtils::param('contact', '', false),
                    'budget_max' => RequestUtils::param('budget_max', 0.0),
                ]);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        return $this->successMessage('ok', 0);
    }

    public function postDemand(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $auth = $this->authenticateByHeader($request);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        $input = [
            'trade_type' => RequestUtils::param('trade_type', 0),
            'country' => RequestUtils::param('country', '', false),
            'service' => RequestUtils::param('service', '', false),
            'budget_max' => RequestUtils::param('budget_max', 0.0),
            'need_second' => RequestUtils::param('need_second', 2),
            'quantity' => RequestUtils::param('quantity', 0),
            'description' => RequestUtils::param('description', '', false),
            'contact' => RequestUtils::param('contact', '', false),
        ];
        try {
            $result = $this->container->get(PublishService::class)->publishDemand($auth, $input);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        return $this->successMessage('ok', 0, '', 0, $result);
    }

    public function postDemandClose(ServerRequestInterface $request): ResponseInterface
    {
        $owner = $this->authOrError($request);
        if ($owner instanceof ResponseInterface) {
            return $owner;
        }
        try {
            $this->container->get(PublishService::class)->closeDemand((int)$owner['user']['id'], RequestUtils::param('id', 0));
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        return $this->successMessage('ok', 0);
    }

    /** Mini App 发布页 AI 预览：自由文本 → 抽取归一字段（不入库），确认后走正常发布 */
    public function postAiPreview(ServerRequestInterface $request): ResponseInterface
    {
        $owner = $this->authOrError($request);
        if ($owner instanceof ResponseInterface) {
            return $owner;
        }
        $text = trim((string)RequestUtils::param('text', '', false));
        if ($text === '' || mb_strlen($text, 'UTF-8') > 2000) {
            return $this->errorMessage($this->language->get('uub_sms_param_invalid'), 7);
        }
        /* 频控：每用户每小时预览次数 ≤ 发布上限（消耗 AI 预算的入口必须有界） */
        $config = $this->container->get(SmsBazaarSettingsService::class)->configuration();
        $cap = max(1, (int)($config['publish_hourly_limit'] ?? 10));
        if (class_exists(\Plugins\uuub_ai_hub\Services\AiUsageLogService::class)) {
            $count = $this->container->get(\Plugins\uuub_ai_hub\Services\AiUsageLogService::class)
                ->countRecent('uub_sms_bazaar', time() - 3600, 'preview:tg:' . (int)$owner['telegram_id']);
            if ($count >= $cap) {
                return $this->errorMessage($this->language->get('uub_sms_rate_limited'), 7);
            }
        }
        try {
            $extracted = $this->container->get(\Plugins\uub_sms_bazaar\Services\IngestPipelineService::class)
                ->extractNormalized($text, ['consumer' => 'uub_sms_bazaar', 'ref' => 'preview:tg:' . (int)$owner['telegram_id']]);
        } catch (\Plugins\uuub_ai_hub\Services\AiHubException $error) {
            $names = [\Plugins\uuub_ai_hub\Services\AiHubException::CODE_BUDGET => 'uub_sms_ai_budget',
                \Plugins\uuub_ai_hub\Services\AiHubException::CODE_CONFIG => 'uub_sms_ai_unavailable'];
            $key = $names[$error->getCode()] ?? 'uub_sms_ai_unavailable';
            return $this->errorMessage($this->language->get($key), $error->getCode());
        }
        return $this->noStore($this->successMessage('ok', 0, '', 0, $extracted));
    }

    /** 提交评价（货源详情页入口，互动门槛自动判定） */
    public function postReview(ServerRequestInterface $request): ResponseInterface
    {
        $owner = $this->authOrError($request);
        if ($owner instanceof ResponseInterface) {
            return $owner;
        }
        $input = [
            'listing_id' => RequestUtils::param('listing_id', 0),
            'score' => RequestUtils::param('score', -1),
            'content' => RequestUtils::param('content', '', false),
        ];
        try {
            $result = $this->container->get(ReviewService::class)->submitForListing($owner, $input);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        return $this->noStore($this->successMessage('ok', 0, '', 0, $result));
    }

    /** 拉黑 / 取消拉黑 / 我的拉黑清单 */
    public function postBlock(ServerRequestInterface $request): ResponseInterface
    {
        $owner = $this->authOrError($request);
        if ($owner instanceof ResponseInterface) {
            return $owner;
        }
        try {
            $this->container->get(BlockService::class)->block($owner,
                (int)RequestUtils::param('target_tg', 0), (int)RequestUtils::param('target_user', 0));
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
        return $this->successMessage('ok', 0);
    }

    public function postUnblock(ServerRequestInterface $request): ResponseInterface
    {
        $owner = $this->authOrError($request);
        if ($owner instanceof ResponseInterface) {
            return $owner;
        }
        $this->container->get(BlockService::class)->unblock($owner,
            (int)RequestUtils::param('target_tg', 0), (int)RequestUtils::param('target_user', 0));
        return $this->successMessage('ok', 0);
    }

    public function blocks(ServerRequestInterface $request): ResponseInterface
    {
        $owner = $this->authOrError($request);
        if ($owner instanceof ResponseInterface) {
            return $owner;
        }
        return $this->noStore($this->successMessage('ok', 0, '', 0,
            ['items' => $this->container->get(BlockService::class)->listFor($owner)]));
    }

    /** Mini App 宿主页：裸模板 + 注入全部 API 地址（模板禁止拼接路由；详情 URL 以 ITEMID 占位） */
    public function app(ServerRequestInterface $request): ResponseInterface
    {
        $urls = [];
        foreach (['api/sms/meta', 'api/sms/listings', 'api/sms/demands', 'api/sms/tgAuth',
            'api/sms/claim', 'api/sms/notifyPref', 'api/sms/postNotifyPref', 'api/sms/my', 'api/sms/postListing',
            'api/sms/postListingEdit', 'api/sms/postListingRefresh', 'api/sms/postListingOffline',
            'api/sms/postListingExpiry', 'api/sms/postDemandExpiry',
            'api/sms/postDemand', 'api/sms/postDemandClose', 'api/sms/postDemandEdit', 'api/sms/postAiPreview',
            'api/sms/postReview', 'api/sms/postBlock', 'api/sms/postUnblock', 'api/sms/blocks',
            'api/sms/feed', 'api/sms/postQuick'] as $route) {
            $urls[substr($route, strlen('api/sms/'))] = $this->urlGenerator->url($route);
        }
        /* urlGenerator 生成 .html?id= 查询形式，会被边缘 WAF 拦截；规范化为 path 形式（路由两种都收） */
        $urls['listingDetail'] = str_replace('listing.html?id=', 'listing/',
            $this->urlGenerator->url('api/sms/listing', ['id' => 'ITEMID']));
        $urls['demandDetail'] = str_replace('demand.html?id=', 'demand/',
            $this->urlGenerator->url('api/sms/demand', ['id' => 'ITEMID']));
        /* UI 语言字典：从插件语言包加载，key 去前缀传给 SPA */
        $lang = [];
        foreach (self::LANG_KEYS as $key) {
            $val = $this->language->get('uub_sms_' . $key);
            if ($val !== '' && is_string($val) && strpos($val, 'language pack does not exist') === false) {
                $lang[$key] = $val;
            }
        }
        $urls['lang'] = $lang;
        /* 翻译标记条切换 JS：全局资产编译产物 URL（含清单缺失守卫，SPA 裸模板无全局资产 tag） */
        $manifestPath = APP_PATH . 'storage/tmp/configs/asset_manifest.php';
        if (is_file($manifestPath)) {
            $assetManifest = (array)include $manifestPath;
            $toggleJs = (string)($assetManifest['js']['global'] ?? '');
            if ($toggleJs !== '') {
                $urls['toggle_js'] = $toggleJs;
            }
        }
        /* 边缘 WAF 对部分 .html POST 特征拦截：写接口统一规范化为 path 形式 */
        foreach ($urls as $name => $url) {
            $urls[$name] = str_replace('.html', '', $url);
        }
        $routeMeta = $request->getAttributes()['_route_meta'];
        // Mini App 宿主页禁止 CDN 缓存：EdgeOne 缓存旧版 HTML 曾导致版本冻结（所有修复"不生效"）
        return $this->render($routeMeta['layout'], ['urls' => $urls], 'uub_sms_bazaar')
            ->withHeader('Cache-Control', 'no-cache, must-revalidate');
    }

    /** @return array|\Framework\Http\Interfaces\ResponseInterface 验签结果或错误响应 */
    private function authOrError(ServerRequestInterface $request)
    {
        try {
            return $this->authenticateByHeader($request);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->language->get($error->getMessage()), $error->getCode());
        }
    }

    /** @return array 验签结果（见 TelegramAuthService::authenticate）；initData 头缺失时回退读 body 参数 */
    private function authenticateByHeader(ServerRequestInterface $request): array
    {
        $initData = trim($request->getHeaderLine('X-Tg-Init-Data'));
        if ($initData === '') {
            $initData = trim((string)RequestUtils::param('init_data', '', false));
        }
        $auth = $this->container->get(TelegramAuthService::class)->authenticate($initData, $this->ip);
        /* 验签成功后按 Telegram 用户语言切换本次请求语言包：后续错误/回执文案与用户语言一致 */
        $this->applyUserLocale((string)($auth['tg_user']['language_code'] ?? ''));
        return $auth;
    }

    /** @return string 生效的语言包标识（zh/en），initData 缺失或验签失败返回空串（保持站点默认） */
    private function applyLocaleFromInitData(ServerRequestInterface $request): string
    {
        $initData = trim($request->getHeaderLine('X-Tg-Init-Data'));
        if ($initData === '') {
            $initData = trim((string)RequestUtils::param('init_data', '', false));
        }
        if ($initData === '') {
            return '';
        }
        try {
            $botToken = (string)($this->container->get(SmsBazaarSettingsService::class)->configuration()['bot_token'] ?? '');
            $tgUser = $this->container->get(TgInitDataService::class)->verify($initData, $botToken);
        } catch (\Throwable $ignored) {
            return '';
        }
        return $this->applyUserLocale((string)($tgUser['language_code'] ?? ''));
    }

    /** zh 开头（含 zh-hans/zh-hant）一律简中包，其余语言一律英文包（当前仅中英两包）；未上报 language_code 不动 */
    private function applyUserLocale(string $languageCode): string
    {
        if (trim($languageCode) === '') {
            return '';
        }
        $locale = strpos(strtolower(trim($languageCode)), 'zh') === 0 ? 'zh' : 'en';
        $this->language->loadLanguage($locale);
        $this->appliedLocale = $locale;
        /* 同步 formatter：通知文案（NotifyService）跟随发布者语言 */
        $this->container->get(\App\Utils\I18nDateFormatter::class)->setLang($locale);
        return $locale;
    }

    /** @return string 翻译目标语言 = initData 判定的用户语言，否则路由语言（well_i18n），兜底 zh */
    private function effectiveLocale(): string
    {
        return $this->appliedLocale !== ''
            ? $this->appliedLocale
            : (string)($this->request->getAttribute('locale') ?? 'zh');
    }

    /** @return array 发布者参考档案（显示名/bio；未采集到或匿名来源返回空数组） */
    private function authorProfile(int $authorTgId): array
    {
        if ($authorTgId <= 0) {
            return [];
        }
        try {
            $profile = $this->container->get(SmsTgBindingService::class)->readByTelegramId($authorTgId);
        } catch (\Throwable $ignored) {
            return [];
        }
        return ['display' => (string)($profile['display_name'] ?? ''), 'bio' => (string)($profile['bio'] ?? '')];
    }

    /** @return array 对外字段（不含指纹/归一键等内部列；游客可见联系方式——已确认决策） */
    /**
     * 详情页相关推荐载荷：供应=同类供应+正在求购，求购=相关供应(/match 文本撮合)+同类需求。
     * 与 Web 详情页（BazaarController）同口径；卡片不带联系方式，点击经 SPA 深链进详情。
     *
     * @return array ['supply' => [...], 'demand' => [...]]
     */
    private function relatedPayload(array $row, bool $isSupply): array
    {
        $match = $this->container->get(MatchService::class);
        if ($isSupply) {
            $supply = $match->similarListings($row, 3);
            $demand = $match->matchDemands($row, 3);
        } else {
            $supply = $match->match((string)$row['description'], 3);
            $demand = $match->similarDemands($row, 3);
        }
        return ['supply' => $this->relatedItems($supply, 'L'), 'demand' => $this->relatedItems($demand, 'D')];
    }

    /** @return array[] kind/id/title/meta（meta 含国家/服务/价格摘要，不含联系方式） */
    private function relatedItems(array $rows, string $kind): array
    {
        $items = [];
        foreach ($rows as $row) {
            $meta = '[' . ((string)$row['country_iso2'] ?: 'GL') . '] ' . ((string)$row['canonical_service'] ?: '-');
            if ($kind === 'L' && ((float)$row['price_min'] > 0 || (float)$row['price_max'] > 0)) {
                $meta .= ' · ' . ((float)$row['price_min'] ?: (float)$row['price_max']) . '~'
                    . ((float)$row['price_max'] ?: (float)$row['price_min']) . ' ' . $row['currency'];
            }
            if ($kind === 'D' && (float)$row['budget_max'] > 0) {
                $meta .= ' · ≤' . $row['budget_max'] . ' ' . $row['currency'];
            }
            $items[] = [
                'kind' => $kind,
                'id' => (int)$row['id'],
                'title' => $kind === 'L' ? (string)$row['title'] : mb_substr((string)$row['description'], 0, 80, 'UTF-8'),
                'meta' => $meta . ' · ' . date('m-d H:i', (int)$row['created_at']),
            ];
        }
        return $items;
    }

    private function formatListing(array $row): array
    {
        $out = [
            'id' => (int)$row['id'],
            'trade_type' => (int)$row['trade_type'],
            'country' => (string)$row['country_iso2'],
            'service' => (string)$row['canonical_service'],
            'title' => (string)$row['title'],
            'description' => (string)$row['description'],
            'price_min' => (float)$row['price_min'],
            'price_max' => (float)$row['price_max'],
            'currency' => (string)$row['currency'],
            'stock_status' => (int)$row['stock_status'],
            'support_second' => (int)$row['support_second'],
            'number_type' => (int)$row['number_type'],
            'contact' => (string)$row['contact'],
            'author_tg_id' => (int)$row['author_tg_id'],
            'is_pinned' => (int)$row['is_pinned'],
            'refresh_at' => (int)$row['refresh_at'],
            'expire_at' => (int)$row['expire_at'],
            'created_at' => (int)$row['created_at'],
        ];
        if (!empty($row['_translate'])) {
            $out['_translate'] = $row['_translate'];
        }
        return $out;
    }
}

<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Controllers\Admin;

use App\Controllers\Base\BaseController;
use App\Traits\Admin\AdminTrait;
use Framework\Http\Interfaces\ResponseInterface;
use Framework\Http\Interfaces\ServerRequestInterface;
use Framework\Http\Psr7\RequestUtils;
use Plugins\uub_sms_bazaar\Services\EntityAliasService;
use Plugins\uub_sms_bazaar\Services\IngestService;
use Plugins\uub_sms_bazaar\Services\SmsBazaarSettingsService;
use Plugins\uub_sms_bazaar\Services\SmsRawIngestService;
use Plugins\uub_sms_bazaar\Services\SmsTgBindingService;
use Plugins\uub_sms_bazaar\Services\TelegramBotService;

final class SmsBazaarAdminController extends BaseController
{
    use AdminTrait;

    public function setting(ServerRequestInterface $request): ResponseInterface
    {
        $config = $this->container->get(SmsBazaarSettingsService::class)->configuration();
        $language = [];
        foreach (['submit', 'update', 'operation_success', 'yes', 'no'] as $key) $language[$key] = $this->language->get($key);
        foreach (['title', 'setting_description', 'trade_switch', 'trade_sms', 'trade_account', 'trade_mixed', 'trade_other', 'trade_email',
            'require_audit', 'require_audit_tip', 'expire_hours', 'post_permission', 'post_permission_all', 'post_permission_admin',
            'post_permission_whitelist', 'match_top', 'refresh_cooldown', 'rematch_notify', 'notify_hourly_cap',
            'banned_categories', 'banned_categories_tip', 'gray_categories', 'gray_categories_tip',
            'bot_token', 'bot_token_tip', 'pipeline_enabled', 'pipeline_tip', 'auto_alias', 'auto_alias_tip',
            'ai_min_probability', 'ai_min_probability_tip', 'ai_tier_strict', 'ai_tier_balanced',
            'ai_tier_aggressive', 'ai_match_seed', 'ai_match_seed_tip',
            'webhook_setup', 'webhook_tip', 'webhook_secret_set', 'allowed_chats', 'allowed_chats_tip',
            'channel_sync', 'channel_sync_tip', 'channel_chat_ids',
            'miniapp_slug', 'miniapp_slug_tip', 'bot_username_label'] as $key) {
            $language['uub_sms_bazaar_' . $key] = $this->language->get('uub_sms_bazaar_' . $key);
        }
        $tradeSwitches = [];
        foreach (SmsBazaarSettingsService::TRADE_TYPES as $type) {
            $tradeSwitches[] = ['type' => $type, 'label' => $language['uub_sms_bazaar_trade_' . $type],
                'checked' => !empty($config['trade_switch'][$type])];
        }
        $postPermissions = [];
        foreach ([0 => 'post_permission_all', 1 => 'post_permission_admin', 2 => 'post_permission_whitelist'] as $value => $label) {
            $postPermissions[] = ['value' => $value, 'text' => $language['uub_sms_bazaar_' . $label],
                'selected' => (int)$config['post_permission'] === $value];
        }
        /* AI 判定门槛三档（严格 0.8 / 均衡 0.65 / 激进 0.5）；配置缺失回落均衡档 */
        $aiTiers = [];
        foreach ([['value' => 0.8, 'label' => 'ai_tier_strict'],
                     ['value' => 0.65, 'label' => 'ai_tier_balanced'],
                     ['value' => 0.5, 'label' => 'ai_tier_aggressive']] as $tier) {
            $aiTiers[] = ['value' => $tier['value'], 'text' => $language['uub_sms_bazaar_' . $tier['label']],
                'selected' => abs((float)($config['ai_min_probability'] ?? 0.65) - $tier['value']) < 0.001];
        }
        $user = $request->getAttribute('user', []);
        $data = ['header' => ['title' => $language['uub_sms_bazaar_title'], 'keywords' => '', 'description' => $language['uub_sms_bazaar_setting_description']],
            'language' => $language, 'menu' => $this->getAdminMenu(), 'menu_fixed' => ['parent' => 'smsBazaar', 'child' => 'setting'],
            'extra' => [], 'csrf_token' => $this->getCsrfToken((string)$user['salt']),
            'trade_switches' => $tradeSwitches, 'require_audit' => (int)$config['require_audit'],
            'expire_hours' => (int)$config['expire_hours'], 'post_permissions' => $postPermissions,
            'match_top' => (int)$config['match_top'], 'refresh_cooldown' => (int)$config['refresh_cooldown_hours'],
            'rematch_notify' => (int)$config['rematch_notify_hours'], 'notify_hourly_cap' => (int)$config['notify_hourly_cap'],
            'publish_hourly_limit' => (int)($config['publish_hourly_limit'] ?? 10),
            'banned_text' => $this->mapToText($config['banned_categories']),
            'gray_text' => $this->mapToText($config['gray_categories']),
            'bot_token_set' => (string)($config['bot_token'] ?? '') !== '' ? 1 : 0,
            'allowed_chats_text' => implode("\n", (array)($config['allowed_chats'] ?? [])),
            'channel_sync_enabled' => (int)($config['channel_sync_enabled'] ?? 0),
            'channel_chat_ids_text' => implode("\n", (array)($config['channel_chat_ids'] ?? [])),
            'pipeline_enabled' => (int)($config['pipeline_enabled'] ?? 1),
            'auto_alias_enabled' => (int)($config['auto_alias_enabled'] ?? 1),
            'ai_tiers' => $aiTiers,
            'ai_match_seed' => (int)($config['ai_match_seed'] ?? 0),
            'miniapp_slug' => (string)($config['miniapp_slug'] ?? ''),
            'bot_username' => (string)($config['bot_username'] ?? ''),
            'webhook_url' => rtrim((string)($this->container->get('appConfig')['domain'] ?? ''), '/') . '/api/sms/tgWebhook',
            'webhook_secret_set' => (string)($config['webhook_secret'] ?? '') !== '' ? 1 : 0,
            'save_url' => $this->urlGenerator->url('admin/smsBazaar/postSaveSetting'),
            'alias_url' => $this->urlGenerator->url('admin/smsBazaar/alias'),
            'ingest_url' => $this->urlGenerator->url('admin/smsBazaar/ingest'),
            'webhook_setup_url' => $this->urlGenerator->url('admin/smsBazaar/postSetupWebhook')];
        $routeMeta = $request->getAttributes()['_route_meta'];
        $rendered = $this->render($routeMeta['layout'], $data, 'uub_sms_bazaar');
        return $rendered->withHeader('Cache-Control', 'private, no-store');
    }

    public function alias(ServerRequestInterface $request): ResponseInterface
    {
        $aliasService = $this->container->get(EntityAliasService::class);
        $type = RequestUtils::param('type', EntityAliasService::TYPE_CATEGORY);
        $type = in_array($type, [EntityAliasService::TYPE_CATEGORY, EntityAliasService::TYPE_PLATFORM,
            EntityAliasService::TYPE_COUNTRY, EntityAliasService::TYPE_OTHER], true) ? $type : EntityAliasService::TYPE_CATEGORY;
        $cursor = RequestUtils::param('cursor', 0);
        $rows = $aliasService->recent((int)$type, (int)$cursor, 20);
        $editId = RequestUtils::param('id', 0);
        // 新增表单也提供全部键，模板无需判空
        $form = $editId > 0 ? $aliasService->readById((int)$editId) : ['entity_type' => (int)$type, 'canonical' => '',
            'parent' => '', 'alias' => '', 'locale' => '', 'weight' => 0, 'status' => 0];
        $aliases = [];
        foreach ($rows as $row) {
            $aliases[] = ['id' => (int)$row['id'], 'canonical' => (string)$row['canonical'], 'parent' => (string)$row['parent'],
                'alias' => (string)$row['alias'], 'locale' => (string)$row['locale'], 'weight' => (int)$row['weight'],
                'status' => (int)$row['status'], 'editUrl' => $this->urlGenerator->url('admin/smsBazaar/alias', ['type' => $type, 'id' => (int)$row['id']])];
        }
        $nextUrl = '';
        if (count($rows) === 20) {
            $nextUrl = $this->urlGenerator->url('admin/smsBazaar/alias', ['type' => $type, 'cursor' => (int)$rows[19]['id']]);
        }
        $language = [];
        foreach (['submit', 'update', 'operation_success', 'no_data_available', 'next_page'] as $key) $language[$key] = $this->language->get($key);
        foreach (['alias_title', 'alias_description', 'alias_type', 'alias_type_category', 'alias_type_platform', 'alias_type_country',
            'alias_type_other', 'alias_canonical', 'alias_parent', 'alias_alias', 'alias_locale', 'alias_weight',
            'alias_status', 'alias_normal', 'alias_disabled', 'alias_delete', 'alias_delete_confirm', 'alias_new',
            'alias_editing', 'alias_tip'] as $key) {
            $language['uub_sms_bazaar_' . $key] = $this->language->get('uub_sms_bazaar_' . $key);
        }
        $typeTabs = [];
        foreach ([EntityAliasService::TYPE_CATEGORY => 'alias_type_category', EntityAliasService::TYPE_PLATFORM => 'alias_type_platform',
            EntityAliasService::TYPE_COUNTRY => 'alias_type_country', EntityAliasService::TYPE_OTHER => 'alias_type_other'] as $value => $label) {
            $typeTabs[] = ['value' => $value, 'text' => $language['uub_sms_bazaar_' . $label], 'selected' => (int)$type === $value,
                'url' => $this->urlGenerator->url('admin/smsBazaar/alias', ['type' => $value])];
        }
        $typeOptions = [];
        foreach ($typeTabs as $tab) {
            $typeOptions[] = ['value' => $tab['value'], 'text' => $tab['text'], 'selected' => (int)($form['entity_type'] ?? $type) === $tab['value']];
        }
        $user = $request->getAttribute('user', []);
        $data = ['header' => ['title' => $language['uub_sms_bazaar_alias_title'], 'keywords' => '', 'description' => $language['uub_sms_bazaar_alias_description']],
            'language' => $language, 'menu' => $this->getAdminMenu(), 'menu_fixed' => ['parent' => 'smsBazaar', 'child' => 'alias'],
            'extra' => [], 'csrf_token' => $this->getCsrfToken((string)$user['salt']),
            'type_tabs' => $typeTabs, 'type_options' => $typeOptions, 'aliases' => $aliases, 'next_url' => $nextUrl,
            'form' => $form, 'edit_id' => (int)$editId, 'current_type' => (int)$type,
            'save_url' => $this->urlGenerator->url('admin/smsBazaar/postAliasSave'),
            'delete_url' => $this->urlGenerator->url('admin/smsBazaar/postAliasDelete')];
        $rendered = $this->render($routeMeta['layout'], $data, 'uub_sms_bazaar');
        return $rendered->withHeader('Cache-Control', 'private, no-store');
        return $this->render($routeMeta['layout'], $data, 'uub_sms_bazaar');
    }

    public function postSaveSetting(ServerRequestInterface $request): ResponseInterface
    {
        $input = [];
        foreach (SmsBazaarSettingsService::TRADE_TYPES as $type) {
            $input['trade_switch'][$type] = RequestUtils::param('trade_switch_' . $type, 0);
        }
        $input['require_audit'] = RequestUtils::param('require_audit', 0);
        foreach (['expire_hours' => 72, 'post_permission' => 0, 'match_top' => 3, 'refresh_cooldown_hours' => 4,
            'rematch_notify_hours' => 24, 'notify_hourly_cap' => 5, 'publish_hourly_limit' => 10] as $field => $default) {
            $input[$field] = RequestUtils::param($field, $default);
        }
        $input['banned_categories'] = $this->textToMap(RequestUtils::param('banned_text', '', false));
        $input['gray_categories'] = $this->textToMap(RequestUtils::param('gray_text', '', false));
        $input['bot_token'] = RequestUtils::param('bot_token', '', false);
        $input['allowed_chats_text'] = RequestUtils::param('allowed_chats_text', '', false);
        $input['channel_sync_enabled'] = RequestUtils::param('channel_sync_enabled', 0);
        $input['channel_chat_ids_text'] = RequestUtils::param('channel_chat_ids_text', '', false);
        $input['pipeline_enabled'] = RequestUtils::param('pipeline_enabled', 0);
        $input['auto_alias_enabled'] = RequestUtils::param('auto_alias_enabled', 0);
        /* AI 能力开关：逐字段收集（表单缺失时回落默认：均衡档 0.65 / 种子关） */
        $input['ai_min_probability'] = RequestUtils::param('ai_min_probability', 0.65);
        $input['ai_match_seed'] = RequestUtils::param('ai_match_seed', 0);
        $input['miniapp_slug'] = RequestUtils::param('miniapp_slug', '', false);
        try {
            $this->container->get(SmsBazaarSettingsService::class)->saveSetting($input);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->frontendText($error->getMessage()), $error->getCode());
        }
        return $this->successMessage($this->language->get('operation_success'), 0, $this->urlGenerator->url('admin/smsBazaar/setting'));
    }

    public function postAliasSave(ServerRequestInterface $request): ResponseInterface
    {
        $id = RequestUtils::param('id', 0);
        $row = [
            'entity_type' => RequestUtils::param('entity_type', EntityAliasService::TYPE_CATEGORY),
            'canonical' => trim(RequestUtils::param('canonical', '', false)),
            'parent' => trim(RequestUtils::param('parent', '', false)),
            'alias' => trim(RequestUtils::param('alias', '', false)),
            'locale' => trim(RequestUtils::param('locale', '', false)),
            'weight' => RequestUtils::param('weight', 0),
            'status' => RequestUtils::param('status', 0),
        ];
        if (!in_array($row['entity_type'], [EntityAliasService::TYPE_CATEGORY, EntityAliasService::TYPE_PLATFORM,
            EntityAliasService::TYPE_COUNTRY, EntityAliasService::TYPE_OTHER], true)
            || preg_match('/^[a-z0-9_]{1,64}$/D', $row['canonical']) !== 1
            || ($row['parent'] !== '' && preg_match('/^[a-z0-9_]{1,64}$/D', $row['parent']) !== 1)
            || $row['alias'] === '' || strlen($row['alias']) > 128
            || strlen($row['locale']) > 8
            || ($row['entity_type'] === EntityAliasService::TYPE_PLATFORM && $row['parent'] === '')) {
            return $this->errorMessage($this->language->get('uub_sms_bazaar_alias_invalid'), 7);
        }
        $aliasService = $this->container->get(EntityAliasService::class);
        try {
            $id > 0 ? $aliasService->updateById((int)$id, $row) : $aliasService->insert($row);
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->frontendText($error->getMessage()), $error->getCode());
        }
        return $this->successMessage($this->language->get('operation_success'), 0,
            $this->urlGenerator->url('admin/smsBazaar/alias', ['type' => $row['entity_type']]));
    }

    public function postAliasDelete(ServerRequestInterface $request): ResponseInterface
    {
        $id = RequestUtils::param('id', 0);
        $alias = $this->container->get(EntityAliasService::class);
        $row = $id > 0 ? $alias->readById((int)$id) : [];
        if (!$row) {
            return $this->errorMessage($this->language->get('uub_sms_bazaar_alias_not_found'), 7);
        }
        $alias->deleteById((int)$id);
        return $this->successMessage($this->language->get('operation_success'), 0,
            $this->urlGenerator->url('admin/smsBazaar/alias', ['type' => (int)$row['entity_type']]));
    }

    /** 采集队列（Phase 1 人工降级：pending 由管理员转化或拒绝） */
    public function ingest(ServerRequestInterface $request): ResponseInterface
    {
        $cursor = RequestUtils::param('cursor', 0);
        $rows = $this->container->get(SmsRawIngestService::class)->queueReviewable((int)$cursor, 20);
        $statusNames = [IngestService::STATUS_PENDING => 'ingest_status_pending',
            IngestService::STATUS_REVIEW => 'ingest_status_review', IngestService::STATUS_NO_CONTACT => 'ingest_status_no_contact'];
        $sourceNames = [IngestService::SOURCE_GROUP_REPLY => 'ingest_source_reply', IngestService::SOURCE_GROUP_COMMAND => 'ingest_source_command',
            IngestService::SOURCE_PRIVATE_TEXT => 'ingest_source_private', 3 => 'ingest_source_import'];
        $binding = $this->container->get(SmsTgBindingService::class);
        $items = [];
        foreach ($rows as $row) {
            $profile = (int)$row['original_author_tg_id'] > 0
                ? $binding->readByTelegramId((int)$row['original_author_tg_id']) : [];
            /* AI 预填数据解码（人审/无联系方式落库时持久化的 ai_extract JSON） */
            $ai = [];
            if ((string)$row['ai_extract'] !== '') {
                $decoded = json_decode((string)$row['ai_extract'], true);
                if (is_array($decoded)) {
                    $ai = $decoded;
                }
            }
            $countries = isset($ai['countries']) && is_array($ai['countries']) ? $ai['countries'] : [];
            $items[] = [
                'author_display' => (string)($profile['display_name'] ?? ''),
                'author_bio' => (string)($profile['bio'] ?? ''),
                'id' => (int)$row['id'],
                'source_key' => $sourceNames[(int)$row['source_type']] ?? 'ingest_source_command',
                'status_key' => $statusNames[(int)$row['status']] ?? 'ingest_status_pending',
                'error_note' => (string)$row['error_note'],
                'chat_id' => (int)$row['chat_id'],
                'author' => (string)$row['original_author_username'] !== ''
                    ? '@' . (string)$row['original_author_username'] : ('#' . (string)$row['original_author_tg_id']),
                'raw_text' => (string)$row['raw_text'],
                'created_at' => date('Y-m-d H:i', (int)$row['created_at']),
                /* AI 预填：人审/无联系方式记录带 AI 已分析字段（ai_extract JSON），转化表单自动预填 */
                'prefill_title' => isset($ai['title']) && (string)$ai['title'] !== ''
                    ? (string)$ai['title'] : mb_substr(trim((string)$row['raw_text']), 0, 60, 'UTF-8'),
                'prefill_description' => (string)$row['raw_text'],
                'ai_target' => (($ai['intent'] ?? '') === 'demand') ? 'demand' : 'listing',
                'prefill_trade_type' => isset($ai['trade_type']) ? (int)$ai['trade_type'] : -1,
                'prefill_country' => $countries ? implode(',', $countries) : (string)($ai['country'] ?? ''),
                'prefill_service' => (string)($ai['service'] ?? ''),
                'prefill_contact' => (string)($ai['contact'] ?? ''),
                'prefill_price_min' => (float)($ai['price_min'] ?? 0),
                'prefill_price_max' => (float)($ai['price_max'] ?? 0),
            ];
        }
        $nextUrl = '';
        if (count($rows) === 20) {
            $nextUrl = $this->urlGenerator->url('admin/smsBazaar/ingest', ['cursor' => (int)$rows[19]['id']]);
        }
        $language = [];
        foreach (['submit', 'operation_success', 'no_data_available', 'next_page'] as $key) $language[$key] = $this->language->get($key);
        foreach (['ingest_title', 'ingest_description', 'ingest_source_reply', 'ingest_source_command', 'ingest_source_private', 'ingest_author', 'ingest_author_profile',
            'ingest_time', 'ingest_raw', 'ingest_convert', 'ingest_convert_tip', 'ingest_reject', 'ingest_reject_confirm',
            'ingest_empty', 'ingest_status_pending', 'ingest_status_review', 'ingest_status_no_contact',
            'import_title', 'import_tip', 'import_submit', 'import_empty', 'import_ok'] as $key) {
            $language['uub_sms_bazaar_' . $key] = $this->language->get('uub_sms_bazaar_' . $key);
        }
        $user = $request->getAttribute('user', []);
        $data = ['header' => ['title' => $language['uub_sms_bazaar_ingest_title'], 'keywords' => '', 'description' => ''],
            'language' => $language, 'menu' => $this->getAdminMenu(), 'menu_fixed' => ['parent' => 'smsBazaar', 'child' => 'ingest'],
            'extra' => [], 'csrf_token' => $this->getCsrfToken((string)$user['salt']),
            'items' => $items, 'next_url' => $nextUrl,
            'publish_url' => $this->urlGenerator->url('admin/smsBazaar/postIngestPublish'),
            'reject_url' => $this->urlGenerator->url('admin/smsBazaar/postIngestReject'),
        ];
        $routeMeta = $request->getAttributes()['_route_meta'];
        $rendered = $this->render($routeMeta['layout'], $data, 'uub_sms_bazaar');
        return $rendered->withHeader('Cache-Control', 'private, no-store');
    }

    public function postIngestPublish(ServerRequestInterface $request): ResponseInterface
    {
        $fields = [
            'trade_type' => RequestUtils::param('trade_type', 0),
            'title' => RequestUtils::param('title', '', false),
            'description' => RequestUtils::param('description', '', false),
            'contact' => RequestUtils::param('contact', '', false),
            'country' => RequestUtils::param('country', '', false),
            'service' => RequestUtils::param('service', '', false),
            'tags' => RequestUtils::param('tags', '', false),
            'price_min' => RequestUtils::param('price_min', 0.0),
            'price_max' => RequestUtils::param('price_max', 0.0),
        ];
        /* target=demand 转求购（收字头广告），默认货源保持原行为 */
        $target = (string)RequestUtils::param('target', 'listing', false);
        try {
            $ingestService = $this->container->get(IngestService::class);
            if (in_array($target, ['listing', 'demand'], true) && $target === 'demand') {
                $publishedId = $ingestService->convertToDemand(RequestUtils::param('ingest_id', 0), $fields);
                $resultKey = 'demand_id';
            } else {
                $publishedId = $ingestService->convertToListing(RequestUtils::param('ingest_id', 0), $fields);
                $resultKey = 'listing_id';
            }
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->frontendText($error->getMessage()), $error->getCode());
        }
        return $this->successMessage($this->language->get('operation_success'), 0,
            $this->urlGenerator->url('admin/smsBazaar/ingest'), 0, [$resultKey => $publishedId]);
    }

    public function postIngestReject(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $this->container->get(IngestService::class)
                ->reject(RequestUtils::param('ingest_id', 0), (string)RequestUtils::param('note', '', false));
        } catch (\Framework\Exception\BusinessException $error) {
            return $this->errorMessage($this->frontendText($error->getMessage()), $error->getCode());
        }
        return $this->successMessage($this->language->get('operation_success'), 0, $this->urlGenerator->url('admin/smsBazaar/ingest'));
    }

    /** 管理员粘贴导入（v3 流程 D）：空行/---- 分块，逐条入采集队列走 AI 流水线 */
    public function postIngestImport(ServerRequestInterface $request): ResponseInterface
    {
        $raw = (string)RequestUtils::param('paste_text', '', false);
        if (trim($raw) === '') {
            return $this->errorMessage($this->language->get('uub_sms_bazaar_import_empty'), 7);
        }
        $blocks = array_filter(array_map('trim',
            preg_split('/\n\s*\n|-{4,}/', $raw) ?: []), function ($b) {
                return $b !== '';
            });
        $blocks = array_slice($blocks, 0, 20);
        $imported = $this->container->get(IngestService::class)->importPaste(array_values($blocks));
        return $this->successMessage($this->language->get('uub_sms_bazaar_import_ok'), 0,
            $this->urlGenerator->url('admin/smsBazaar/ingest'), 0, ['imported' => $imported]);
    }

    /** 生成/复用 webhook 密钥并向 Telegram 注册 webhook */
    public function postSetupWebhook(ServerRequestInterface $request): ResponseInterface
    {
        $settings = $this->container->get(SmsBazaarSettingsService::class);
        $config = $settings->configuration();
        if ((string)($config['bot_token'] ?? '') === '') {
            return $this->errorMessage($this->language->get('uub_sms_bazaar_webhook_need_token'), 7);
        }
        $secret = (string)($config['webhook_secret'] ?? '');
        if ($secret === '') {
            $secret = bin2hex(random_bytes(16));
        }
        $url = rtrim((string)($this->container->get('appConfig')['domain'] ?? ''), '/') . '/api/sms/tgWebhook';
        $result = $this->container->get(TelegramBotService::class)->setWebhook($url, $secret);
        if (empty($result['ok'])) {
            return $this->errorMessage($this->language->get('uub_sms_bazaar_webhook_failed') . ': ' . (string)($result['description'] ?? 'unknown'), 7);
        }
        $settings->saveWebhookSecret($secret);
        /* 命令菜单随 webhook 一并同步（失败静默，call 已吞错）；改命令清单后重跑本动作即可 */
        $this->container->get(TelegramBotService::class)->syncCommands([
            'post' => (string)$this->language->get('uub_sms_bazaar_cmd_post_desc'),
            'match' => (string)$this->language->get('uub_sms_bazaar_cmd_match_desc'),
            'help' => (string)$this->language->get('uub_sms_bazaar_cmd_help_desc'),
        ]);
        return $this->successMessage($this->language->get('uub_sms_bazaar_webhook_ok'), 0,
            $this->urlGenerator->url('admin/smsBazaar/setting'), 0, ['url' => $url]);
    }

    /** @var \App\I18n\LanguageManager|null 专用前台语言包管理器（业务错误键在前台包，见 NotifyService::frontendLang 同款背景） */
    private $frontendLang = null;

    /**
     * 业务错误键取词（混包）：捕获的 BusinessException 键横跨前台包
     * （uub_sms_*，如采集转化）与 admin 包（uub_sms_bazaar_*，如表单校验）。
     * 后台请求只装 admin 包 → 前台包键经自建实例补装；admin 包键走请求已装的
     * 共享管理器。两包都缺时原样返回键名（不吞错误信息）。
     */
    private function frontendText(string $key): string
    {
        if (!$this->frontendLang instanceof \App\I18n\LanguageManager) {
            $this->frontendLang = new \App\I18n\LanguageManager(
                $this->container->get('i18nConfig'),
                $this->container->get(\App\Services\System\KeyValueService::class)
            );
        }
        $locale = strtolower((string)explode('-', (string)$this->container->get(\App\Utils\I18nDateFormatter::class)->getLocale())[0]);
        $this->frontendLang->loadLanguage($locale !== '' ? $locale : 'zh');
        $value = (string)$this->frontendLang->get($key);
        if (strpos($value, 'language pack does not exist') === false) {
            return $value;
        }
        return (string)$this->language->get($key);
    }

    /** @return array "code=value" 每行一条的文本转映射 */
    private function textToMap(string $text): array
    {
        $map = [];
        foreach (preg_split('/\r\n|\r|\n/', trim($text)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '=') === false) {
                continue;
            }
            list($code, $value) = array_map('trim', explode('=', $line, 2));
            if ($code !== '' && $value !== '') {
                $map[$code] = $value;
            }
        }
        return $map;
    }

    /** @return string 映射转 "code=value" 每行一条的文本 */
    private function mapToText(array $map): string
    {
        $lines = [];
        foreach ($map as $code => $value) {
            $lines[] = $code . '=' . $value;
        }
        return implode("\n", $lines);
    }
}

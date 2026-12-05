<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Plugins\uuub_ai_hub\Services\AiHubException;
use Plugins\uuub_ai_hub\Services\AiHubService;
use Plugins\uub_sms_bazaar\Support\ContentFingerprint;

/**
 * AI 采集流水线（Phase 2）：/post 采集 → L0 规则 → L1 jev 意图 → L2 extract 抽取 → 归一上架。
 * 全链路可降级：hub 未启用/预算耗尽/配置缺失 → 记录保持 pending（人工队列接管）；
 * 协议/网络错误抛出交由调度器重试；抽取失败或 jev review → needs_review 人审。
 * canonical 别名归一优先于模型自由输出（v3 原则）。
 */
final class IngestPipelineService
{
    use StatefulTrait;

    /** @var Container */
    private $container;

    /** @var SmsRawIngestService */
    private $ingest;

    /** @var SmsListingService */
    private $listing;

    /** @var SmsDemandService */
    private $demand;

    /** @var EntityAliasService */
    private $alias;

    /** @var SmsBazaarSettingsService */
    private $settings;

    /** @var NotifyService */
    private $notify;

    /** @var SmsListingTagService */
    private $tags;

    /** @var MatchService */
    private $match;

    /** @var SmsTgBindingService */
    private $binding;

    public function __construct(Container $container)
    {
        $this->container = $container;
        $this->ingest = $container->get(SmsRawIngestService::class);
        $this->listing = $container->get(SmsListingService::class);
        $this->demand = $container->get(SmsDemandService::class);
        $this->alias = $container->get(EntityAliasService::class);
        $this->settings = $container->get(SmsBazaarSettingsService::class);
        $this->notify = $container->get(NotifyService::class);
        $this->tags = $container->get(SmsListingTagService::class);
        $this->match = $container->get(MatchService::class);
        $this->binding = $container->get(SmsTgBindingService::class);
    }

    /**
     * 公共抽取链：L2 jsonChat 抽取 + 别名库归一（多国家→GL+attrs）。
     * 流水线 process() 与 Mini App AI 预览共用，保证口径一致。
     * 抛 AiHubException（消费方按码降级）；归一失败静默置空。
     *
     * @return array ['title','country','service','countries','price_min','price_max','currency','support_second','number_type','contact','attrs']
     */
    public function extractNormalized(string $text, array $opt = []): array
    {
        $titleSource = (string)($opt['title_fallback_text'] ?? $text);
        $hub = $this->resolveHub();
        if ($hub === null) {
            throw new AiHubException('hub_unavailable', AiHubException::CODE_CONFIG);
        }
        /* 混合广告拆分用角色约束：只抽对应半段（拆分路径各传一次 supply/demand，普通路径不带） */
        $roleOnly = isset($opt['role_only']) ? (string)$opt['role_only'] : '';
        unset($opt['role_only']);
        $prompt = 'You extract structured fields from SMS-verification reseller trade ads. Output only the JSON object. Unknown values must be null. The message may begin with "Author:"/"Bio:" lines — those are the SENDER PROFILE context. contact: the @username/phone/Telegram handle appearing in the AD MESSAGE TEXT itself; ONLY if the ad text contains no contact at all, use the contact the Author/Bio profile designates for business inquiries (e.g. "联系客服 @X" or "广告号不回复，关注频道 @Y" — pick the customer-service/inquiry handle, not a channel/group); null if neither the ad text nor the profile designates one. title: a concise ad headline IN THE SAME LANGUAGE AS THE AD TEXT (do not translate). country: ISO2 codes comma-separated (e.g. "US" or "US,GB"); when specific countries/dial codes are listed, enumerate every one (e.g. "+81,+353" = "JP,IE"); use "GL" only when the ad claims worldwide/no country list, null if unclear. service: lowercase platform name (telegram/whatsapp/google/openai...) or category (sms/account/kyc/domain/payment...); for a multi-business service list (e.g. "全球接码 KYC 代实名 代付 代充值 代开会员 云服务") use the LEAD/first-listed business ("全球接码 …" = sms, not "other"), and "other" only when no category or platform fits at all. trade_type: judge by BUSINESS SUBSTANCE, not delivery form. 0 = phone-number SMS verification (numbers or API receiving SMS OTP). 1 = finished accounts sold as assets (Telegram numbers/TData/sessions, Gmail/GV/BM accounts sold to own). 2 = mixed, 3 = other trade (only when nothing above fits — multi-line service ads take the LEAD business\'s type, 2 only when multiple businesses are equally primary), 4 = email verification service (mailboxes or email API used to RECEIVE verification codes for registering other platforms, e.g. Gmail API). Selling the account itself = 1; selling code-receiving capability = 0 (SMS) or 4 (email). Jargon: TN=Telegram number, GV=Google Voice, BM=Facebook Business Manager, TT=Twitter/X or TikTok, 飞机号/直登号/白号=Telegram or SMS-registered account, 三网=China Mobile/Unicom/Telecom real SIM, 接码=SMS verification, 邮箱接码=email verification codes, 实卡=real SIM card, 虚商卡=virtual-carrier SIM, 老号=aged account, 协议号=software-generated (VOIP-like) account, WS=WhatsApp, TK=TikTok, INS=Instagram, X=Twitter/X, 收/求/收购=seeking to buy, 出/低价出=offering to sell, 扫号/黑机号=accounts mass-produced by bulk-registration devices (count as finished accounts, trade_type 1, when bought/sold), 大小黑机=bulk-registration devices, 机房=datacenter traffic, 欧混=Euro-mixed countries, 月卡=monthly plan, 养号=farmed/maintained account, 二次接码号=account whose number can receive further codes, 授权号/跳转号/token号/环境号/串码号/通讯录号=finished accounts sold with login artifacts, 卡商=SIM card source dealer, 号商=account dealer, 猫池=SIM-hosting modem pool, 料/内料/外料/轨道料=bank card+ID data (banned category). support_second: 1 if second-time SMS supported (for trade_type 4: mailbox can receive repeatedly), 0 if explicitly not, 2 if unstated. number_type: 1 real SIM, 2 voip, 3 mixed, 0 unknown (leave 0 for email/account items)' . $this->roleOnlyClause($roleOnly);
        $fields = $hub->jsonChat('extract',
            $prompt,
            $text,
            ['fields' => ['title' => 'string', 'country' => 'string', 'service' => 'string',
                'price_min' => 'float', 'price_max' => 'float', 'currency' => 'string',
                'trade_type' => 'int', 'support_second' => 'int', 'number_type' => 'int', 'contact' => 'string'],
                'required' => ['title']],
            /* 交互式预览：单次尝试 + 20s 上限（EdgeOne 回源超时 ~30-45s，实测 2×24s 必被网关掐断）；
               max_tokens 1000 防思考型模型把配额耗在推理上导致 JSON 截断 */
            $opt + ['json_mode' => true, 'timeout' => 20, 'max_tokens' => 1000, 'attempts' => 1]);
        try {
            $countries = $this->alias->resolveCountries((string)($fields['country'] ?? ''));
        } catch (\Framework\Exception\BusinessException $ignored) {
            $countries = [];
        }
        try {
            $service = $this->alias->resolveService((string)($fields['service'] ?? ''));
        } catch (\Framework\Exception\BusinessException $ignored) {
            /* AI 发现的新服务/黑话：自动注册进别名库（locale=auto 标记，管理员 UI 可改删） */
            $service = !empty($this->settings->configuration()['auto_alias_enabled'])
                ? $this->alias->autoRegisterService((string)($fields['service'] ?? ''))
                : '';
        }
        $title = trim((string)($fields['title'] ?? ''));
        if ($title === '' || mb_strlen($title, 'UTF-8') > 200) {
            $title = mb_substr(trim($titleSource), 0, 60, 'UTF-8');
        }
        $priceMin = min(999999.9999, max(0.0, (float)($fields['price_min'] ?? 0)));
        $priceMax = min(999999.9999, max(0.0, (float)($fields['price_max'] ?? 0)));
        if ($priceMax > 0 && $priceMax < $priceMin) {
            $priceMax = $priceMin;
        }
        $currency = strtoupper((string)($fields['currency'] ?? 'USD'));
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            $currency = 'USD';
        }
        $tradeType = (int)($fields['trade_type'] ?? 0);
        return [
            'title' => $title,
            'trade_type' => in_array($tradeType, [0, 1, 2, 3, 4], true) ? $tradeType : 0,
            'country' => count($countries) > 1 ? 'GL' : ($countries[0] ?? ''),
            'countries' => $countries,
            'service' => $service,
            'price_min' => $priceMin,
            'price_max' => $priceMax,
            'currency' => $currency,
            /* 缺键时无法取值（AI 省略字段）：真分支再兜一次默认，未声明就不会被误判成"不支持二次" */
            'support_second' => in_array((int)($fields['support_second'] ?? 2), [0, 1, 2], true) ? (int)($fields['support_second'] ?? 2) : 2,
            'number_type' => in_array((int)($fields['number_type'] ?? 0), [0, 1, 2, 3], true) ? (int)($fields['number_type'] ?? 0) : 0,
            'contact' => trim((string)($fields['contact'] ?? '')),
            'attrs' => count($countries) > 1 ? ['countries' => $countries] : [],
        ];
    }

    /** 混合广告拆分的 L2 角色约束：只抽 supply 或 demand 半段；普通路径传空串不加约束 */
    private function roleOnlyClause(string $roleOnly): string
    {
        if ($roleOnly === 'supply') {
            return ' The ad contains BOTH a seeking part and an offering part: extract ONLY the offering/selling part (出/出售/直出/现货/低价出/供应...); every field (title, country, service, trade_type, prices, contact) must describe that part alone and ignore the seeking part. country: enumerate every dial code/name appearing in the offering part as ISO2 (e.g. "机房直出 +86码 +63 +62 +55" = "CN,PH,ID,BR"); never default to US and never reuse countries from the seeking part or the sender profile.';
        }
        if ($roleOnly === 'demand') {
            return ' The ad contains BOTH a seeking part and an offering part: extract ONLY the seeking/buying part (寻/收/求/收购/要量/来个卖X的...); every field (title, country, service, trade_type, prices, contact) must describe that part alone and ignore the offering part. country: enumerate every dial code/name appearing in the seeking part as ISO2 (e.g. "寻 +84 +44 +52 全球卡商" = "VN,GB,MX"); never default to US and never reuse countries from the offering part or the sender profile.';
        }
        return '';
    }

    /**
     * 处理一条 pending 采集记录。返回结果摘要（日志/任务面板用）。
     *
     * @return array ['status' => published|manual|review|rejected|skipped, 'id' => int]
     */
    public function process(int $ingestId): array
    {
        $this->clearStates();
        $row = $this->ingest->readById($ingestId);
        if (!$row || (int)$row['status'] !== IngestService::STATUS_PENDING) {
            return ['status' => 'skipped', 'id' => $ingestId];
        }
        $config = $this->settings->configuration();
        if (empty($config['pipeline_enabled'])) {
            return ['status' => 'manual', 'id' => $ingestId];
        }
        $hub = $this->resolveHub();
        if ($hub === null) {
            /* hub 未启用：静默留在人工队列（v3 原则 5 降级） */
            return ['status' => 'manual', 'id' => $ingestId];
        }
        $text = (string)$row['raw_text'];
        $opt = ['consumer' => 'uub_sms_bazaar', 'ref' => 'ingest:' . $ingestId];
        /* 作者档案上下文（显示名+bio）：显示名常含品类信号（如"三网一手""Gmail批发"） */
        $profile = $this->authorProfile((int)$row['original_author_tg_id']);
        $context = $this->profileContext($profile);

        /* L0 硬拒：禁止品类关键词 */
        foreach ($config['banned_categories'] as $label) {
            if ($label !== '' && mb_stripos($text, (string)$label, 0, 'UTF-8') !== false) {
                $this->ingest->updateStatus($ingestId, IngestService::STATUS_REJECTED, 'banned:' . $label);
                $this->notify->pipelineNotice((int)$row['chat_id'], $this->sourceReplyId($row), $this->notify->text('uub_sms_bot_reject_banned'));
                return ['status' => 'rejected', 'id' => $ingestId];
            }
        }

        /* L1 jev 意图判断：supply/demand/noise/spam + 是否值得入库 */
        try {
            $decisions = $hub->decide('intent', [
                'state' => ['source' => 'telegram_group_sms_bazaar_post', 'text' => $context . $text],
                'questions' => [
                    'intent' => ['type' => 'choice',
                        'instructions' => 'Classify the message (a supply/demand ad in an SMS-verification reseller group; the Author/Bio lines above the text are the sender\'s profile and count as evidence). The ad text is the primary evidence and outweighs the profile when they conflict (e.g. a profile about SMM does not turn an in-text account deal into SMM). Jargon: 收/求/收购/寻=seeking to buy (demand), 要量/稳定要量/每天要量/稳定每天几百=needs steady volume (demand), 有的联系/有货的联系=whoever has stock, contact me (demand; contrast 要的联系/需要的联系=if you want it, contact me, which is supply), 滴滴/滴滴我=contact me (demand), 出/出售/低价出=offering to sell (supply), 扫号/扫出来的号/黑机号=accounts mass-produced by registration tools and sold as assets, 大小黑机=bulk-registration devices, 黑机扫号=accounts scanned from such devices (account trading, in scope; demand when prefixed 收), 机房=datacenter traffic (mere context, not a business category), 欧混=Euro-mixed countries, 月卡=monthly plan, api=API access, 实卡=real SIM card, 接码=SMS verification, 能接短信/能发短信=the SIM card\'s two-way SMS capability, an in-scope card feature for supply and demand alike (only ads offering SMS sending as a service/群发/代发 are out of scope), 老号=aged account, WS=WhatsApp, INS=Instagram, TG/飞机=Telegram, GV=Google Voice, 白号/直登号=fresh SMS-registered account, 养号=farming/maintaining accounts for sale, 二次接码号=account sold with its number able to receive further codes, 授权号/跳转号/token号/环境号/串码号/通讯录号=finished accounts sold with login artifacts, 62数据=WeChat login-data file, 卡商=SIM card source dealer (phone cards, in scope; NOT bank cards), 号商=account dealer, 猫池=SIM-hosting modem pool, 虚商卡=virtual-carrier SIM (170/171), 料/草/内料/外料/轨道料=bank card+ID data bundles (banned), 信封号=stolen accounts, 菠菜=gambling.',
                        'criteria' => [
                            'supply' => 'Offering SMS-verification numbers, accounts or related trading services for sale or rent.',
                            'demand' => 'Seeking to buy/rent SMS-verification numbers, accounts or related trading services (buying scanned/bulk-registered accounts counts).',
                            'noise' => 'Ordinary chat, question or unrelated content.',
                            'spam' => 'Attack ads, fraud, banned categories (bank cards 料/内料/外料/轨道料, ID documents, payment credentials).',
                            'out_of_scope' => 'Other businesses outside this marketplace: SMM panels (members/views/reactions), mass-messaging/bulk-DM services or software (群发/私信群发/拉群引流 — whether offered as a service or sold as a tool/script), marketing or traffic tools, bulk registration bots/tools, virtual cards, hosting. Not number-SMS and not account trading. Bulk-registered/scanned accounts (扫号/黑机号) ARE account trading and in scope; only the tools/devices themselves are out of scope.',
                        ]],
                    'worth_ingesting' => ['type' => 'noul',
                        'instructions' => 'Is the message a real trade offer/demand with enough substance to publish (not empty chatter)? A short ad naming a product plus a buy/sell verb is substantive (e.g. "美国ws 月卡api 低价出" = selling US WhatsApp monthly API cheap); missing price, quantity or contact does NOT make it empty — contact is resolved from the author profile later. Availability questions (谁有X / 有沒有X / 有货吗 / 求X) are the group\'s standard way of asking for stock — substantive demand intent, not empty chatter.'],
                    'mixed_intent' => ['type' => 'noul',
                        'instructions' => 'Does the ad contain BOTH a seeking/buying part AND an offering/selling part, each naming concrete tradeable goods or services? Seeking markers: 寻/收/求/收购/要量/找/来个卖X的. Offering markers: 出/出售/直出/现货/低价出/供应. Answer close to 1.0 only when BOTH parts name real items (e.g. "寻...全球卡商 跑Tg 拦截台" + "机房直出 +86码 +63 +62 +55 等等" = seeking dealers AND offering own datacenter numbers → 1.0). "机房直出/现货/直供" followed by concrete dial codes or goods is an offering part even without the word 出. Single-intent ads or ordinary chat answer close to 0.0.'],
                ],
                /* 置信度门槛由后台「AI 判定门槛」配置（严格 0.8 / 均衡 0.65 / 激进 0.5，缺省 0.65）；
                   choice 与 worth_ingesting(noul)、mixed_intent 三题共用；历史上 0.65 档实测
                   sub-threshold 样本方向全对（丢分均为对冲），出现判反个例则调回严格档 */
            ], $opt + ['min_probability' => (float)($config['ai_min_probability'] ?? 0.65)]);
        } catch (AiHubException $error) {
            if (in_array($error->getCode(), [AiHubException::CODE_BUDGET, AiHubException::CODE_CONFIG], true)) {
                return ['status' => 'manual', 'id' => $ingestId];
            }
            throw $error;
        }
        $intent = (string)($decisions['intent']['value'] ?? 'noise');
        /* 混合广告（供需两半同在）整体意图仍为供需 → 先于置信度门槛走拆分：混合内容的 intent
           天然被两半摊薄（如"寻卡商+机房直出" demand p=0.74），selected 门槛挡住的恰是拆分最该
           处理的内容；intent 为 noise/spam/out_of_scope 时不拆（整体定性优先），落入下方原有门槛 */
        if (in_array($intent, ['supply', 'demand'], true)
            && ($decisions['mixed_intent']['status'] ?? '') === 'selected'
            && ($decisions['mixed_intent']['value'] ?? false) === true) {
            return $this->processSplit($row, $context, $text, $opt, $profile, $config);
        }
        if (($decisions['intent']['status'] ?? '') === 'needs_review'
            || ($decisions['worth_ingesting']['status'] ?? '') === 'needs_review') {
            /* 摘要附 mixed/worth 判定细节与 intent 次优差距（margin）：人审原因可自诊断，
               margin 大=闲聊/范围外对冲（方向笃定），margin 小=供需撕裂（谨慎转化） */
            $this->ingest->updateStatus($ingestId, IngestService::STATUS_REVIEW,
                'jev review ' . $intent . ' p=' . (string)($decisions['intent']['probability'] ?? '?')
                . ' m=' . (string)($decisions['intent']['margin'] ?? '?')
                . ' mixed=' . (string)($decisions['mixed_intent']['status'] ?? '?') . '/'
                . (string)($decisions['mixed_intent']['probability'] ?? '?')
                . ' worth=' . (string)($decisions['worth_ingesting']['status'] ?? '?'));
            /* 人审记录顺跑 L2 抽取，转化表单自动预填用（失败静默，仅存意图方向） */
            $extracted = null;
            $contact = '';
            try {
                $extracted = $this->extractNormalized($context . $text,
                    $opt + ['attempts' => 2, 'timeout' => 40, 'max_tokens' => 1000, 'title_fallback_text' => $text]);
                $contact = $this->resolveContact($extracted['contact'], $text, $profile['bio'], (string)$row['original_author_username']);
            } catch (\Throwable $ignored) {
            }
            $this->storeReviewExtract($ingestId, $intent, (float)($decisions['intent']['probability'] ?? 0), $extracted, $contact);
            $this->notify->pipelineNotice((int)$row['chat_id'], $this->sourceReplyId($row), $this->notify->text('uub_sms_bot_review_queued'));
            return ['status' => 'review', 'id' => $ingestId];
        }
        if ($intent === 'noise' || $intent === 'spam' || $intent === 'out_of_scope') {
            $this->ingest->updateStatus($ingestId, IngestService::STATUS_REJECTED, 'jev:' . $intent);
            $this->notify->pipelineNotice((int)$row['chat_id'], $this->sourceReplyId($row),
                $this->notify->text('uub_sms_bot_reject_unrelated'));
            return ['status' => 'rejected', 'id' => $ingestId];
        }
        $role = $intent === 'demand' ? 'demand' : 'supply';

        /* L2 公共抽取链（含归一）；pipeline 无网关约束，保留 2 次重试；schema 失败 → 人审 */
        try {
            $extracted = $this->extractNormalized($context . $text,
                $opt + ['attempts' => 2, 'timeout' => 40, 'max_tokens' => 1000, 'title_fallback_text' => $text]);
        } catch (AiHubException $error) {
            if ($error->getCode() === AiHubException::CODE_SCHEMA) {
                $this->storeReviewExtract($ingestId, $intent, (float)($decisions['intent']['probability'] ?? 0), null, '');
                $this->ingest->updateStatus($ingestId, IngestService::STATUS_REVIEW, 'schema failed');
                return ['status' => 'review', 'id' => $ingestId];
            }
            if (in_array($error->getCode(), [AiHubException::CODE_BUDGET, AiHubException::CODE_CONFIG], true)) {
                return ['status' => 'manual', 'id' => $ingestId];
            }
            throw $error;
        }
        /* 联系方式裁定（优先级：广告原文 > 作者 bio 指定联系方式 > 作者 username，详见 resolveContact） */
        $contact = $this->resolveContact($extracted['contact'], $text, $profile['bio'],
            (string)$row['original_author_username']);
        if ($contact === '' || mb_strlen($contact, 'UTF-8') > 255) {
            /* 无联系方式记录的 L2 抽取其实已完整，AI 预填数据照存（管理员补联系方式即可转化） */
            $this->storeReviewExtract($ingestId, $intent, (float)($decisions['intent']['probability'] ?? 0), $extracted, '');
            $this->ingest->updateStatus($ingestId, IngestService::STATUS_NO_CONTACT, 'no reachable contact');
            $this->notify->pipelineNotice((int)$row['chat_id'], $this->sourceReplyId($row),
                $this->notify->text('uub_sms_bot_no_contact'));
            return ['status' => 'no_contact', 'id' => $ingestId];
        }
        if ($role === 'demand') {
            $demandId = $this->insertDemandRecord($row, $extracted, $contact, $config);
            $this->ingest->updateStatus($ingestId, IngestService::STATUS_PUBLISHED, 'demand#' . $demandId);
            $this->notifyDemandPublished($row, $this->demand->readById($demandId),
                $this->match->match($text, (int)($config['match_top'] ?? 3), (int)$row['original_author_tg_id'],
                    $this->matchSeed($config, $extracted)));
            return ['status' => 'published', 'id' => $ingestId, 'target' => 'demand:' . $demandId];
        }
        $listingId = $this->insertListingRecord($row, $extracted, $contact, $config);
        $this->ingest->updateStatus($ingestId, IngestService::STATUS_PUBLISHED, 'listing#' . $listingId);
        $listing = $this->listing->readById($listingId);
        $this->notifyListingPublished($row, $listing,
            $this->match->matchDemands($listing, (int)($config['match_top'] ?? 3)));
        return ['status' => 'published', 'id' => $ingestId, 'target' => 'listing:' . $listingId];
    }

    /** 流水线 demand 落库（description 用采集原文，与人工转化同口径） */
    private function insertDemandRecord(array $row, array $extracted, string $contact, array $config): int
    {
        $now = time();
        return $this->demand->insert([
            'user_id' => 0,
            'author_tg_id' => (int)$row['original_author_tg_id'],
            'trade_type' => $extracted['trade_type'],
            'country_iso2' => $extracted['country'],
            'canonical_service' => $extracted['service'],
            'budget_max' => $extracted['price_max'],
            'currency' => $extracted['currency'],
            'need_second' => $extracted['support_second'] === 1 ? 1 : 2,
            'quantity' => 0,
            'description' => mb_substr((string)$row['raw_text'], 0, 500, 'UTF-8'),
            'contact' => $contact,
            'contact_key' => md5(ContentFingerprint::normalizeContact($contact)),
            'fingerprint' => (string)$row['fingerprint'],
            'source_ingest_id' => (int)$row['id'],
            'source_type' => (int)$row['source_type'],
            'status' => 1,
            'expire_at' => $now + (int)$config['expire_hours'] * 3600,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** 流水线 listing 落库 + 文本自动打标（L0 实体抽取：WS/谷歌/Tg/shein 等别名全部进 tag 表） */
    private function insertListingRecord(array $row, array $extracted, string $contact, array $config): int
    {
        $now = time();
        $listingId = $this->listing->insert([
            'user_id' => 0,
            'author_tg_id' => (int)$row['original_author_tg_id'],
            'role_tag' => 1,
            'trade_type' => $extracted['trade_type'],
            'country_iso2' => $extracted['country'],
            'canonical_service' => $extracted['service'],
            'title' => $extracted['title'],
            'description' => mb_substr((string)$row['raw_text'], 0, 500, 'UTF-8'),
            'attrs' => $extracted['attrs'] ? serialize($extracted['attrs']) : '',
            'price_min' => $extracted['price_min'],
            'price_max' => $extracted['price_max'],
            'currency' => $extracted['currency'],
            'stock_status' => 1,
            'support_second' => $extracted['support_second'],
            'number_type' => $extracted['number_type'],
            'contact' => $contact,
            'contact_key' => md5(ContentFingerprint::normalizeContact($contact)),
            'fingerprint' => (string)$row['fingerprint'],
            'source_ingest_id' => (int)$row['id'],
            'source_type' => (int)$row['source_type'],
            'refresh_at' => $now,
            'status' => 1,
            'expire_at' => $now + (int)$config['expire_hours'] * 3600,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        foreach ($this->match->tagsForText($extracted['title'] . ' ' . $contact, $extracted['service']) as $tagCode) {
            $this->tags->insert(['listing_id' => $listingId, 'canonical' => $tagCode, 'tag_type' => 0, 'status' => 0]);
        }
        return $listingId;
    }

    /** demand 上架通知集：频道同步 + 群内回贴/私聊作者 + 匹配货源回贴（单实体与拆分路径共用） */
    private function notifyDemandPublished(array $row, array $demandRow, array $matchedListings): void
    {
        $this->notify->announceDemand($demandRow);
        /* 回执归一：群内回贴 + 私聊作者（偏好开关控制） */
        $this->notify->publishNotice($demandRow, (int)$row['chat_id'],
            $this->sourceReplyId($row), (int)$row['original_author_tg_id'], true);
        /* 撮合回贴：需求上架后把匹配货源立即回贴到来源线程（/match 的自动版） */
        $this->notify->matchNotice((int)$row['chat_id'], $this->sourceReplyId($row), true, $matchedListings);
    }

    /** listing 上架通知集：反匹配 + 频道同步 + 群内回贴/私聊作者 + 匹配需求回贴（单实体与拆分路径共用） */
    private function notifyListingPublished(array $row, array $listing, array $matchedDemands): void
    {
        $this->notify->rematchNotify($listing);
        $this->notify->announceListing($listing);
        /* 回执归一：群内回贴 + 私聊作者（偏好开关控制，触发者不收私聊） */
        $this->notify->publishNotice($listing, (int)$row['chat_id'],
            $this->sourceReplyId($row), (int)$row['original_author_tg_id'], false);
        /* 反向撮合回贴：把正在找这类货的开放需求回贴给货源作者（口径同 rematchNotify） */
        $this->notify->matchNotice((int)$row['chat_id'], $this->sourceReplyId($row), false, $matchedDemands);
    }

    /**
     * AI 归一字段撮合种子（后台 ai_match_seed 开关）：需求的国家/服务并入撮合实体，
     * 弥补别名表认不出的新黑话；关闭时返回空数组，行为与旧版一致。
     */
    private function matchSeed(array $config, array $extracted): array
    {
        if (empty($config['ai_match_seed'])) {
            return [];
        }
        return [
            'countries' => array_values((array)($extracted['countries'] ?? [])),
            'platforms' => (string)($extracted['service'] ?? '') !== '' ? [(string)$extracted['service']] : [],
        ];
    }

    /**
     * 混合广告拆分：同一采集记录同时产出一条货源 + 一条需求（供需两半各自 L2 抽取归一）。
     * 调用前提：L1 mixed_intent 已确定为真且 intent 为供需（见 process 的拆分前置分支）。
     * 任一半 schema 失败/无联系方式 → 整条降级人审（不发布半成品），已抽到的一半存 ai_extract 预填。
     */
    private function processSplit(array $row, string $context, string $text, array $opt, array $profile, array $config): array
    {
        $ingestId = (int)$row['id'];
        /* 两半各自抽取（角色约束见 extractNormalized）；联系方式两半同源，裁定一次共用 */
        try {
            $supply = $this->extractNormalized($context . $text,
                $opt + ['attempts' => 2, 'timeout' => 40, 'max_tokens' => 1000, 'title_fallback_text' => $text, 'role_only' => 'supply']);
            $demand = $this->extractNormalized($context . $text,
                $opt + ['attempts' => 2, 'timeout' => 40, 'max_tokens' => 1000, 'title_fallback_text' => $text, 'role_only' => 'demand']);
        } catch (AiHubException $error) {
            if ($error->getCode() === AiHubException::CODE_SCHEMA) {
                $this->storeReviewExtract($ingestId, 'mixed', 0.0, null, '');
                $this->ingest->updateStatus($ingestId, IngestService::STATUS_REVIEW, 'mixed schema failed');
                return ['status' => 'review', 'id' => $ingestId];
            }
            if (in_array($error->getCode(), [AiHubException::CODE_BUDGET, AiHubException::CODE_CONFIG], true)) {
                return ['status' => 'manual', 'id' => $ingestId];
            }
            throw $error;
        }
        $contact = $this->resolveContact($supply['contact'], $text, $profile['bio'],
            (string)$row['original_author_username']);
        if ($contact === '' || mb_strlen($contact, 'UTF-8') > 255) {
            $this->storeReviewExtract($ingestId, 'mixed', 0.0, $supply, '');
            $this->ingest->updateStatus($ingestId, IngestService::STATUS_NO_CONTACT, 'no reachable contact');
            $this->notify->pipelineNotice((int)$row['chat_id'], $this->sourceReplyId($row),
                $this->notify->text('uub_sms_bot_no_contact'));
            return ['status' => 'no_contact', 'id' => $ingestId];
        }
        $listingId = $this->insertListingRecord($row, $supply, $contact, $config);
        $demandId = $this->insertDemandRecord($row, $demand, $contact, $config);
        $this->ingest->updateStatus($ingestId, IngestService::STATUS_PUBLISHED,
            'listing#' . $listingId . '+demand#' . $demandId);
        $matchTop = (int)($config['match_top'] ?? 3);
        /* 群内回贴两条（货源、需求各带各自方向的撮合结果），匹配各算各的 */
        $listing = $this->listing->readById($listingId);
        $this->notifyListingPublished($row, $listing, $this->match->matchDemands($listing, $matchTop));
        $this->notifyDemandPublished($row, $this->demand->readById($demandId),
            $this->match->match($text, $matchTop, (int)$row['original_author_tg_id'],
                $this->matchSeed($config, $demand)));
        return ['status' => 'published', 'id' => $ingestId,
            'target' => 'listing:' . $listingId . '+demand:' . $demandId];
    }

    /** 撮合/回执线程定位：回复采集的原消息（回复采集时用被回复消息） */
    private function sourceReplyId(array $row): int
    {
        return (int)$row['reply_to_message_id'] > 0 ? (int)$row['reply_to_message_id'] : (int)$row['message_id'];
    }

    /** 人审/无联系方式落库时持久化 AI 预填数据（转化表单自动预填用）；写失败静默不影响人审流程 */
    private function storeReviewExtract(int $ingestId, string $intent, float $probability, ?array $extracted, string $contact): void
    {
        $data = ['intent' => $intent, 'intent_probability' => $probability];
        if ($extracted !== null) {
            $data['title'] = (string)$extracted['title'];
            $data['country'] = (string)$extracted['country'];
            $data['countries'] = $extracted['countries'];
            $data['service'] = (string)$extracted['service'];
            $data['trade_type'] = (int)$extracted['trade_type'];
            $data['contact'] = $contact;
            $data['price_min'] = (float)$extracted['price_min'];
            $data['price_max'] = (float)$extracted['price_max'];
            $data['currency'] = (string)$extracted['currency'];
        }
        try {
            $this->ingest->updateAiExtract($ingestId, $data);
        } catch (\Throwable $ignored) {
        }
    }

    /**
     * 联系方式裁定（优先级：广告原文 > 作者 bio 指定联系方式 > 作者 username 快照）。
     * 业务惯例：代发广告的发帖号常为不回消息的小号，真实客服/频道入口写在 bio 里——
     * 正文自带联系方式时 bio 不得冒充（代发场景 bio 属于发帖人而非广告主）；
     * 正文没有联系方式时，bio 指定的客服/频道才是合法真实联系方式。
     * AI 抽取值须在对应来源中有证据（防幻觉），否则降级用确定性扫描。
     */
    private function resolveContact(string $aiContact, string $text, string $bio, string $authorUsername): string
    {
        if ($this->contactEvidencedIn($aiContact, $text)) {
            return $aiContact;
        }
        $textContact = $this->guessContactFromText($text);
        if ($textContact !== '') {
            return $textContact;
        }
        if ($this->contactEvidencedIn($aiContact, $bio)) {
            return $aiContact;
        }
        $bioContact = $this->guessContactFromBio($bio);
        if ($bioContact !== '') {
            return $bioContact;
        }
        return $authorUsername !== '' ? '@' . $authorUsername : '';
    }

    /** 联系方式证据校验：去掉 @ 后必须作为子串出现在对应来源文本（@用户名/t.me 链接/手机号均满足；幻觉值不满足） */
    private function contactEvidencedIn(string $contact, string $text): bool
    {
        $handle = ltrim(trim($contact), '@');
        if ($handle === '' || mb_strlen($handle, 'UTF-8') < 5) {
            return false;
        }
        return mb_stripos($text, $handle, 0, 'UTF-8') !== false;
    }

    /** 原文联系方式扫描：@用户名 与 t.me 链接，取最后出现的（广告落款惯例）；无则空串 */
    private function guessContactFromText(string $text): string
    {
        $handles = [];
        if (preg_match_all('/(?<![A-Za-z0-9_@])@([A-Za-z0-9_]{5,32})/', $text, $m)) {
            $handles = $m[1];
        }
        if (preg_match_all('/t\.me\/([A-Za-z0-9_]{5,32})/i', $text, $m)) {
            $handles = array_merge($handles, $m[1]);
        }
        $last = end($handles);
        return $last !== false ? '@' . $last : '';
    }

    /**
     * bio 联系方式扫描：优先取"联系/客服/私聊"等引导词紧邻（前 12 字节≈4 汉字）的账号（首个命中），
     * 如"客服:@YunDu_WR 频道 @yunduguanfan258"取客服号而非频道；无引导词时取最后一个账号；无则空串。
     */
    private function guessContactFromBio(string $bio): string
    {
        if (!preg_match_all('/(?<![A-Za-z0-9_@])@([A-Za-z0-9_]{5,32})/', $bio, $m, PREG_OFFSET_CAPTURE) || !$m[1]) {
            return '';
        }
        $keywordHit = '';
        $last = '';
        foreach ($m[1] as $pair) {
            $handle = (string)$pair[0];
            $last = $handle;
            $prefix = mb_strcut($bio, max(0, (int)$pair[1] - 12), 12, 'UTF-8');
            if ($keywordHit === '' && preg_match('/联系|客服|私聊|咨询|报价|合作|管理|联系我/u', $prefix)) {
                $keywordHit = $handle;
            }
        }
        return '@' . ($keywordHit !== '' ? $keywordHit : $last);
    }

    /** @return array{display_name:string,bio:string} 作者档案快照（显示名+bio），供 AI 上下文与联系方式裁定 */
    private function authorProfile(int $authorTgId): array
    {
        if ($authorTgId <= 0) {
            return ['display_name' => '', 'bio' => ''];
        }
        try {
            $profile = $this->binding->readByTelegramId($authorTgId);
        } catch (\Throwable $ignored) {
            $profile = [];
        }
        return ['display_name' => trim((string)($profile['display_name'] ?? '')),
            'bio' => trim((string)($profile['bio'] ?? ''))];
    }

    /** @return string 作者档案上下文（显示名+bio，供 L1/L2 作证据），空档案返回空串 */
    private function profileContext(array $profile): string
    {
        if ($profile['display_name'] === '' && $profile['bio'] === '') {
            return '';
        }
        return 'Author: ' . $profile['display_name'] . "\nBio: " . $profile['bio'] . "\n\n";
    }

    /**
     * AI 异步补全快速发布：attrs.ai_pending 标记的 listing 用 extractNormalized 精细抽取，
     * 覆盖 L0 fallback 字段（title 优化/价格/二次/号码类型/更精确的服务与国家），完成后清标记。
     * AI 不可用/预算尽保留标记等下次重试；contact 与用户绑定字段不动。
     */
    public function enrichListing(int $listingId): array
    {
        $this->clearStates();
        $row = $this->listing->readById($listingId);
        if (!$row || (int)$row['status'] !== 1) {
            return ['status' => 'skipped', 'id' => $listingId];
        }
        $attrs = unserialize((string)($row['attrs'] ?? ''), ['allowed_classes' => false]);
        if (!is_array($attrs) || empty($attrs['ai_pending'])) {
            return ['status' => 'skipped', 'id' => $listingId];
        }
        $text = (string)$row['description'];
        try {
            $e = $this->extractNormalized($text, ['consumer' => 'uub_sms_bazaar', 'ref' => 'enrich:' . $listingId,
                'attempts' => 1, 'timeout' => 20, 'max_tokens' => 1000]);
        } catch (AiHubException $error) {
            if (in_array($error->getCode(), [AiHubException::CODE_BUDGET, AiHubException::CODE_CONFIG], true)) {
                return ['status' => 'retry', 'id' => $listingId];
            }
            throw $error;
        }
        /* AI 结果覆盖 fallback：更精确的国家/服务、结构化价格与属性、优化标题 */
        $update = [
            'country_iso2' => $e['country'] !== '' ? $e['country'] : (string)$row['country_iso2'],
            'canonical_service' => $e['service'] !== '' ? $e['service'] : (string)$row['canonical_service'],
            'price_min' => $e['price_min'],
            'price_max' => $e['price_max'],
            'currency' => $e['currency'],
            'support_second' => $e['support_second'],
            'number_type' => $e['number_type'],
            'updated_at' => time(),
        ];
        if (trim((string)$e['title']) !== '' && mb_strlen((string)$e['title'], 'UTF-8') <= 200) {
            $update['title'] = (string)$e['title'];
        }
        if (!empty($e['attrs']['countries'])) {
            $attrs['countries'] = $e['attrs']['countries'];
        }
        unset($attrs['ai_pending']);
        $update['attrs'] = $attrs ? serialize($attrs) : '';
        $this->listing->updateByOwner($listingId, (int)$row['user_id'], $update);
        /* AI 补出的新标签 */
        $existing = [];
        foreach ($this->tags->findByListingIds([$listingId]) as $t) {
            $existing[] = (string)$t['canonical'];
        }
        foreach ($this->match->tagsForText((string)($update['title'] ?? $row['title']) . ' ' . $text, $update['canonical_service']) as $tag) {
            if (!in_array($tag, $existing, true)) {
                $this->tags->insert(['listing_id' => $listingId, 'canonical' => $tag, 'tag_type' => 0, 'status' => 0]);
            }
        }
        return ['status' => 'enriched', 'id' => $listingId];
    }

    /** @return AiHubService|null hub 未启用/不可解析时返回 null（业务降级） */
    private function resolveHub(): ?AiHubService
    {
        if (!class_exists(\Plugins\uuub_ai_hub\Services\AiHubService::class)) {
            return null;
        }
        try {
            return $this->container->get(\Plugins\uuub_ai_hub\Services\AiHubService::class);
        } catch (\Throwable $ignored) {
            return null;
        }
    }
}

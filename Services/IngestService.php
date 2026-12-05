<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Framework\Exception\BusinessException;
use Plugins\uub_sms_bazaar\Support\ContentFingerprint;

/**
 * 采集业务：群命令 /post 落库（防刷第一层）+ 管理员转化上架。
 * Phase 1 人工降级模式：ingest 落 pending，由后台队列人工转化；Phase 2 接 AI 流水线后自动抽取。
 * /match 触发时自动把求购挂为开放需求（v2 流程 B：匹配 + 挂需求一步完成）。
 */
final class IngestService
{
    use StatefulTrait;

    public const SOURCE_GROUP_REPLY = 0;
    public const SOURCE_GROUP_COMMAND = 1;
    public const SOURCE_PRIVATE_TEXT = 2;

    public const STATUS_PENDING = 0;
    public const STATUS_REVIEW = 3;
    public const STATUS_NO_CONTACT = 4;
    public const STATUS_PUBLISHED = 2;
    public const STATUS_REJECTED = 5;

    /** @var SmsRawIngestService */
    private $ingest;

    /** @var SmsListingService */
    private $listing;

    /** @var SmsDemandService */
    private $demand;

    /** @var MatchService */
    private $match;

    /** @var SmsBazaarSettingsService */
    private $settings;

    /** @var TelegramBotService */
    private $bot;

    /** @var EntityAliasService */
    private $alias;

    /** @var SmsListingTagService */
    private $tags;

    /** @var NotifyService */
    private $notify;

    /** @var SmsTgBindingService */
    private $binding;

    /** @var Container */
    private $container;

    public function __construct(Container $container)
    {
        $this->container = $container;
        $this->ingest = $container->get(SmsRawIngestService::class);
        $this->listing = $container->get(SmsListingService::class);
        $this->demand = $container->get(SmsDemandService::class);
        $this->match = $container->get(MatchService::class);
        $this->settings = $container->get(SmsBazaarSettingsService::class);
        $this->bot = $container->get(TelegramBotService::class);
        $this->alias = $container->get(EntityAliasService::class);
        $this->tags = $container->get(SmsListingTagService::class);
        $this->notify = $container->get(NotifyService::class);
        $this->binding = $container->get(SmsTgBindingService::class);
    }

    /**
     * /post 命令落库。返回新 ingest ID。
     *
     * @param array $message Telegram message 对象
     * @param bool $isReply 是否回复他人消息采集
     * @param string $content 采集正文（调用方已解析：回复取被回复文本，无回复取命令后参数，私聊为消息全文）
     * @param int|null $sourceType 来源类型；null 时按是否回复自动推断
     * @param array|null $authorOverride 从 Telegram 转发来源取得的原作者；不改变触发用户归属
     */
    public function ingestFromCommand(array $message, bool $isReply, string $content, ?int $sourceType = null,
        ?array $authorOverride = null): int
    {
        $this->clearStates();
        $source = $isReply ? $message['reply_to_message'] : $message;
        $text = trim($content);
        if ($text === '') {
            throw new BusinessException('uub_sms_post_empty', 7);
        }
        if (mb_strlen($text, 'UTF-8') > 4000) {
            $text = mb_substr($text, 0, 4000, 'UTF-8');
        }
        $author = $authorOverride ?? ($isReply ? ($source['from'] ?? []) : ($message['from'] ?? []));
        $authorTgId = (int)($author['id'] ?? 0);
        /* 匿名管理员/频道帖 from 为群本身（id 与 chat 相同或 is_bot）→ 无法归属，仍落库转人审 */
        $triggerId = (int)($message['from']['id'] ?? 0);
        $now = time();
        /* 限频：同作者 1 小时内采集条数（含失败）达上限拒绝 */
        $limit = (int)($this->settings->configuration()['publish_hourly_limit'] ?? 10);
        if ($limit > 0 && $authorTgId > 0
            && count($this->ingest->findByAuthorSince($authorTgId, $now - 3600, $limit)) >= $limit) {
            throw new BusinessException('uub_sms_rate_limited', 7);
        }
        /* 指纹一次计算，去重与落库共用（同一条广告经回复/命令/私聊采集口径一致） */
        $fingerprint = ContentFingerprint::simhash($text);
        $md5 = ContentFingerprint::exact($text);
        /* 内容去重：同作者 24h 内精确相同或 simhash 海明≤3 拒绝（与 /match 挂需求、miniapp 发布同口径；
           含已拒绝/已发布记录，重发旧内容同样拒）；匿名作者（tg_id=0）无法归属跳过 */
        if ($authorTgId > 0) {
            foreach ($this->ingest->findByAuthorSince($authorTgId, $now - 86400) as $recent) {
                if ((string)$recent['md5'] === $md5
                    || ((string)$recent['fingerprint'] !== ''
                        && ContentFingerprint::hamming((string)$recent['fingerprint'], $fingerprint) <= 3)) {
                    throw new BusinessException('uub_sms_post_duplicate', 7);
                }
            }
        }
        try {
            $ingestId = $this->ingest->insert([
                'source_type' => $sourceType ?? ($isReply ? self::SOURCE_GROUP_REPLY : self::SOURCE_GROUP_COMMAND),
                'chat_id' => (int)($message['chat']['id'] ?? 0),
                'message_id' => (int)($message['message_id'] ?? 0),
                'reply_to_message_id' => $isReply ? (int)($source['message_id'] ?? 0) : 0,
                'original_author_tg_id' => $authorTgId,
                'original_author_username' => mb_substr((string)($author['username'] ?? ''), 0, 64, 'UTF-8'),
                'trigger_user_tg_id' => $triggerId,
                'raw_text' => $text,
                'fingerprint' => $fingerprint,
                'md5' => $md5,
                'status' => self::STATUS_PENDING,
                'created_at' => $now,
            ]);
        } catch (\Throwable $error) {
            /* 仅唯一键冲突(23000/1062)视为重复收录；其余错误（如列类型越界）必须上抛，
               避免误报"已收录过"掩盖真实故障（chat_id 曾误用 UNSIGNED 导致负数群 ID 插入失败） */
            $code = $error instanceof \PDOException ? $error->getCode() : 0;
            $isDuplicate = $error instanceof BusinessException
                || ($error instanceof \PDOException && (string)$code === '23000')
                || strpos($error->getMessage(), '1062') !== false;
            if (!$isDuplicate) {
                throw $error;
            }
            throw new BusinessException('uub_sms_post_duplicate', 7);
        }
        /* 异步 AI 流水线（Phase 2）：调度器不可用或派发失败时静默留在人工队列 */
        $this->dispatchPipeline($ingestId);
        /* 作者档案快照（显示名/bio，7 天 TTL），供详情参考块与 AI 解析上下文 */
        $this->rememberProfile($authorTgId);
        return $ingestId;
    }

    /**
     * 首见作者档案快照：绑定表 7 天内已拉取则跳过；getChat 失败静默（bio 留空，
     * 认领时作者必然与 bot 有私聊会再刷新）。仅对 bot"见过"的作者可拉到。
     */
    private function rememberProfile(int $authorTgId): void
    {
        if ($authorTgId <= 0) {
            return;
        }
        try {
            $row = $this->binding->readByTelegramId($authorTgId);
            if ((int)($row['profile_updated_at'] ?? 0) > time() - 604800) {
                return;
            }
        } catch (\Throwable $ignored) {
        }
        try {
            $profile = $this->bot->userProfile($authorTgId);
            if ($profile !== []) {
                $this->binding->saveProfile($authorTgId,
                    trim((string)$profile['first_name'] . ' ' . (string)$profile['last_name']),
                    (string)$profile['bio']);
            }
        } catch (\Throwable $ignored) {
        }
    }

    /** 派发一次性流水线任务；调度器未启用/异常时静默降级为人工处理（导入/命令共用） */
    public function dispatchPipeline(int $ingestId): void
    {
        try {
            if (!$this->container->has(\Framework\Scheduler\Interfaces\TaskQueueInterface::class)) {
                $this->container->makeTransient(\App\Providers\SchedulerServiceProvider::class)->register($this->container);
            }
            $scheduler = $this->container->get(\Framework\Scheduler\TaskManage::class);
            if (!$scheduler->isV2DualWriteActive()) {
                return;
            }
            $payload = ['className' => \Plugins\uub_sms_bazaar\Jobs\IngestPipelineJob::class,
                'methodName' => 'handle', 'args' => ['ingestId' => $ingestId],
                'dedupeKey' => 'sms:ingest:' . $ingestId, 'scheduledAt' => time(),
                'timeout' => 120, 'maxRetries' => 5, 'retryDelay' => 120, 'priority' => 6];
            $this->container->get(\Framework\Database\Interfaces\DatabaseInterface::class)
                ->transaction(function () use ($scheduler, $payload): array {
                    return $scheduler->createTaskInTransaction($payload);
                }, 1, '');
        } catch (\Throwable $ignored) {
            /* 派发失败不影响采集主流程，记录留在 pending 由人工队列接管 */
        }
    }

    /**
     * 管理员把 pending 转化为货源（Phase 1 人工降级路径；归属原作者 TG 身份，待其认领）。
     *
     * @return int 新 listing ID
     */
    public function convertToListing(int $ingestId, array $fields): int
    {
        $this->clearStates();
        $row = $this->ingest->readById($ingestId);
        if (!$row || !in_array((int)$row['status'], [self::STATUS_PENDING, self::STATUS_REVIEW, self::STATUS_NO_CONTACT], true)) {
            throw new BusinessException('uub_sms_ingest_not_pending', 7);
        }
        $config = $this->settings->configuration();
        $title = trim((string)($fields['title'] ?? ''));
        $contact = trim((string)($fields['contact'] ?? ''));
        if ($title === '' || mb_strlen($title, 'UTF-8') > 200 || $contact === '' || mb_strlen($contact, 'UTF-8') > 255) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        /* 国家/服务均支持中文与别名输入（美国→US、TG/飞机→telegram）；多国家 → GL + attrs.countries */
        $countries = $this->alias->resolveCountries((string)($fields['country'] ?? ''));
        $country = count($countries) > 1 ? 'GL' : ($countries[0] ?? '');
        $service = $this->alias->resolveService((string)($fields['service'] ?? ''));
        $attrs = count($countries) > 1 ? ['countries' => $countries] : [];
        /* 附加服务标签（逗号分隔多值，写入 sms_listing_tag 供类目/平台召回） */
        $tagCodes = [];
        foreach (preg_split('/[,，、\/\n]+/u', (string)($fields['tags'] ?? '')) ?: [] as $tag) {
            $tag = trim($tag);
            if ($tag === '') {
                continue;
            }
            try {
                $resolved = $this->alias->resolveService($tag);
            } catch (\Framework\Exception\BusinessException $ignored) {
                throw new BusinessException('uub_sms_param_invalid', 7);
            }
            if ($resolved !== '' && !in_array($resolved, $tagCodes, true)) {
                $tagCodes[] = $resolved;
            }
        }
        $tagCodes = array_values(array_diff($tagCodes, [$service]));
        if (!in_array((int)($fields['trade_type'] ?? 0), [0, 1, 2, 3, 4], true)) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        $priceMin = (float)($fields['price_min'] ?? 0);
        $priceMax = (float)($fields['price_max'] ?? 0);
        if ($priceMin < 0 || $priceMax < 0 || $priceMin > 999999.9999 || $priceMax > 999999.9999 || ($priceMax > 0 && $priceMax < $priceMin)) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        $now = time();
        $description = trim((string)($fields['description'] ?? ''));
        if ($description === '') {
            $description = (string)$row['raw_text'];    /* 描述缺省用广告原文（与流水线/求购路径同口径） */
        }
        $listingId = $this->listing->insert([
            'user_id' => 0,
            'author_tg_id' => (int)$row['original_author_tg_id'],
            'role_tag' => 1,
            'trade_type' => (int)($fields['trade_type'] ?? 0),
            'country_iso2' => $country,
            'canonical_service' => $service,
            'title' => $title,
            'description' => mb_substr($description, 0, 500, 'UTF-8'),
            'attrs' => $attrs ? serialize($attrs) : '',
            'price_min' => $priceMin,
            'price_max' => $priceMax,
            'currency' => 'USD',
            'stock_status' => 1,
            'support_second' => 2,
            'number_type' => 0,
            'contact' => $contact,
            'contact_key' => md5(ContentFingerprint::normalizeContact($contact)),
            'fingerprint' => (string)$row['fingerprint'],
            'source_ingest_id' => $ingestId,
            'source_type' => (int)$row['source_type'],
            'refresh_at' => $now,
            'status' => 1,
            'expire_at' => $now + (int)$config['expire_hours'] * 3600,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->ingest->updateStatus($ingestId, self::STATUS_PUBLISHED, 'converted#' . $listingId);
        /* 管理员手填标签 + 文本自动打标 */
        $autoTags = $this->match->tagsForText($title . ' ' . $contact, $service);
        foreach (array_values(array_unique(array_merge($tagCodes, $autoTags))) as $tagCode) {
            $this->tags->insert(['listing_id' => $listingId, 'canonical' => $tagCode, 'tag_type' => 0, 'status' => 0]);
        }
        /* 频道同步 + 反匹配通知（均失败静默，见 NotifyService） */
        $this->notify->rematchNotify($this->listing->readById($listingId));
        $this->notify->announceListing($this->listing->readById($listingId));
        /* 回执归一：群内回贴 + 私聊作者（偏好开关控制，触发者不收私聊） */
        $replyTo = (int)$row['reply_to_message_id'] > 0 ? (int)$row['reply_to_message_id'] : (int)$row['message_id'];
        $this->notify->publishNotice($this->listing->readById($listingId), (int)$row['chat_id'], $replyTo,
            (int)$row['original_author_tg_id'], false);
        return $listingId;
    }

    public function reject(int $ingestId, string $note): void
    {
        $this->clearStates();
        $row = $this->ingest->readById($ingestId);
        if (!$row) {
            throw new BusinessException('uub_sms_ingest_not_pending', 7);
        }
        $this->ingest->updateStatus($ingestId, self::STATUS_REJECTED, $note);
    }

    /**
     * 管理员把 pending 转化为求购（与 convertToListing 平行的人工降级路径）。
     * 求购无标题/标签/价格区间：描述留空自动用广告原文（群内回贴与频道摘要都用它），
     * 最高价作为预算上限；多国家按流水线约定归 GL（demand 表无 attrs，明细不落库）。
     *
     * @return int 新 demand ID
     */
    public function convertToDemand(int $ingestId, array $fields): int
    {
        $this->clearStates();
        $row = $this->ingest->readById($ingestId);
        if (!$row || !in_array((int)$row['status'], [self::STATUS_PENDING, self::STATUS_REVIEW, self::STATUS_NO_CONTACT], true)) {
            throw new BusinessException('uub_sms_ingest_not_pending', 7);
        }
        $config = $this->settings->configuration();
        $contact = trim((string)($fields['contact'] ?? ''));
        if ($contact === '' || mb_strlen($contact, 'UTF-8') > 255) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        if (!in_array((int)($fields['trade_type'] ?? 0), [0, 1, 2, 3, 4], true)) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        /* 国家/服务输入同货源口径（美国→US、TG/飞机→telegram）；多国家 → GL */
        $countries = $this->alias->resolveCountries((string)($fields['country'] ?? ''));
        $country = count($countries) > 1 ? 'GL' : ($countries[0] ?? '');
        $service = $this->alias->resolveService((string)($fields['service'] ?? ''));
        $budgetMax = (float)($fields['price_max'] ?? 0);
        if ($budgetMax < 0 || $budgetMax > 999999.9999) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        $description = trim((string)($fields['description'] ?? ''));
        if ($description === '') {
            $description = (string)$row['raw_text'];
        }
        $now = time();
        $demandId = $this->demand->insert([
            'user_id' => 0,
            'author_tg_id' => (int)$row['original_author_tg_id'],
            'trade_type' => (int)($fields['trade_type'] ?? 0),
            'country_iso2' => $country,
            'canonical_service' => $service,
            'budget_max' => $budgetMax,
            'currency' => 'USD',
            'need_second' => 2,
            'quantity' => 0,
            'description' => mb_substr($description, 0, 500, 'UTF-8'),
            'contact' => $contact,
            'contact_key' => md5(ContentFingerprint::normalizeContact($contact)),
            'fingerprint' => (string)$row['fingerprint'],
            'source_ingest_id' => $ingestId,
            'source_type' => (int)$row['source_type'],
            'status' => 1,
            'expire_at' => $now + (int)$config['expire_hours'] * 3600,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->ingest->updateStatus($ingestId, self::STATUS_PUBLISHED, 'demand#' . $demandId);
        /* 频道同步 + 群内回贴 + 撮合回贴（口径同流水线 demand 分支，均失败静默） */
        $demandRow = $this->demand->readById($demandId);
        $this->notify->announceDemand($demandRow);
        $replyTo = (int)$row['reply_to_message_id'] > 0 ? (int)$row['reply_to_message_id'] : (int)$row['message_id'];
        $this->notify->publishNotice($demandRow, (int)$row['chat_id'], $replyTo,
            (int)$row['original_author_tg_id'], true);
        /* AI 归一字段参与撮合（后台 ai_match_seed 开关）：人工转化的记录从 ai_extract 取国家/服务 */
        $seed = [];
        if (!empty($config['ai_match_seed'])) {
            $aiExtract = json_decode((string)($row['ai_extract'] ?? ''), true);
            if (is_array($aiExtract)) {
                $seed = [
                    'countries' => array_values((array)($aiExtract['countries'] ?? [])),
                    'platforms' => (string)($aiExtract['service'] ?? '') !== '' ? [(string)$aiExtract['service']] : [],
                ];
            }
        }
        $this->notify->matchNotice((int)$row['chat_id'], $replyTo, true,
            $this->match->match((string)$row['raw_text'], (int)($config['match_top'] ?? 3),
                (int)$row['original_author_tg_id'], $seed));
        return $demandId;
    }

    /**
     * 管理员粘贴导入（v3 流程 D）：文本块逐条落库为管理员导入来源，
     * 无 TG 作者（author_tg_id=0），AI 流水线异步抽取；抽不到联系方式时转人审补录。
     *
     * @param string[] $blocks
     * @return int 成功入库的条数
     */
    public function importPaste(array $blocks): int
    {
        $this->clearStates();
        $now = time();
        $imported = 0;
        foreach ($blocks as $text) {
            $text = trim((string)$text);
            if ($text === '' || mb_strlen($text, 'UTF-8') > 4000) {
                continue;
            }
            try {
                $this->ingest->insert([
                    'source_type' => 3,
                    'chat_id' => 0,
                    'message_id' => (int)round(microtime(true) * 1000) + $imported,
                    'reply_to_message_id' => 0,
                    'original_author_tg_id' => 0,
                    'original_author_username' => '',
                    'trigger_user_tg_id' => 0,
                    'raw_text' => $text,
                    'fingerprint' => ContentFingerprint::simhash($text),
                    'md5' => ContentFingerprint::exact($text),
                    'status' => self::STATUS_PENDING,
                    'created_at' => $now,
                ]);
                $imported++;
            } catch (\Throwable $ignored) {
                /* 单条失败（精确重复等）跳过继续 */
                continue;
            }
        }
        return $imported;
    }

    /**
     * /match 触发时把求购自动挂为开放需求。
     * 求购文本由调用方解析传入（回复时为被回复文本，无回复时为命令后参数，不含命令词与 @bot 消歧后缀）；
     * 求购者是原消息作者（非 /match 触发者）。
     * 可达性约束：原作者无 username 时不收录（无法被联系），返回 ['created' => false]。
     * 24h 内同作者近似重复（simhash 海明≤3）不重复挂出。
     *
     * @param array $message Telegram message 对象
     * @param string $text 求购内容
     * @return array ['created' => bool, 'id' => int]
     */
    public function registerDemandFromMatch(array $message, string $text): array
    {
        $this->clearStates();
        $source = isset($message['reply_to_message']) && is_array($message['reply_to_message'])
            ? $message['reply_to_message'] : $message;
        if ($text === '') {
            return ['created' => false, 'id' => 0];
        }
        $author = $source['from'] ?? [];
        $authorTgId = (int)($author['id'] ?? 0);
        $username = (string)($author['username'] ?? '');
        if ($authorTgId <= 0 || $username === '') {
            return ['created' => false, 'id' => 0];
        }
        $this->rememberProfile($authorTgId);
        $entities = $this->match->extractEntities($text);
        /* 品类：命中平台的取其父类目映射；否则默认接码 */
        $tradeType = 0;
        if ($entities['platforms']) {
            $parents = $this->alias->parentsOfPlatforms($entities['platforms'][0]);
            if (in_array('account', $parents, true)) {
                $tradeType = 1;
            }
        }
        $fingerprint = ContentFingerprint::simhash($text);
        $now = time();
        /* 近似去重：同作者 24h 内已挂过相似需求则跳过 */
        foreach ($this->demand->findByUserTgSince($authorTgId, $now - 86400) as $recent) {
            if ((string)$recent['fingerprint'] !== ''
                && ContentFingerprint::hamming((string)$recent['fingerprint'], $fingerprint) <= 3) {
                return ['created' => false, 'id' => (int)$recent['id']];
            }
        }
        $config = $this->settings->configuration();
        $demandId = $this->demand->insert([
            'user_id' => 0,
            'author_tg_id' => $authorTgId,
            'trade_type' => $tradeType,
            'country_iso2' => $entities['countries'][0] ?? '',
            'canonical_service' => $entities['platforms'][0] ?? '',
            'budget_max' => 0,
            'currency' => 'USD',
            'need_second' => 2,
            'quantity' => 0,
            'description' => mb_substr($text, 0, 500, 'UTF-8'),
            'contact' => '@' . $username,
            'contact_key' => md5(ContentFingerprint::normalizeContact('@' . $username)),
            'fingerprint' => $fingerprint,
            'source_ingest_id' => 0,
            'source_type' => self::SOURCE_GROUP_COMMAND,
            'status' => 1,
            'expire_at' => $now + (int)$config['expire_hours'] * 3600,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        /* 频道同步：/match 挂出的开放需求同样进频道曝光 */
        $this->notify->announceDemand($this->demand->readById($demandId));
        return ['created' => true, 'id' => $demandId];
    }
}

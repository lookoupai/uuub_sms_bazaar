<?php
declare(strict_types=1);

!defined('DEBUG') and exit('Forbidden');

use Framework\Utils\{DirectoryHelper, FileHelper};

// 供需撮合业务插件：建齐 10 张表（docs/方案v3.md §八）+ 种子别名 + 默认配置
$db = $this->container->get(\Framework\Database\Interfaces\DatabaseInterface::class);
set_time_limit(0);

// 货源主表：唯一 text 给 attrs（品类扩展属性序列化）；原文经 source_ingest_id 回溯 sms_raw_ingest
if (!$db->findTable('sms_listing')) {
    $sql = "CREATE TABLE `{$db->prefix}sms_listing` (
        `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, -- 主键ID
        `user_id` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 发布者站内用户ID(未认领为0)
        `author_tg_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0, -- 作者Telegram用户ID(群采集来源，站内发布为0)
        `role_tag` tinyint(1) NOT NULL DEFAULT 0, -- 角色标签(0:中间商 1:上游)
        `trade_type` tinyint(1) NOT NULL DEFAULT 0, -- 品类(0:接码sms 1:账号account 2:综合mixed 3:其他other)
        `country_iso2` char(2) NOT NULL DEFAULT '', -- 国家ISO2代码，全球通配GL
        `canonical_service` varchar(64) NOT NULL DEFAULT '', -- 主服务canonical码
        `title` varchar(200) NOT NULL DEFAULT '', -- 信息流展示标题
        `description` varchar(500) NOT NULL DEFAULT '', -- 补充说明
        `attrs` text, -- 品类扩展属性(序列化：账号年龄/好友数/认证状态/数量等)
        `price_min` decimal(10,4) UNSIGNED NOT NULL DEFAULT 0.0000, -- 最低价，0表示未填
        `price_max` decimal(10,4) UNSIGNED NOT NULL DEFAULT 0.0000, -- 最高价，0表示未填
        `currency` char(3) NOT NULL DEFAULT 'USD', -- 币种ISO4217
        `stock_status` tinyint(1) NOT NULL DEFAULT 1, -- 库存状态(0:无货 1:有货 2:少量 3:询价)
        `support_second` tinyint(1) NOT NULL DEFAULT 2, -- 支持二次接码(0:否 1:是 2:未说明)
        `number_type` tinyint(1) NOT NULL DEFAULT 0, -- 号码类型(0:未知 1:实体卡 2:voip 3:混合)
        `contact` varchar(255) NOT NULL DEFAULT '', -- 展示用联系方式原文
        `contact_key` char(32) NOT NULL DEFAULT '', -- 联系方式归一键md5(判等与通知抑制，不用于展示)
        `fingerprint` char(16) NOT NULL DEFAULT '', -- 正文simhash64十六进制指纹(近似去重)
        `source_ingest_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0, -- 采集溯源ID(sms_raw_ingest)
        `source_type` tinyint(1) NOT NULL DEFAULT 4, -- 来源(0:群回复 1:群命令 2:miniapp 3:管理员导入 4:站内)
        `is_pinned` tinyint(1) NOT NULL DEFAULT 0, -- 置顶等级(0:正常 1:置顶)
        `pin_expire_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 置顶过期时间戳
        `refresh_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 最后刷新时间(刷新有冷却)
        `status` tinyint(1) NOT NULL DEFAULT 1, -- 状态(0:下架 1:正常 2:待审核 3:拒绝)
        `view_count` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 浏览次数
        `expire_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 过期时间戳(默认72h，过期降权/过滤)
        `created_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 创建时间
        `updated_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 更新时间
        PRIMARY KEY (`id`),
        KEY `idx_sml_status_pinned_refresh` (`status`, `is_pinned`, `refresh_at`),
        KEY `idx_sml_trade_country_service` (`trade_type`, `country_iso2`, `canonical_service`, `status`),
        KEY `idx_sml_user` (`user_id`, `status`, `created_at`),
        KEY `idx_sml_tg` (`author_tg_id`, `status`, `created_at`),
        KEY `idx_sml_contact` (`contact_key`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    $db->exec($sql);
}

// 需求表：求方视角，撮合引擎输入之一
if (!$db->findTable('sms_demand')) {
    $sql = "CREATE TABLE `{$db->prefix}sms_demand` (
        `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, -- 主键ID
        `user_id` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 发布者站内用户ID(未认领为0)
        `author_tg_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0, -- 作者Telegram用户ID
        `trade_type` tinyint(1) NOT NULL DEFAULT 0, -- 品类(0:接码sms 1:账号account 2:综合mixed 3:其他other)
        `country_iso2` char(2) NOT NULL DEFAULT '', -- 国家ISO2代码，空表示不限(仅按服务匹配)
        `canonical_service` varchar(64) NOT NULL DEFAULT '', -- 服务canonical码
        `budget_max` decimal(10,4) UNSIGNED NOT NULL DEFAULT 0.0000, -- 预算上限，0表示未填
        `currency` char(3) NOT NULL DEFAULT 'USD', -- 币种ISO4217
        `need_second` tinyint(1) NOT NULL DEFAULT 2, -- 需要二次接码(0:否 1:是 2:不限)
        `quantity` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 大概数量，0表示未填
        `description` varchar(500) NOT NULL DEFAULT '', -- 补充说明
        `contact` varchar(255) NOT NULL DEFAULT '', -- 展示用联系方式原文
        `contact_key` char(32) NOT NULL DEFAULT '', -- 联系方式归一键md5
        `fingerprint` char(16) NOT NULL DEFAULT '', -- 正文simhash64指纹
        `source_ingest_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0, -- 采集溯源ID
        `source_type` tinyint(1) NOT NULL DEFAULT 4, -- 来源(0:群回复 1:群命令 2:miniapp 3:管理员导入 4:站内)
        `status` tinyint(1) NOT NULL DEFAULT 1, -- 状态(0:关闭 1:开放 2:已对接)
        `expire_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 过期时间戳
        `created_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 创建时间
        `updated_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 更新时间
        PRIMARY KEY (`id`),
        KEY `idx_smd_status_trade` (`status`, `trade_type`, `country_iso2`, `canonical_service`),
        KEY `idx_smd_user` (`user_id`, `status`, `created_at`),
        KEY `idx_smd_tg` (`author_tg_id`, `status`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    $db->exec($sql);
}

// 货源多服务标签表：mixed 综合广告与类目检索的召回键(两段式查询替代 JOIN)
if (!$db->findTable('sms_listing_tag')) {
    $sql = "CREATE TABLE `{$db->prefix}sms_listing_tag` (
        `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT, -- 主键ID
        `listing_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0, -- 货源ID
        `canonical` varchar(64) NOT NULL DEFAULT '', -- 服务/类目canonical码
        `tag_type` tinyint(1) NOT NULL DEFAULT 0, -- 标签类型(0:类目 1:平台)
        `status` tinyint(1) NOT NULL DEFAULT 0, -- 状态(0:正常 1:停用)
        PRIMARY KEY (`id`),
        KEY `idx_smt_canonical` (`canonical`, `status`, `listing_id`),
        KEY `idx_smt_listing` (`listing_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    $db->exec($sql);
}

// 原始采集表：群命令/粘贴导入的第一落点，AI 流水线异步消费；唯一 text 给 raw_text
if (!$db->findTable('sms_raw_ingest')) {
    $sql = "CREATE TABLE `{$db->prefix}sms_raw_ingest` (
        `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, -- 主键ID
        `source_type` tinyint(1) NOT NULL DEFAULT 0, -- 来源(0:群回复 1:群命令 2:miniapp 3:管理员导入)
        `chat_id` bigint(20) NOT NULL DEFAULT 0, -- Telegram chat ID(群聊为负数，禁止 UNSIGNED)
        `message_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0, -- Telegram 消息ID
        `reply_to_message_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0, -- 被回复消息ID
        `original_author_tg_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0, -- 原消息作者TG用户ID(匿名管理员/频道帖为0走人审)
        `original_author_username` varchar(64) NOT NULL DEFAULT '', -- 原作者username快照(username会变更)
        `trigger_user_tg_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0, -- 触发命令的人TG用户ID
        `raw_text` text, -- 原文全文
        `fingerprint` char(16) NOT NULL DEFAULT '', -- 正文simhash64指纹
        `md5` char(32) NOT NULL DEFAULT '', -- 原文精确md5(精确去重)
        `status` tinyint(1) NOT NULL DEFAULT 0, -- 状态(0:待处理 1:抽取成功 2:已发布 3:需人审 4:无联系方式 5:已拒绝)
        `error_note` varchar(255) NOT NULL DEFAULT '', -- 失败/人审原因摘要
        `ai_extract` text, -- AI 预填数据JSON(意图/标题/国家/服务/联系方式等，人审转化表单自动预填)
        `created_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 创建时间
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_sri_chat_message` (`chat_id`, `message_id`),
        KEY `idx_sri_status_created` (`status`, `created_at`),
        KEY `idx_sri_author` (`original_author_tg_id`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    $db->exec($sql);
}

// 实体别名表：两级服务树(类目→平台) + 国家归一；管理员维护，canonical 优先于模型自由发挥
if (!$db->findTable('sms_entity_alias')) {
    $sql = "CREATE TABLE `{$db->prefix}sms_entity_alias` (
        `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT, -- 主键ID
        `entity_type` tinyint(1) NOT NULL DEFAULT 0, -- 实体类型(0:类目category 1:平台platform 2:国家country 3:其他)
        `canonical` varchar(64) NOT NULL DEFAULT '', -- 标准码
        `parent` varchar(64) NOT NULL DEFAULT '', -- 父级canonical(platform→所属category)，其余为空
        `alias` varchar(128) NOT NULL DEFAULT '', -- 别名原文
        `locale` varchar(8) NOT NULL DEFAULT '', -- 语言区域，空表示各语言通用
        `weight` tinyint(3) UNSIGNED NOT NULL DEFAULT 0, -- 匹配优先级(大者优先)
        `status` tinyint(1) NOT NULL DEFAULT 0, -- 状态(0:正常 1:停用)
        `created_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 创建时间
        `updated_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 更新时间
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_sea_alias` (`entity_type`, `alias`, `locale`),
        KEY `idx_sea_canonical` (`canonical`, `status`),
        KEY `idx_sea_type` (`entity_type`, `status`, `weight`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    $db->exec($sql);
}

// TG身份绑定表：不建占位用户，telegram_id 为自然维度主键；Mini App initData 验签后绑定并认领历史记录
if (!$db->findTable('sms_tg_binding')) {
    $sql = "CREATE TABLE `{$db->prefix}sms_tg_binding` (
        `telegram_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0, -- Telegram用户ID(自然维度主键)
        `user_id` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 绑定的站内用户ID
        `avatar_url` varchar(255) NOT NULL DEFAULT '', -- Telegram头像代理URL(服务端代理下载)
        `display_name` varchar(128) NOT NULL DEFAULT '', -- 作者显示名快照(from姓名，采集/认领时刷新)
        `bio` varchar(255) NOT NULL DEFAULT '', -- 作者个人简介快照(getChat，7天TTL刷新)
        `profile_updated_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 档案拉取时间(0=未拉取)
        `bound_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 绑定时间
        `last_seen_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 最后活跃时间
        PRIMARY KEY (`telegram_id`),
        KEY `idx_stb_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    $db->exec($sql);
}

// 评价表：互动门槛标记区分已验证合作与未验证评价
if (!$db->findTable('sms_review')) {
    $sql = "CREATE TABLE `{$db->prefix}sms_review` (
        `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, -- 主键ID
        `from_user_id` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 评价人站内用户ID
        `to_user_id` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 被评者站内用户ID(可为0)
        `to_tg_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0, -- 被评者TG身份(可为0，与to_user_id至少其一)
        `listing_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0, -- 关联货源ID，0表示按人评价
        `verified_trade` tinyint(1) NOT NULL DEFAULT 0, -- 合作验证(0:未验证 1:已验证互动)
        `score` tinyint(1) NOT NULL DEFAULT 0, -- 评价(0:好评 1:中评 2:差评)
        `content` varchar(500) NOT NULL DEFAULT '', -- 短评
        `status` tinyint(1) NOT NULL DEFAULT 0, -- 状态(0:正常 1:隐藏)
        `created_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 创建时间
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_srev_once` (`from_user_id`, `to_user_id`, `to_tg_id`, `listing_id`),
        KEY `idx_srev_to_user` (`to_user_id`, `status`, `created_at`),
        KEY `idx_srev_to_tg` (`to_tg_id`, `status`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    $db->exec($sql);
}

// 拉黑表：个人维度过滤，列表与撮合对当前用户隐藏被拉黑者内容
if (!$db->findTable('sms_block')) {
    $sql = "CREATE TABLE `{$db->prefix}sms_block` (
        `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT, -- 主键ID
        `user_id` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 操作者站内用户ID
        `blocked_user_id` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 被拉黑站内用户ID(可为0)
        `blocked_tg_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0, -- 被拉黑TG身份(可为0)
        `reason` varchar(255) NOT NULL DEFAULT '', -- 拉黑原因
        `created_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 创建时间
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_sblk_once` (`user_id`, `blocked_user_id`, `blocked_tg_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    $db->exec($sql);
}

// 通知偏好表：无记录视为全部开启；dedup_window_hours 供通知台账抑制判断
if (!$db->findTable('sms_notify_pref')) {
    $sql = "CREATE TABLE `{$db->prefix}sms_notify_pref` (
        `user_id` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 站内用户ID(主键)
        `notify_review` tinyint(1) NOT NULL DEFAULT 1, -- 收到评价通知(0:关 1:开)
        `notify_demand_match` tinyint(1) NOT NULL DEFAULT 1, -- 需求匹配提醒(0:关 1:开)
        `notify_system` tinyint(1) NOT NULL DEFAULT 1, -- 系统回执通知(0:关 1:开)
        `dedup_window_hours` tinyint(3) UNSIGNED NOT NULL DEFAULT 24, -- 重复内容/同联系方式抑制窗口小时(0:不抑制)
        `updated_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 更新时间
        PRIMARY KEY (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    $db->exec($sql);
}

// 通知台账表：发通知前查窗口内同指纹/同联系方式记录，防轰炸；含每小时兜底上限统计
if (!$db->findTable('sms_notify_ledger')) {
    $sql = "CREATE TABLE `{$db->prefix}sms_notify_ledger` (
        `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, -- 主键ID
        `recipient_user_id` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 收件人站内用户ID(可为0)
        `recipient_tg_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0, -- 收件人TG身份(可为0，与user_id至少其一)
        `event_type` tinyint(1) NOT NULL DEFAULT 0, -- 事件类型(0:评价 1:需求匹配 2:系统回执)
        `fingerprint` char(16) NOT NULL DEFAULT '', -- 内容simhash64指纹
        `contact_key` char(32) NOT NULL DEFAULT '', -- 联系方式归一键md5
        `notified_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 发送时间
        PRIMARY KEY (`id`),
        KEY `idx_snl_user_time` (`recipient_user_id`, `notified_at`),
        KEY `idx_snl_tg_time` (`recipient_tg_id`, `notified_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    $db->exec($sql);
}

// 种子别名：两级服务树（类目→平台）与热门国家，冷启动匹配基线
$now = time();
$seedAliases = [
    // 类目 entity_type=0
    [0, 'sms', '', '接码', '', 10], [0, 'sms', '', '短信验证', '', 5], [0, 'sms', '', 'SMS', '', 5],
    [0, 'account', '', '账号', '', 10], [0, 'account', '', '账户', '', 5], [0, 'account', '', 'account', '', 5],
    [0, 'kyc', '', 'KYC认证', '', 10], [0, 'kyc', '', 'KYC', '', 8], [0, 'kyc', '', '实名认证', '', 5],
    [0, 'domain', '', '域名', '', 10], [0, 'domain', '', '备案域名', '', 5],
    [0, 'payment', '', '代付', '', 10], [0, 'payment', '', '代充值', '', 8], [0, 'payment', '', '支付', '', 5],
    [0, 'realname', '', '代实名', '', 10],
    [0, 'membership', '', '会员', '', 10], [0, 'membership', '', '飞机会员', '', 8],
    [0, 'cloud', '', '云服务', '', 10],
    [0, 'other', '', '其他', '', 1],
    // 平台 entity_type=1（parent 为所属类目）
    [1, 'telegram', 'sms', 'telegram', '', 10], [1, 'telegram', 'sms', 'tg', '', 10], [1, 'telegram', 'sms', '飞机', '', 9],
    [1, 'telegram', 'sms', '电报', '', 9], [1, 'telegram', 'sms', '纸飞机', '', 5],
    [1, 'whatsapp', 'sms', 'whatsapp', '', 10], [1, 'whatsapp', 'sms', 'ws', '', 9], [1, 'whatsapp', 'sms', 'wa', '', 8], [1, 'whatsapp', 'sms', '瓦次普', '', 5],
    [1, 'google', 'sms', 'google', '', 10], [1, 'google', 'sms', '谷歌', '', 9], [1, 'google', 'sms', 'gmail', '', 8],
    [1, 'openai', 'sms', 'openai', '', 10], [1, 'openai', 'sms', 'chatgpt', '', 9], [1, 'openai', 'sms', 'gpt', '', 8],
    [1, 'tiktok', 'sms', 'tiktok', '', 10], [1, 'tiktok', 'sms', '抖音', '', 5],
    [1, 'facebook', 'sms', 'facebook', '', 10], [1, 'facebook', 'sms', 'fb', '', 8], [1, 'facebook', 'sms', '脸书', '', 5],
    [1, 'line', 'sms', 'line', '', 10],
    [1, 'discord', 'sms', 'discord', '', 10],
    [1, 'instagram', 'account', 'instagram', '', 10], [1, 'instagram', 'account', 'ins', '', 8], [1, 'instagram', 'account', 'ig', '', 8],
    [1, 'twitter', 'account', 'twitter', '', 10], [1, 'twitter', 'account', 'x', '', 8], [1, 'twitter', 'account', '推特', '', 5],
    // 国家 entity_type=2（canonical 为 ISO2）
    [2, 'us', '', '美国', 'zh', 10], [2, 'us', '', 'USA', '', 8], [2, 'us', '', 'US', '', 8], [2, 'us', '', '美', 'zh', 5],
    [2, 'gb', '', '英国', 'zh', 10], [2, 'gb', '', 'UK', '', 8], [2, 'gb', '', '英', 'zh', 5],
    [2, 'hk', '', '香港', 'zh', 10], [2, 'tw', '', '台湾', 'zh', 10], [2, 'ru', '', '俄罗斯', 'zh', 10],
    [2, 'vn', '', '越南', 'zh', 10], [2, 'id', '', '印尼', 'zh', 10], [2, 'id', '', '印度尼西亚', 'zh', 5],
    [2, 'ph', '', '菲律宾', 'zh', 10], [2, 'th', '', '泰国', 'zh', 10], [2, 'in', '', '印度', 'zh', 10],
    [2, 'my', '', '马来西亚', 'zh', 10], [2, 'br', '', '巴西', 'zh', 10], [2, 'ng', '', '尼日利亚', 'zh', 10],
    [2, 'ke', '', '肯尼亚', 'zh', 10], [2, 'gl', '', '全球', 'zh', 10], [2, 'gl', '', 'GL', '', 8],
];
// 种子幂等：已有类目别名则跳过（重装场景）；$db 是 DatabaseInterface，无 Model 层 find()
if (!$db->queryOne('sms_entity_alias', ['entity_type' => 0])) {
    foreach ($seedAliases as $seed) {
        $db->insert('sms_entity_alias', [
            'entity_type' => $seed[0],
            'canonical' => $seed[1],
            'parent' => $seed[2],
            'alias' => $seed[3],
            'locale' => $seed[4],
            'weight' => $seed[5],
            'status' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}

// 信誉聚合表：评价写入时冗余更新，读取不实时 COUNT
if (!$db->findTable('sms_reputation')) {
    $sql = "CREATE TABLE `{$db->prefix}sms_reputation` (
        `telegram_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0, -- Telegram用户ID(自然维度主键，含未绑定作者)
        `user_id` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 关联站内用户ID(已绑定时回填)
        `review_count` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 收到评价总数
        `good_count` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 好评数
        `updated_at` int(11) UNSIGNED NOT NULL DEFAULT 0, -- 更新时间
        PRIMARY KEY (`telegram_id`),
        KEY `idx_srp_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    $db->exec($sql);
}

// 默认业务配置：免审核直发(已确认)、72h 时效(已确认)、禁止品类硬拒清单
$configFile = APP_PATH . 'plugins/uub_sms_bazaar/config/sms.php';
if (!is_file($configFile)) {
    DirectoryHelper::mkdir(dirname($configFile));
    $default = [
        'trade_switch' => ['sms' => 1, 'account' => 0, 'mixed' => 0, 'other' => 0],
        'require_audit' => 0,
        'expire_hours' => 72,
        'banned_categories' => ['bank_card' => '银行卡', 'id_document' => '身份证件', 'payment_credential' => '支付凭证', 'kyc_bundle' => '实名四件套'],
        'gray_categories' => ['kyc' => 'allow', 'payment' => 'allow', 'realname' => 'allow'],
        'post_permission' => 0,
        'match_top' => 3,
        'refresh_cooldown_hours' => 4,
        'rematch_notify_hours' => 24,
        'notify_hourly_cap' => 5,
    ];
    $bytes = "<?php\n\nreturn " . var_export($default, true) . ";\n";
    if (FileHelper::filePutContentsTry($configFile, $bytes) !== strlen($bytes)) {
        throw new \RuntimeException('uub_sms_bazaar_install_config_write_failed');
    }
}
chmod($configFile, 0600);

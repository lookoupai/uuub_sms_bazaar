<?php
declare(strict_types=1);

/* Phase 3 升级：新增信誉聚合表（幂等，已有安装执行） */

if (!defined('DEBUG')) {
    exit;
}

$db = $this->container->get(\Framework\Database\Interfaces\DatabaseInterface::class);

// Phase 3.5：绑定表补头像列（幂等）
if (!$db->findField('sms_tg_binding', 'avatar_url')) {
    $db->exec("ALTER TABLE " . $db->prefix . "sms_tg_binding ADD COLUMN `avatar_url` varchar(255) NOT NULL DEFAULT ''");
}

// 发布者参考档案列（显示名+bio 快照，采集/认领时经 getChat 刷新，7 天 TTL）
if (!$db->findField('sms_tg_binding', 'display_name')) {
    $db->exec("ALTER TABLE " . $db->prefix . "sms_tg_binding ADD COLUMN `display_name` varchar(128) NOT NULL DEFAULT ''");
}
if (!$db->findField('sms_tg_binding', 'bio')) {
    $db->exec("ALTER TABLE " . $db->prefix . "sms_tg_binding ADD COLUMN `bio` varchar(255) NOT NULL DEFAULT ''");
}
if (!$db->findField('sms_tg_binding', 'profile_updated_at')) {
    $db->exec("ALTER TABLE " . $db->prefix . "sms_tg_binding ADD COLUMN `profile_updated_at` int(11) UNSIGNED NOT NULL DEFAULT 0");
}

// 采集表 AI 预填数据：人审/无联系方式落库时持久化 AI 已分析字段，转化表单自动预填
if (!$db->findField('sms_raw_ingest', 'ai_extract')) {
    $db->exec("ALTER TABLE " . $db->prefix . "sms_raw_ingest ADD COLUMN `ai_extract` text NULL");
}

// 信誉聚合表：评价写入时冗余更新，读取不实时 COUNT（非主键聚合统计冗余化铁律）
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

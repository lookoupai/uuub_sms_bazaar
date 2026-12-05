<?php
declare(strict_types=1);

if (!defined('DEBUG')) {
    exit;
}

set_time_limit(0);

// 卸载强力清理：业务数据随插件删除；如需保留数据先在备份后卸载
$db = $this->container->get(\Framework\Database\Interfaces\DatabaseInterface::class);
foreach (['sms_listing', 'sms_demand', 'sms_listing_tag', 'sms_raw_ingest', 'sms_entity_alias',
          'sms_tg_binding', 'sms_review', 'sms_block', 'sms_notify_pref', 'sms_notify_ledger'] as $table) {
    if ($db->findTable($table)) {
        $db->exec("DROP TABLE `{$db->prefix}{$table}`");
    }
}

$configFile = APP_PATH . 'plugins/uub_sms_bazaar/config/sms.php';
foreach ([$configFile, $configFile . '.backup.php'] as $file) {
    if (is_file($file)) {
        \Framework\Utils\FileHelper::unlink($file);
    }
}

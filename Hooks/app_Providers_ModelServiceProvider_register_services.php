<?php exit;

// 工作包 A/B：设置、别名与 API 身份/读取服务；ingest/评价等业务服务随后续工作包落地
$mySmsPlainServices = [
    \Plugins\uub_sms_bazaar\Services\SmsBazaarSettingsService::class,
    \Plugins\uub_sms_bazaar\Services\EntityAliasService::class,
    \Plugins\uub_sms_bazaar\Services\SmsListingService::class,
    \Plugins\uub_sms_bazaar\Services\SmsDemandService::class,
    \Plugins\uub_sms_bazaar\Services\SmsListingTagService::class,
    \Plugins\uub_sms_bazaar\Services\SmsTgBindingService::class,
    \Plugins\uub_sms_bazaar\Services\SmsNotifyPrefService::class,
    \Plugins\uub_sms_bazaar\Services\TgInitDataService::class,
    \Plugins\uub_sms_bazaar\Services\TelegramAuthService::class,
    \Plugins\uub_sms_bazaar\Services\PublishService::class,
    \Plugins\uub_sms_bazaar\Services\TelegramBotService::class,
    \Plugins\uub_sms_bazaar\Services\SmsRawIngestService::class,
    \Plugins\uub_sms_bazaar\Services\IngestService::class,
    \Plugins\uub_sms_bazaar\Services\MatchService::class,
    \Plugins\uub_sms_bazaar\Services\SmsNotifyLedgerService::class,
    \Plugins\uub_sms_bazaar\Services\NotifyService::class,
    \Plugins\uub_sms_bazaar\Services\IngestPipelineService::class,
    \Plugins\uub_sms_bazaar\Services\SmsReviewService::class,
    \Plugins\uub_sms_bazaar\Services\SmsReputationService::class,
    \Plugins\uub_sms_bazaar\Services\SmsBlockService::class,
    \Plugins\uub_sms_bazaar\Services\ReviewService::class,
    \Plugins\uub_sms_bazaar\Services\BlockService::class,
    \Plugins\uub_sms_bazaar\Services\FeedService::class,
    \Plugins\uub_sms_bazaar\Services\SmsBazaarTranslateProvider::class,
    // AvatarService 留存文件待云存储接入后启用（当前用首字母色块）
];
$moduleServices = array_merge($moduleServices, $mySmsPlainServices);

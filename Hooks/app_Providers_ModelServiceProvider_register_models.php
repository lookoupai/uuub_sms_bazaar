<?php exit;

$mySmsModels = [
    \Plugins\uub_sms_bazaar\Models\SmsListingModel::class,
    \Plugins\uub_sms_bazaar\Models\SmsDemandModel::class,
    \Plugins\uub_sms_bazaar\Models\SmsListingTagModel::class,
    \Plugins\uub_sms_bazaar\Models\SmsRawIngestModel::class,
    \Plugins\uub_sms_bazaar\Models\SmsEntityAliasModel::class,
    \Plugins\uub_sms_bazaar\Models\SmsTgBindingModel::class,
    \Plugins\uub_sms_bazaar\Models\SmsReviewModel::class,
    \Plugins\uub_sms_bazaar\Models\SmsBlockModel::class,
    \Plugins\uub_sms_bazaar\Models\SmsNotifyPrefModel::class,
    \Plugins\uub_sms_bazaar\Models\SmsNotifyLedgerModel::class,
];
$models = array_merge($models, $mySmsModels);
$deferredModels += array_fill_keys($mySmsModels, true);

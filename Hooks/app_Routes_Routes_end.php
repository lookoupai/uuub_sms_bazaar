<?php exit;

// 后台管理
Router::group(['prefix' => '/admin/smsBazaar', 'meta' => [
    'requiresAdminSignIn' => true,
    'requiresUserPerm' => ['enable' => true, 'role' => ['administer']],
]], function () {
    Router::get('/setting', [\Plugins\uub_sms_bazaar\Controllers\Admin\SmsBazaarAdminController::class, 'setting'],
        ['layout' => 'admin_sms_setting']);
    Router::get('/alias', [\Plugins\uub_sms_bazaar\Controllers\Admin\SmsBazaarAdminController::class, 'alias'],
        ['layout' => 'admin_sms_alias']);
    Router::get('/ingest', [\Plugins\uub_sms_bazaar\Controllers\Admin\SmsBazaarAdminController::class, 'ingest'],
        ['layout' => 'admin_sms_ingest']);
    foreach (['postSaveSetting', 'postAliasSave', 'postAliasDelete', 'postIngestPublish', 'postIngestReject', 'postIngestImport', 'postSetupWebhook'] as $smsAction) {
        Router::post('/' . $smsAction, [\Plugins\uub_sms_bazaar\Controllers\Admin\SmsBazaarAdminController::class, $smsAction],
            ['requiresCsrf' => ['enable' => true, 'ttl' => 3600]]);
    }
});

// Mini App / 前台 API：读接口公开（游客可见联系方式）；访客 POST 携带 _token（meta 签发）
Router::group(['prefix' => '/api/sms'], function () {
    Router::get('/meta', [\Plugins\uub_sms_bazaar\Controllers\Frontend\ApiSmsController::class, 'meta'], ['api' => true]);
    Router::get('/listings', [\Plugins\uub_sms_bazaar\Controllers\Frontend\ApiSmsController::class, 'listings'], ['api' => true]);
    Router::get('/listing/{id}', [\Plugins\uub_sms_bazaar\Controllers\Frontend\ApiSmsController::class, 'listingDetail'], ['api' => true]);
    Router::get('/demand/{id}', [\Plugins\uub_sms_bazaar\Controllers\Frontend\ApiSmsController::class, 'demandDetail'], ['api' => true]);
    Router::get('/demands', [\Plugins\uub_sms_bazaar\Controllers\Frontend\ApiSmsController::class, 'demands'], ['api' => true]);
    Router::get('/notifyPref', [\Plugins\uub_sms_bazaar\Controllers\Frontend\ApiSmsController::class, 'notifyPref'], ['api' => true]);
    Router::get('/my', [\Plugins\uub_sms_bazaar\Controllers\Frontend\ApiSmsController::class, 'my'], ['api' => true]);
    foreach (['tgAuth', 'claim', 'postNotifyPref', 'postListing', 'postListingEdit', 'postListingRefresh',
        'postListingOffline', 'postListingExpiry', 'postDemand', 'postDemandClose', 'postDemandExpiry', 'postDemandEdit', 'postAiPreview',
        'postReview', 'postBlock', 'postUnblock', 'postQuick'] as $smsApiAction) {
        Router::post('/' . $smsApiAction, [\Plugins\uub_sms_bazaar\Controllers\Frontend\ApiSmsController::class, $smsApiAction],
            ['api' => true, 'requiresToken' => ['enable' => true, 'ttl' => 600]]);
    }
    Router::get('/blocks', [\Plugins\uub_sms_bazaar\Controllers\Frontend\ApiSmsController::class, 'blocks'], ['api' => true]);
    Router::get('/feed', [\Plugins\uub_sms_bazaar\Controllers\Frontend\ApiSmsController::class, 'feed'], ['api' => true]);
});

// Telegram Bot webhook：Telegram 服务器回调，携带 X-Telegram-Bot-Api-Secret-Token 头鉴权
// （机器回调无法携带 IP/UA 绑定的访客令牌，故不声明 requiresToken，由控制器比对密钥；
// 且 Telegram 请求无 User-Agent，必须显式关闭该路由限流以旁路空 UA 全局拦截）
Router::post('/api/sms/tgWebhook', [\Plugins\uub_sms_bazaar\Controllers\Frontend\TgWebhookController::class, 'webhook'],
    ['api' => true, 'api_rate_limit' => ['enable' => false]]);

// Web 端仿推特信息流页面（服务端渲染，SEO 友好；论坛插件同原理的公开页面）
Router::get('/bazaar', [\Plugins\uub_sms_bazaar\Controllers\Frontend\BazaarController::class, 'feed'], ['layout' => 'bazaar_feed']);
Router::get('/bazaar/l/{id}', [\Plugins\uub_sms_bazaar\Controllers\Frontend\BazaarController::class, 'listing'], ['layout' => 'bazaar_detail']);
Router::get('/bazaar/d/{id}', [\Plugins\uub_sms_bazaar\Controllers\Frontend\BazaarController::class, 'demand'], ['layout' => 'bazaar_detail']);

// Mini App 宿主页（BotFather 菜单按钮指向此地址）
Router::get('/smsApp', [\Plugins\uub_sms_bazaar\Controllers\Frontend\ApiSmsController::class, 'app'], ['layout' => 'sms_app']);

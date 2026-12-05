<?php exit;

$data['smsBazaar'] = [
    'parent' => 'smsBazaar',
    'name' => $this->language->get('uub_sms_bazaar_menu'),
    'url' => $this->urlGenerator->url('admin/smsBazaar/setting'),
    'icon' => '<svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>',
    'children' => [
        'SmsBazaarSetting' => [
            'child' => 'setting',
            'name' => $this->language->get('uub_sms_bazaar_setting'),
            'url' => $this->urlGenerator->url('admin/smsBazaar/setting'),
        ],
        'SmsBazaarAlias' => [
            'child' => 'alias',
            'name' => $this->language->get('uub_sms_bazaar_alias'),
            'url' => $this->urlGenerator->url('admin/smsBazaar/alias'),
        ],
        'SmsBazaarIngest' => [
            'child' => 'ingest',
            'name' => $this->language->get('uub_sms_bazaar_ingest_title'),
            'url' => $this->urlGenerator->url('admin/smsBazaar/ingest'),
        ],
    ],
];

<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Controllers\Frontend;

use App\Controllers\Base\BaseController;
use Framework\Http\Interfaces\ResponseInterface;
use Framework\Http\Interfaces\ServerRequestInterface;
use Framework\Http\Psr7\RequestUtils;
use Plugins\uuub_ai_translate\Services\TranslateService;
use Plugins\uub_sms_bazaar\Services\FeedService;
use Plugins\uub_sms_bazaar\Services\MatchService;
use Plugins\uub_sms_bazaar\Services\ReviewService;
use Plugins\uub_sms_bazaar\Services\SmsDemandService;
use Plugins\uub_sms_bazaar\Services\SmsListingService;
use Plugins\uub_sms_bazaar\Services\SmsTgBindingService;

/**
 * Web 端仿推特信息流（服务端渲染，SEO 友好；论坛插件同原理的公开页面）。
 * 数据经内部 Service 直取（不经 HTTP），模板渲染走前台 layout。
 */
final class BazaarController extends BaseController
{
    use \App\Traits\Frontend\FrontendTrait;
    /** @var string[] 供模板使用的语言键 */
    private const LANG_KEYS = ['bazaar_title', 'bazaar_supply', 'bazaar_demand', 'bazaar_contact',
        'bazaar_budget', 'bazaar_price', 'bazaar_published', 'bazaar_expire', 'bazaar_empty',
        'bazaar_more', 'bazaar_open_app', 'bazaar_country', 'bazaar_service', 'bazaar_second_yes',
        'bazaar_second_no', 'bazaar_reputation', 'bazaar_tags', 'bazaar_author_ref', 'bazaar_author_bio',
        'bazaar_related_supply', 'bazaar_related_buyers', 'bazaar_related_listings', 'bazaar_related_demands'];

    public function feed(ServerRequestInterface $request): ResponseInterface
    {
        $cursor = (string)RequestUtils::param('cursor', '');
        $result = $this->container->get(FeedService::class)->mixed($cursor, 20, 'all');
        /* 浏览触发懒翻译：按实体类型分流收集（命中换文，缺失登记），保持归并顺序 */
        $locale = (string)($request->getAttribute('locale') ?? 'zh');
        $supply = [];
        $demand = [];
        foreach ($result['items'] as $index => $item) {
            if (($item['type'] ?? '') === 'supply') { $supply[$index] = $item; }
            else { $demand[$index] = $item; }
        }
        $supply = $this->container->get(TranslateService::class)->collect('sms_listing', $supply, $locale);
        $demand = $this->container->get(TranslateService::class)->collect('sms_demand', $demand, $locale);
        foreach ($supply as $index => $item) { $result['items'][$index] = $item; }
        foreach ($demand as $index => $item) { $result['items'][$index] = $item; }
        $cards = [];
        foreach ($result['items'] as $item) {
            $cards[] = $this->card($item);
        }
        $moreUrl = $result['cursor'] !== ''
            ? $this->urlGenerator->url('bazaar', ['cursor' => $result['cursor']])
            : '';
        $data = $this->page('bazaar_title', ['cards' => $cards, 'more_url' => $moreUrl]);
        $routeMeta = $request->getAttributes()['_route_meta'];
        return $this->render($routeMeta['layout'], $data, 'uub_sms_bazaar')
            ->withHeader('Cache-Control', 'no-cache, must-revalidate');
    }

    public function listing(ServerRequestInterface $request): ResponseInterface
    {
        $id = (int)RequestUtils::param('id', 0);
        $row = $id > 0 ? $this->container->get(SmsListingService::class)->readPublished($id) : [];
        if (!$row) {
            return $this->errorMessage($this->language->get('uub_sms_listing_not_found'), 7);
        }
        $row = $this->container->get(TranslateService::class)->collect('sms_listing', $row,
            (string)($request->getAttribute('locale') ?? 'zh'));
        $reputation = $this->container->get(ReviewService::class)
            ->summaryFor((int)$row['user_id'], (int)$row['author_tg_id']);
        $profile = $this->authorProfile((int)$row['author_tg_id']);
        $detail = [
            'kind' => 'supply',
            'author_display' => $profile['display'],
            'author_bio' => $profile['bio'],
            'title' => (string)$row['title'],
            'country' => (string)$row['country_iso2'],
            'service' => (string)$row['canonical_service'],
            'price' => ((float)$row['price_min'] > 0 || (float)$row['price_max'] > 0)
                ? ((float)$row['price_min'] ?: (float)$row['price_max']) . ' ~ ' . ((float)$row['price_max'] ?: (float)$row['price_min']) . ' ' . $row['currency'] : '',
            'second' => (int)$row['support_second'],
            'number' => (int)$row['number_type'],
            'description' => (string)$row['description'],
            'contact' => (string)$row['contact'],
            'contact_link' => $this->contactLink((string)$row['contact']),
            'expire_at' => (int)$row['expire_at'],
            'created_at' => (int)$row['created_at'],
            'reputation' => $reputation,
        ] + (isset($row['_translate']) ? ['_translate' => $row['_translate']] : []);
        $match = $this->container->get(MatchService::class);
        /* 同类供应 + 正在求购：相关卡片不带联系方式，点进详情页再暴露 */
        $related = [
            'supply' => $this->relatedCards($match->similarListings($row, 3), 'supply'),
            'demand' => $this->relatedCards($match->matchDemands($row, 3), 'demand'),
        ];
        $data = $this->page('bazaar_title', ['detail' => $detail, 'related' => $related]);
        $routeMeta = $request->getAttributes()['_route_meta'];
        return $this->render($routeMeta['layout'], $data, 'uub_sms_bazaar')
            ->withHeader('Cache-Control', 'no-cache, must-revalidate');
    }

    public function demand(ServerRequestInterface $request): ResponseInterface
    {
        $id = (int)RequestUtils::param('id', 0);
        $row = $id > 0 ? $this->container->get(SmsDemandService::class)->readOpen($id) : [];
        if (!$row) {
            return $this->errorMessage($this->language->get('uub_sms_listing_not_found'), 7);
        }
        $row = $this->container->get(TranslateService::class)->collect('sms_demand', $row,
            (string)($request->getAttribute('locale') ?? 'zh'));
        $profile = $this->authorProfile((int)$row['author_tg_id']);
        $detail = [
            'kind' => 'demand',
            'author_display' => $profile['display'],
            'author_bio' => $profile['bio'],
            'title' => (string)$row['description'],
            'country' => (string)$row['country_iso2'],
            'service' => (string)$row['canonical_service'],
            'price' => (float)$row['budget_max'] > 0 ? '≤ ' . (float)$row['budget_max'] . ' ' . $row['currency'] : '',
            'quantity' => (int)$row['quantity'],
            'description' => (string)$row['description'],
            'contact' => (string)$row['contact'],
            'expire_at' => (int)$row['expire_at'],
            'created_at' => (int)$row['created_at'],
        ] + (isset($row['_translate']) ? ['_translate' => $row['_translate']] : []);
        /* 相关供应（/match 同款文本撮合）+ 同类需求 */
        $match = $this->container->get(MatchService::class);
        $related = [
            'supply' => $this->relatedCards($match->match((string)$row['description'], 3), 'supply'),
            'demand' => $this->relatedCards($match->similarDemands($row, 3), 'demand'),
        ];
        $data = $this->page('bazaar_title', ['detail' => $detail, 'related' => $related]);
        $routeMeta = $request->getAttributes()['_route_meta'];
        return $this->render($routeMeta['layout'], $data, 'uub_sms_bazaar')
            ->withHeader('Cache-Control', 'no-cache, must-revalidate');
    }

    /** @return array 卡片模板数据 */
    private function card(array $item): array
    {
        $isSupply = $item['type'] === 'supply';
        $contact = (string)$item['contact'];
        $link = $this->contactLink($contact);
        return [
            'kind' => $item['type'],
            'title' => $isSupply ? (string)$item['title'] : (string)$item['description'],
            'country' => (string)$item['country'],
            'service' => (string)$item['service'],
            'price' => $isSupply
                ? (($item['price_min'] > 0 || $item['price_max'] > 0)
                    ? ($item['price_min'] ?: $item['price_max']) . ' ~ ' . ($item['price_max'] ?: $item['price_min']) . ' ' . $item['currency'] : '')
                : ((float)$item['budget_max'] > 0 ? '≤ ' . $item['budget_max'] . ' ' . $item['currency'] : ''),
            'contact' => $contact,
            'contact_link' => $link,
            'time' => date('m-d H:i', (int)$item['created_at']),
            'url' => $this->itemUrl($isSupply, (int)$item['id']),
        ];
    }

    /**
     * 相关推荐卡片：不带联系方式（点进详情页再暴露），meta 预拼一行摘要供模板直出。
     * $rows 为 MatchService 返回的 listing/demand 原始行。
     *
     * @return array[] kind/title/meta/url
     */
    private function relatedCards(array $rows, string $kind): array
    {
        $isSupply = $kind === 'supply';
        $cards = [];
        foreach ($rows as $row) {
            $price = $isSupply
                ? (($row['price_min'] > 0 || $row['price_max'] > 0)
                    ? ($row['price_min'] ?: $row['price_max']) . '~' . ($row['price_max'] ?: $row['price_min']) . ' ' . $row['currency'] : '')
                : ((float)$row['budget_max'] > 0 ? '≤' . $row['budget_max'] . ' ' . $row['currency'] : '');
            $cards[] = [
                'kind' => $kind,
                'title' => $isSupply ? (string)$row['title'] : (string)$row['description'],
                'meta' => '[' . ((string)$row['country_iso2'] ?: 'GL') . '] ' . ((string)$row['canonical_service'] ?: '-')
                    . ($price !== '' ? ' · ' . $price : '') . ' · ' . date('m-d H:i', (int)$row['created_at']),
                'url' => $this->itemUrl($isSupply, (int)$row['id']),
            ];
        }
        return $cards;
    }

    /** 详情页链接；urlGenerator 的 .html?id= 形式会被伪静态旧规则吞掉（未找到文章），规范化为 path 形式 */
    private function itemUrl(bool $isSupply, int $id): string
    {
        return str_replace('.html?id=', '/',
            $this->urlGenerator->url('bazaar/' . ($isSupply ? 'l' : 'd'), ['id' => $id]));
    }

    /** @return string[] 发布者参考档案（显示名/bio；匿名来源或未采集到为空串） */
    private function authorProfile(int $authorTgId): array
    {
        if ($authorTgId <= 0) {
            return ['display' => '', 'bio' => ''];
        }
        try {
            $profile = $this->container->get(SmsTgBindingService::class)->readByTelegramId($authorTgId);
        } catch (\Throwable $ignored) {
            return ['display' => '', 'bio' => ''];
        }
        return ['display' => (string)($profile['display_name'] ?? ''), 'bio' => (string)($profile['bio'] ?? '')];
    }

    /** 联系方式 → 可点击链接：@用户名/频道/群组、t.me 短链、邮箱（含不带协议头）、网址、+手机号 */
    private function contactLink(string $contact): string
    {
        $c = trim($contact);
        if ($c === '') {
            return '';
        }
        if (preg_match('/^https?:\/\//', $c) === 1) {
            return $c;
        }
        if (preg_match('/^@[\w]{4,64}$/', $c) === 1) {
            return 'https://t.me/' . substr($c, 1);
        }
        /* t.me/xxx、t.me/+xxx（私有群）、t.me/joinchat/xxx */
        if (preg_match('/^(?:https?:\/\/)?t\.me\/\S+$/i', $c) === 1) {
            return 'https://' . preg_replace('/^https?:\/\//i', '', $c);
        }
        if (filter_var($c, FILTER_VALIDATE_EMAIL) !== false) {
            return 'mailto:' . $c;
        }
        if (preg_match('/^[\w.+-]+@[\w-]+\.[\w.]+$/', $c) === 1) {
            return 'mailto:' . $c;
        }
        if (preg_match('/^\+?[\d][\d\s-]{5,17}$/', $c) === 1) {
            return 'tel:' . preg_replace('/[\s-]/', '', $c);
        }
        return '';
    }

    /** @return array 页面公共数据 */
    private function page(string $titleKey, array $extra): array
    {
        $language = [];
        foreach (self::LANG_KEYS as $key) {
            $language['uub_sms_bazaar_' . $key] = $this->language->get('uub_sms_bazaar_' . $key);
        }
        return array_merge([
            'header' => ['title' => $language['uub_sms_bazaar_' . $titleKey] ?? '', 'keywords' => '', 'description' => ''],
            'navigation' => $this->getNavigation(),
            'language' => $language,
            'extra' => [],
            'app_url' => $this->urlGenerator->url('smsApp'),
        ], $extra);
    }
}

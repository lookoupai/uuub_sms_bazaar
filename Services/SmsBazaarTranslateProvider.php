<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Plugins\uuub_ai_translate\Contracts\TranslateProviderInterface;

/**
 * 供需实体翻译适配器（外挂 provider，参考实现）：
 * 货源/需求为纯文本短广告，宿主无 i18n 槽位 → payload 模式（译文存翻译表 payload）。
 * 展示侧换文/附标记由本 provider 完成；登记经 hook 文件接入翻译注册表
 * （Hooks/plugins_uuub_ai_translate_Services_TranslateRegistry_build.php）。
 */
final class SmsBazaarTranslateProvider implements TranslateProviderInterface
{
    public const ENTITY_LISTING = 'sms_listing';
    public const ENTITY_DEMAND = 'sms_demand';

    /** @var Container */
    private $container;

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /** @return array 名称 => ['type','slot','payload']；编号与存量数据合同一致 */
    public function entities(): array
    {
        return [
            self::ENTITY_LISTING => ['type' => 3, 'slot' => 'translate', 'payload' => true],
            self::ENTITY_DEMAND => ['type' => 4, 'slot' => 'translate', 'payload' => true],
        ];
    }

    public function loadOriginal(string $entity, int $id, int $createdAt, int $contextId): ?array
    {
        if ($entity === self::ENTITY_LISTING) {
            $row = $this->container->get(SmsListingService::class)->readById($id);
            if (empty($row)) {
                return null;
            }
            return [
                'title' => (string)($row['title'] ?? ''),
                'text' => (string)($row['description'] ?? ''),
                'html' => (string)($row['description'] ?? ''),
            ];
        }
        if ($entity === self::ENTITY_DEMAND) {
            $row = $this->container->get(SmsDemandService::class)->readById($id);
            if (empty($row)) {
                return null;
            }
            return [
                'title' => '',
                'text' => (string)($row['description'] ?? ''),
                'html' => (string)($row['description'] ?? ''),
            ];
        }
        return null;
    }

    /** payload 模式不写宿主槽位 */
    public function writeSlot(string $entity, array $row, array $result, array $original, string $locale): string
    {
        return 'error';
    }

    public function buildPayload(string $entity, array $result): string
    {
        $payload = json_encode(
            ['title' => (string)$result['title'], 'description' => (string)$result['content']],
            JSON_UNESCAPED_UNICODE
        );
        return $payload === false ? '' : $payload;
    }

    public function applyDone(string $entity, array $item, array $row, array $meta, string $locale): array
    {
        $payload = json_decode((string)($row['payload'] ?? ''), true);
        if (is_array($payload)) {
            $title = (string)($payload['title'] ?? '');
            $description = (string)($payload['description'] ?? '');
            if (array_key_exists('title', $item) && $title !== '') {
                $item['title'] = $title;
            }
            if (array_key_exists('description', $item) && $description !== '') {
                $item['description'] = $description;
            }
        }
        $item['_translate'] = $meta;
        return $item;
    }

    public function enqueueBasis(string $entity, array $item): array
    {
        return [
            'title' => (string)($item['title'] ?? ''),
            'text' => (string)($item['description'] ?? ''),
            'created_at' => (int)($item['created_at'] ?? 0),
            'context_id' => 0,
        ];
    }
}

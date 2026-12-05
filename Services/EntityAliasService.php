<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Framework\Exception\BusinessException;
use Plugins\uub_sms_bazaar\Models\SmsEntityAliasModel;

/**
 * sms_entity_alias 表的原子服务：别名库两级服务树（类目→平台）与国家归一的增删改查。
 */
final class EntityAliasService
{
    use StatefulTrait;

    public const TYPE_CATEGORY = 0;
    public const TYPE_PLATFORM = 1;
    public const TYPE_COUNTRY = 2;
    public const TYPE_OTHER = 3;

    /** @var SmsEntityAliasModel */
    private $model;

    public function __construct(Container $container)
    {
        $this->model = $container->get(SmsEntityAliasModel::class);
    }

    public function insert(array $row): int
    {
        $this->clearStates();
        $now = time();
        $row['created_at'] = $now;
        $row['updated_at'] = $now;
        try {
            return (int)$this->model->insert($row);
        } catch (\Throwable $error) {
            // entity_type+alias+locale 唯一键冲突
            throw new BusinessException('uub_sms_bazaar_alias_duplicate', 7);
        }
    }

    /** @return int 受影响行数 */
    public function updateById(int $id, array $update): int
    {
        $this->clearStates();
        $update['updated_at'] = time();
        try {
            return $this->model->update(['id' => $id], $update);
        } catch (\Throwable $error) {
            throw new BusinessException('uub_sms_bazaar_alias_duplicate', 7);
        }
    }

    /** @return int 受影响行数 */
    public function deleteById(int $id): int
    {
        $this->clearStates();
        return $this->model->delete(['id' => $id]);
    }

    /** @return array */
    public function readById(int $id): array
    {
        $this->clearStates();
        return $this->model->read(['id' => $id]);
    }

    /**
     * 按实体类型游标分页；$cursorId 为上一页最后一条 id。
     *
     * @return array
     */
    public function recent(int $entityType, int $cursorId, int $limit): array
    {
        $this->clearStates();
        $condition = ['entity_type' => $entityType];
        if ($cursorId > 0) {
            $condition['id'] = ['<' => $cursorId];
        }
        return $this->model->find($condition, ['id' => -1], 1, $limit);
    }

    /**
     * AI 发现的新服务自动注册（自学习别名库）：仅接受规范格式的小写码，
     * 以 locale='auto' 标记来源（管理员在别名库 UI 可见可改可删），weight 低优先。
     * 国家不适用此机制（ISO 是封闭集合）。返回 canonical，格式非法或关闭时返回空串。
     */
    public function autoRegisterService(string $input): string
    {
        $this->clearStates();
        $input = strtolower(trim($input));
        if (preg_match('/^[a-z0-9_]{2,32}$/D', $input) !== 1) {
            return '';
        }
        /* 已存在（含停用）直接复用 */
        foreach ($this->activeByTypes([self::TYPE_PLATFORM, self::TYPE_CATEGORY]) as $row) {
            if ((string)$row['alias'] === $input) {
                return (string)$row['canonical'];
            }
        }
        try {
            $this->model->insert([
                'entity_type' => self::TYPE_PLATFORM,
                'canonical' => $input,
                'parent' => '',
                'alias' => $input,
                'locale' => 'auto',
                'weight' => 5,
                'status' => 0,
                'created_at' => time(),
                'updated_at' => time(),
            ]);
        } catch (\Throwable $ignored) {
            /* 并发重复：视为已存在 */
        }
        return $input;
    }

    /**
     * 多国家输入归一：支持逗号/顿号/斜杠分隔的多值（美国,英国 / US,GB / 美国、英国），
     * 逐个经 resolveCountry 归一并去重；空输入返回空数组。
     *
     * @return string[]
     */
    public function resolveCountries(string $input): array
    {
        $result = [];
        foreach (preg_split('/[,，、\/\n]+/u', trim($input)) ?: [] as $part) {
            $code = $this->resolveCountry($part);
            if ($code !== '' && !in_array($code, $result, true)) {
                $result[] = $code;
            }
        }
        return $result;
    }

    /**
     * 服务/平台输入归一：小写字母数字（telegram）或任意别名（TG/飞机/谷歌…）均可，
     * 经两级服务树解析为 canonical；空输入返回空串，无法解析时抛业务异常。
     */
    public function resolveService(string $input): string
    {
        $input = strtolower(trim($input));
        if ($input === '') {
            return '';
        }
        /* 别名优先于原样放行：tg/wa/gpt 等小写简称必须归一到 canonical（telegram/whatsapp/openai），
           未命中别名的合法小写码才视为自由 canonical（如新平台） */
        $aliases = $this->activeByTypes([self::TYPE_PLATFORM, self::TYPE_CATEGORY]);
        foreach ($aliases as $row) {
            if (mb_strtolower((string)$row['alias'], 'UTF-8') === $input) {
                return (string)$row['canonical'];
            }
        }
        if (preg_match('/^[a-z0-9_]{1,64}$/D', $input) === 1) {
            return $input;
        }
        throw new BusinessException('uub_sms_param_invalid', 7);
    }

    /**
     * 国家输入归一：直接给 ISO2（不区分大小写）或任意别名（美国/USA/US…）均可，
     * 经别名库解析为标准 ISO2；空输入返回空串，无法解析时抛业务异常。
     */
    public function resolveCountry(string $input): string
    {
        $input = strtoupper(trim($input));
        if ($input === '') {
            return '';
        }
        if (preg_match('/^[A-Z]{2}$/D', $input) === 1) {
            return $input;
        }
        $aliases = $this->activeByTypes([self::TYPE_COUNTRY]);
        foreach ($aliases as $row) {
            if (mb_strtoupper((string)$row['alias'], 'UTF-8') === $input) {
                return strtoupper((string)$row['canonical']);
            }
        }
        throw new BusinessException('uub_sms_param_invalid', 7);
    }

    /** @return string[] 指定平台的父类目 canonical 列表（两级服务树向上取） */
    public function parentsOfPlatforms(string $platform): array
    {
        $this->clearStates();
        $parents = [];
        foreach ($this->model->find(['entity_type' => self::TYPE_PLATFORM, 'canonical' => $platform, 'status' => 0]) as $row) {
            if ((string)$row['parent'] !== '') {
                $parents[] = (string)$row['parent'];
            }
        }
        return array_values(array_unique($parents));
    }

    /** 服务层级兼容（撮合/通知共用口径）：相等、任一方未填、或一方为类目且是另一方的父级（类目供给覆盖平台需求，反之亦然） */
    public function servicesCompatible(string $serviceA, string $serviceB): bool
    {
        if ($serviceA === '' || $serviceB === '' || $serviceA === $serviceB) {
            return true;
        }
        return in_array($serviceA, $this->parentsOfPlatforms($serviceB), true)
            || in_array($serviceB, $this->parentsOfPlatforms($serviceA), true);
    }

    /**
     * meta 接口用：取多个类型的正常别名（类目+平台+国家），weight 在 idx_sea_type 索引内。
     *
     * @param int[] $types
     * @return array
     */
    public function activeByTypes(array $types, int $limit = 500): array
    {
        $this->clearStates();
        $types = array_values(array_map('intval', $types));
        if (!$types) {
            return [];
        }
        return $this->model->find(['entity_type' => $types, 'status' => 0], ['weight' => -1], 1, $limit);
    }
}

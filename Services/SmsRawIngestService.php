<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Plugins\uub_sms_bazaar\Models\SmsRawIngestModel;

/**
 * sms_raw_ingest 表的原子服务：采集第一落点的写入与队列读取。
 */
final class SmsRawIngestService
{
    use StatefulTrait;

    /** @var SmsRawIngestModel */
    private $model;

    public function __construct(Container $container)
    {
        $this->model = $container->get(SmsRawIngestModel::class);
    }

    /** @return int 新记录 ID；chat+message 重复抛唯一键冲突由调用方转业务提示 */
    public function insert(array $row): int
    {
        $this->clearStates();
        return (int)$this->model->insert($row);
    }

    /** 待处理/人审队列（status 0 或 3），游标分页 */
    public function queue(int $status, int $cursorId, int $limit): array
    {
        $this->clearStates();
        $condition = ['status' => $status];
        if ($cursorId > 0) {
            $condition['id'] = ['<' => $cursorId];
        }
        return $this->model->find($condition, ['id' => -1], 1, $limit);
    }

    /** 可处理队列（pending + needs_review），供后台采集页 */
    public function queueReviewable(int $cursorId, int $limit): array
    {
        $this->clearStates();
        $condition = ['status' => [IngestService::STATUS_PENDING, IngestService::STATUS_REVIEW, IngestService::STATUS_NO_CONTACT]];
        if ($cursorId > 0) {
            $condition['id'] = ['<' => $cursorId];
        }
        return $this->model->find($condition, ['id' => -1], 1, $limit);
    }

    /** 流水线消费用：落库超过 $olderThanSeconds 的待处理记录（避开 webhook 洪峰），走 idx_sri_status_created */
    public function pendingAged(int $olderThanSeconds, int $limit): array
    {
        $this->clearStates();
        return $this->model->find([
            'status' => IngestService::STATUS_PENDING,
            'created_at' => ['<=' => time() - max(1, $olderThanSeconds)],
        ], ['id' => 1], 1, $limit);
    }

    public function readById(int $id): array
    {
        $this->clearStates();
        return $this->model->read(['id' => $id]);
    }

    /** @return int 受影响行数 */
    public function updateStatus(int $id, int $status, string $note = ''): int
    {
        $this->clearStates();
        return $this->model->update(['id' => $id], ['status' => $status, 'error_note' => mb_substr($note, 0, 255, 'UTF-8')]);
    }

    /** AI 预填数据落库（JSON）：人审/无联系方式记录的转化表单自动预填用 */
    public function updateAiExtract(int $id, array $data): int
    {
        $this->clearStates();
        return $this->model->update(['id' => $id],
            ['ai_extract' => json_encode($data, JSON_UNESCAPED_UNICODE)]);
    }

    /** 同作者 $since 之后创建的记录数上限检查（防刷限频，行数少无需 COUNT） */
    public function findByAuthorSince(int $telegramId, int $since, int $limit = 60): array
    {
        $this->clearStates();
        return $this->model->find(['original_author_tg_id' => $telegramId, 'created_at' => ['>=' => $since]], ['id' => -1], 1, $limit);
    }
}

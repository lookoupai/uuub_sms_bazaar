<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Jobs;

use Framework\Core\Container;
use Plugins\uub_sms_bazaar\Services\IngestPipelineService;

/**
 * 采集 AI 流水线一次性任务：/post 落库后异步执行（调度器驱动，失败自动重试）。
 * 预算耗尽/hub 未启用时流水线返回 manual（记录保持 pending），不重试不报错。
 */
final class IngestPipelineJob implements \Framework\Scheduler\Interfaces\JobInterface
{
    /** @var Container */
    private $container;

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    public function handle(int $ingestId = 0): array
    {
        if ($ingestId <= 0) {
            return ['status' => 'skipped', 'reason' => 'invalid_ingest_id'];
        }
        $result = $this->container->get(IngestPipelineService::class)->process($ingestId);
        return ['status' => (string)$result['status'], 'ingestId' => $ingestId] + $result;
    }
}

<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Services;

use Framework\Core\Container;
use Framework\Core\Traits\StatefulTrait;
use Framework\Exception\BusinessException;
use Plugins\uub_sms_bazaar\Support\ContentFingerprint;

/**
 * 评价业务（Phase 3）：提交评价 + 互动门槛 + 信誉聚合。
 * 门槛定义：评价者与被评货源之间存在已验证互动（台账 demand_match 事件中
 * 出现该货源指纹 → 评价者的需求曾匹配到此货源），未验证的评价标记 verified_trade=0。
 * 禁止自评；同人对同一目标+货源仅一次（唯一键）。
 */
final class ReviewService
{
    use StatefulTrait;

    /** @var SmsReviewService */
    private $review;

    /** @var SmsReputationService */
    private $reputation;

    /** @var SmsNotifyLedgerService */
    private $ledger;

    /** @var SmsListingService */
    private $listing;

    /** @var SmsTgBindingService */
    private $binding;

    /** @var \App\Services\Auth\UserService */
    private $userService;

    public function __construct(Container $container)
    {
        $this->review = $container->get(SmsReviewService::class);
        $this->reputation = $container->get(SmsReputationService::class);
        $this->ledger = $container->get(SmsNotifyLedgerService::class);
        $this->listing = $container->get(SmsListingService::class);
        $this->binding = $container->get(SmsTgBindingService::class);
        $this->userService = $container->get(\App\Services\Auth\UserService::class);
    }

    /**
     * 提交评价：货源详情页入口，评价对象 = 货源作者。
     *
     * @param array $auth TelegramAuthService::authenticate 结果
     * @param array $input listing_id / score(0好 1中 2差) / content
     *
     * @return array ['verified' => bool]
     */
    public function submitForListing(array $auth, array $input): array
    {
        $this->clearStates();
        $listingId = (int)($input['listing_id'] ?? 0);
        $row = $listingId > 0 ? $this->listing->readById($listingId) : [];
        if (!$row || (int)$row['status'] !== 1) {
            throw new BusinessException('uub_sms_listing_not_found', 7);
        }
        $score = (int)($input['score'] ?? -1);
        if (!in_array($score, [0, 1, 2], true)) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        $content = trim((string)($input['content'] ?? ''));
        if (mb_strlen($content, 'UTF-8') > 500) {
            throw new BusinessException('uub_sms_param_invalid', 7);
        }
        $fromUserId = (int)$auth['user']['id'];
        $fromTgId = (int)$auth['telegram_id'];
        $toUserId = (int)$row['user_id'];
        $toTgId = (int)$row['author_tg_id'];
        /* 禁止自评（同一个人：绑定关系或 tg 相同） */
        if ($toTgId > 0 && $toTgId === $fromTgId) {
            throw new BusinessException('uub_sms_review_self', 7);
        }
        if ($toUserId > 0 && $toUserId === $fromUserId) {
            throw new BusinessException('uub_sms_review_self', 7);
        }
        /* 互动门槛：台账中该评价者收到过含此货源指纹的匹配通知 */
        $verified = $this->ledger->hasSameFingerprint($fromUserId, $fromTgId, (string)$row['fingerprint'], 0);
        $now = time();
        try {
            $this->review->insert([
                'from_user_id' => $fromUserId,
                'to_user_id' => $toUserId,
                'to_tg_id' => $toTgId,
                'listing_id' => $listingId,
                'verified_trade' => $verified ? 1 : 0,
                'score' => $score,
                'content' => mb_substr($content, 0, 500, 'UTF-8'),
                'status' => 0,
                'created_at' => $now,
            ]);
        } catch (\Throwable $error) {
            /* 唯一键冲突：同人对同一目标+货源仅一次 */
            throw new BusinessException('uub_sms_review_duplicate', 7);
        }
        /* 信誉聚合挂在被评者 TG 身份（未绑定作者也有信誉） */
        if ($toTgId > 0) {
            $this->reputation->bump($toTgId, $toUserId, $score === 0);
        }
        return ['verified' => $verified];
    }

    /** 目标的信誉汇总 + 最近评价 */
    public function summaryFor(int $toUserId, int $toTgId): array
    {
        $this->clearStates();
        /* 目标可能只有 user_id（绑定后发布），先归一到 tg */
        $tgId = $toTgId;
        if ($tgId <= 0 && $toUserId > 0) {
            $binding = $this->binding->readByUserId($toUserId);
            $tgId = (int)($binding['telegram_id'] ?? 0);
        }
        $reputation = $tgId > 0 ? $this->reputation->readByTelegramId($tgId) : [];
        $reviews = [];
        foreach ($this->review->listForTarget($toUserId, $toTgId, 0, 5) as $row) {
            /* 评价人身份：真实用户名 → t.me 链接；自动账号（tg_ 前缀）→ 绑定 TG 身份 tg:// 链接 */
            $fromUser = (int)$row['from_user_id'] > 0 ? $this->userService->read((int)$row['from_user_id']) : [];
            $username = (string)($fromUser['username'] ?? '');
            $link = '';
            if ($username !== '' && strpos($username, 'tg_') !== 0) {
                $name = '@' . $username;
                $link = 'https://t.me/' . $username;
            } else {
                $binding = (int)$row['from_user_id'] > 0 ? $this->binding->readByUserId((int)$row['from_user_id']) : [];
                $fromTg = (int)($binding['telegram_id'] ?? 0);
                if ($fromTg > 0) {
                    $name = 'TG #' . $fromTg;
                    $link = 'tg://user?id=' . $fromTg;
                } else {
                    /* 匿名展示名留空，由前端语言字典回填（uub_sms_anonymous） */
                    $name = '';
                }
            }
            $reviews[] = [
                'name' => $name,
                'link' => $link,
                'score' => (int)$row['score'],
                'content' => (string)$row['content'],
                'verified' => (int)$row['verified_trade'],
                'listing_id' => (int)$row['listing_id'],
                'created_at' => (int)$row['created_at'],
            ];
        }
        return [
            'review_count' => (int)($reputation['review_count'] ?? 0),
            'good_count' => (int)($reputation['good_count'] ?? 0),
            'reviews' => $reviews,
        ];
    }
}

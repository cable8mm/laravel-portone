<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Events;

use Cable8mm\LaravelPortone\Models\Subscription;
use Carbon\CarbonInterface;

/**
 * 청구서 결제가 실패해 구독이 PAST_DUE가 되었다. nextRetryAt에 다시 결제한다.
 */
final class SubscriptionRenewalFailed extends SubscriptionEvent
{
    /**
     * @param  Subscription  $subscription  저장 뒤의 구독 기록
     * @param  int  $attempt  연속으로 실패한 청구서 결제 횟수(failed_attempts)
     * @param  CarbonInterface  $nextRetryAt  다시 결제할 시각(next_retry_at)
     */
    public function __construct(
        Subscription $subscription,
        public readonly int $attempt,
        public readonly CarbonInterface $nextRetryAt,
    ) {
        parent::__construct($subscription);
    }
}

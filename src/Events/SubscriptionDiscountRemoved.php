<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Events;

use Cable8mm\LaravelPortone\Models\Subscription;

/**
 * 구독에서 할인 적용(discountId와 appliesTo 종류) 1건이 제거되었다.
 */
final class SubscriptionDiscountRemoved extends SubscriptionEvent
{
    /**
     * @param  Subscription  $subscription  저장 뒤의 구독 기록
     * @param  string  $discountId  PortOne 할인 ID
     */
    public function __construct(
        Subscription $subscription,
        public readonly string $discountId,
    ) {
        parent::__construct($subscription);
    }
}

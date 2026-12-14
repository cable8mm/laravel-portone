<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Jobs;

use Cable8mm\LaravelPortone\SubscriptionOperations;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * PAST_DUE 구독 1건의 FAILED 청구서 결제를 PortOne에 다시 요청하는 큐 잡(EL-085, FR-180).
 *
 * portone:retry-subscriptions가 기록마다 하나씩 큐에 넣고, 애플리케이션의 큐 워커가 실행한다. PortOne의 오류 응답은
 * 결제 실패 한 번으로 세고 잡을 마친다. 설정 누락과 그 밖의 실패는 감싸지 않고 전파되어 큐가 다시 실행한다.
 */
class RetrySubscription implements ShouldQueue
{
    /**
     * @param  int  $subscriptionId  구독 기록의 키
     */
    public function __construct(
        public readonly int $subscriptionId,
    ) {}

    /**
     * 구독 1건의 재시도를 실행한다.
     */
    public function handle(SubscriptionOperations $subscriptions): void
    {
        $subscriptions->retry($this->subscriptionId);
    }
}

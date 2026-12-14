<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Console;

use Cable8mm\LaravelPortone\Jobs\RetrySubscription;
use Cable8mm\LaravelPortone\SubscriptionOperations;
use Illuminate\Console\Command;

/**
 * 재시도할 때가 된 PAST_DUE 구독마다 재시도 잡을 하나씩 큐에 넣는 명령(EL-084, FR-179). PortOne에 요청하지 않는다.
 *
 * 스케줄 등록은 애플리케이션이 한다.
 */
class RetrySubscriptionsCommand extends Command
{
    protected $signature = 'portone:retry-subscriptions';

    protected $description = 'Queue a retry of every PAST_DUE subscription whose retry is due';

    public function handle(SubscriptionOperations $subscriptions): int
    {
        $ids = $subscriptions->dueRetryIds();

        foreach ($ids as $subscriptionId) {
            dispatch(new RetrySubscription($subscriptionId));
        }

        $this->info(sprintf('Queued %d subscription retry job(s).', count($ids)));

        return self::SUCCESS;
    }
}

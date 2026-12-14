<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Console;

use Cable8mm\LaravelPortone\Events\PaymentEventSource;
use Cable8mm\LaravelPortone\SubscriptionOperations;
use Illuminate\Console\Command;
use Throwable;

/**
 * ENDED·EXPIRED가 아닌 구독 기록을 모두 PortOne에서 다시 읽는 명령(EL-097, FR-192). 전달되지 않은 웹훅을 위한 것이다.
 *
 * 한 기록이 실패해도 다음 기록을 계속하고, 하나라도 실패했으면 실패 코드로 끝난다. 스케줄 등록은 애플리케이션이 한다.
 */
class SyncSubscriptionsCommand extends Command
{
    protected $signature = 'portone:sync-subscriptions';

    protected $description = 'Re-read every subscription that is not ENDED or EXPIRED from PortOne';

    public function handle(SubscriptionOperations $subscriptions): int
    {
        $failed = 0;
        $ids = $subscriptions->syncableIds();

        foreach ($ids as $subscriptionId) {
            try {
                $subscriptions->sync($subscriptionId, PaymentEventSource::Subscription);
            } catch (Throwable $exception) {
                $failed++;
                $this->error(sprintf('Subscription %d failed to sync: %s', $subscriptionId, $exception::class));
                report($exception);
            }
        }

        $this->info(sprintf('Synced %d subscription(s), %d failed.', count($ids) - $failed, $failed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}

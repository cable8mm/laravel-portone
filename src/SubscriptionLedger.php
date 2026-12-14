<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone;

use Cable8mm\LaravelPortone\Models\Subscription;
use Cable8mm\LaravelPortone\Models\SubscriptionItem;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\DB;

/**
 * 구독 기록과 구독 항목 기록의 저장소(CMP-32). 판단하지 않고, PortOne을 호출하지 않으며, 기록을 지우지 않는다(FR-144).
 *
 * @phpstan-import-type Snapshot from SubscriptionLifecycle
 */
class SubscriptionLedger
{
    /**
     * 이 모델의 구독 기록 관계(최신순)를 반환한다.
     *
     * @template TBillable of Model
     *
     * @param  TBillable  $billable  조회할 Billable 모델
     * @return MorphMany<Subscription, TBillable> 생성일 내림차순 구독 기록 관계
     */
    public function subscriptions(Model $billable): MorphMany
    {
        return $billable->morphMany(Subscription::class, 'billable')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * PortOne 구독을 거울처럼 담을 구독 기록을 INCOMPLETE로 만든다. 나머지 필드는 구독 동기화가 채운다(FR-170).
     *
     * @param  Model  $billable  구독을 소유할 Billable 모델
     * @param  string  $portoneSubscriptionId  PortOne 구독 ID
     * @param  string  $name  구독 이름
     * @param  string|null  $registrationSecret  preRegisterSubscription의 registrationSecret(암호화해 저장)
     */
    public function create(Model $billable, string $portoneSubscriptionId, string $name, #[\SensitiveParameter] ?string $registrationSecret = null): Subscription
    {
        $key = $billable->getKey();

        return Subscription::query()->create([
            'billable_type' => $billable->getMorphClass(),
            'billable_id' => is_int($key) || is_string($key) ? (string) $key : throw new \InvalidArgumentException('A Billable model must have a string or integer key.'),
            'portone_subscription_id' => $portoneSubscriptionId,
            'name' => $name,
            'status' => 'INCOMPLETE',
            'discounts' => [],
            'registration_secret' => $registrationSecret,
        ]);
    }

    /**
     * 키로 구독 기록을 찾는다.
     *
     * @param  int  $subscriptionId  구독 기록의 키
     */
    public function find(int $subscriptionId): ?Subscription
    {
        return Subscription::query()->find($subscriptionId);
    }

    /**
     * PortOne 구독 ID로 구독 기록을 찾는다(RD-55).
     *
     * @param  string  $portoneSubscriptionId  PortOne 구독 ID
     */
    public function findByPortOneId(string $portoneSubscriptionId): ?Subscription
    {
        return Subscription::query()->where('portone_subscription_id', $portoneSubscriptionId)->first();
    }

    /**
     * 재시도할 때가 된(PAST_DUE이고 next_retry_at이 지금보다 늦지 않은) 구독 기록의 키를 모든 Billable 모델에서
     * 고른다(FR-179, RD-50).
     *
     * @return list<int> 키 오름차순
     */
    public function dueRetryIds(): array
    {
        return array_values(Subscription::query()
            ->where('status', 'PAST_DUE')
            ->whereNotNull('next_retry_at')
            ->where('next_retry_at', '<=', now())
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * ENDED·EXPIRED가 아닌 구독 기록의 키를 모든 Billable 모델에서 고른다(RD-50). portone:sync-subscriptions 전용이다.
     *
     * @return list<int> 키 오름차순
     */
    public function syncableIds(): array
    {
        return array_values(Subscription::query()
            ->whereNotIn('status', ['ENDED', 'EXPIRED'])
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * 트랜잭션 안에서 구독 기록의 행 잠금을 잡고 다시 읽은 기록으로 연산을 실행한다.
     *
     * @template TResult
     *
     * @param  int  $subscriptionId  구독 기록의 키
     * @param  Closure(Subscription): TResult  $operation  잠근 기록에 대한 연산
     * @return TResult
     */
    public function write(int $subscriptionId, Closure $operation): mixed
    {
        return DB::transaction(fn (): mixed => $operation(
            Subscription::query()->whereKey($subscriptionId)->lockForUpdate()->firstOrFail(),
        ));
    }

    /**
     * 구독 기록의 값을 저장하고 현재 구독 항목 기록을 PortOne 항목에 맞춘다(FR-172).
     *
     * 상품과 수량이 같은 현재 기록은 그대로 두고, 짝이 없는 현재 기록은 removed_at을 적어 남기며,
     * 짝이 없는 PortOne 항목은 새 기록으로 만든다. 기록은 지우지 않는다(FR-144).
     *
     * @param  Subscription  $subscription  잠근 구독 기록
     * @param  array<string, mixed>  $values  저장할 값
     * @param  list<array{product_id: string, quantity: int}>  $items  PortOne 구독 항목
     */
    public function save(Subscription $subscription, array $values, array $items): void
    {
        $subscription->forceFill($values)->save();

        $unmatched = $this->currentItems($subscription)->keyBy('id');
        $added = [];

        foreach ($items as $item) {
            $match = $unmatched->first(static fn (SubscriptionItem $record): bool => $record->product_id === $item['product_id'] && $record->quantity === $item['quantity']);

            if ($match === null) {
                $added[] = $item;
            } else {
                $unmatched->forget($match->id);
            }
        }

        if ($unmatched->isNotEmpty()) {
            SubscriptionItem::query()->whereKey($unmatched->keys()->all())->update(['removed_at' => now()]);
        }

        foreach ($added as $item) {
            SubscriptionItem::query()->create(['subscription_id' => $subscription->id, ...$item]);
        }

        $subscription->unsetRelation('items');
        $subscription->unsetRelation('itemHistory');
    }

    /**
     * 구독 이벤트 판단(FR-174)에 쓰는 기록의 스냅숏.
     *
     * @param  Subscription  $subscription  구독 기록
     * @return Snapshot
     */
    public function snapshot(Subscription $subscription): array
    {
        return [
            'status' => $subscription->status,
            'ends_at' => $subscription->ends_at?->getTimestamp(),
            'items' => array_values($this->currentItems($subscription)
                ->sortBy([['product_id', 'asc'], ['quantity', 'asc']])
                ->map(static fn (SubscriptionItem $item): array => ['product_id' => $item->product_id, 'quantity' => $item->quantity])
                ->all()),
            'send_invoice_email' => $subscription->send_invoice_email,
            'discounts' => $subscription->discounts,
        ];
    }

    /**
     * 구독 기록의 현재 구독 항목 기록(removed_at이 null), 키 오름차순.
     *
     * @param  Subscription  $subscription  구독 기록
     * @return Collection<int, SubscriptionItem>
     */
    private function currentItems(Subscription $subscription): Collection
    {
        return SubscriptionItem::query()
            ->where('subscription_id', $subscription->id)
            ->whereNull('removed_at')
            ->orderBy('id')
            ->get();
    }
}

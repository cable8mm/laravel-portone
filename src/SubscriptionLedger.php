<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone;

use Cable8mm\LaravelPortone\Models\Subscription;
use Cable8mm\LaravelPortone\Models\SubscriptionItem;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\DB;

/**
 * 구독 기록과 구독 항목 기록의 저장소(CMP-32). 판단하지 않고, PortOne을 호출하지 않으며, 기록을 지우지 않는다.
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
     * 키로 구독 기록을 찾는다.
     *
     * @param  int  $subscriptionId  구독 기록의 키
     */
    public function find(int $subscriptionId): ?Subscription
    {
        return Subscription::query()->find($subscriptionId);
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
     * 구독 기록의 값을 저장하고 구독 항목 기록을 주어진 항목으로 바꾼다. 같은 위치의 항목 기록은 고쳐 쓴다.
     *
     * @param  Subscription  $subscription  잠근 구독 기록
     * @param  array<string, mixed>  $values  저장할 값
     * @param  list<array{product_id: string, quantity: int}>  $items  PortOne 구독 항목
     */
    public function save(Subscription $subscription, array $values, array $items): void
    {
        $subscription->forceFill($values)->save();

        $existing = SubscriptionItem::query()->where('subscription_id', $subscription->id)->orderBy('id')->get()->values();

        foreach ($items as $index => $item) {
            $record = $existing->get($index);

            if ($record === null) {
                SubscriptionItem::query()->create(['subscription_id' => $subscription->id, ...$item]);
            } elseif ($record->product_id !== $item['product_id'] || $record->quantity !== $item['quantity']) {
                $record->forceFill($item)->save();
            }
        }

        // FR-172 replaces the items with the PortOne items, so an item PortOne no longer has is removed.
        $surplus = $existing->slice(count($items))->pluck('id')->all();

        if ($surplus !== []) {
            SubscriptionItem::query()->whereKey($surplus)->delete();
        }

        $subscription->unsetRelation('items');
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
            'items' => array_values(SubscriptionItem::query()
                ->where('subscription_id', $subscription->id)
                ->orderBy('id')
                ->get()
                ->map(static fn (SubscriptionItem $item): array => ['product_id' => $item->product_id, 'quantity' => $item->quantity])
                ->all()),
            'send_invoice_email' => $subscription->send_invoice_email,
            'discounts' => $subscription->discounts,
        ];
    }
}

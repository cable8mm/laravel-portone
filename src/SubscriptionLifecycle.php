<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone;

use Cable8mm\LaravelPortone\Events\SubscriptionCancelled;
use Cable8mm\LaravelPortone\Events\SubscriptionDiscountApplied;
use Cable8mm\LaravelPortone\Events\SubscriptionDiscountRemoved;
use Cable8mm\LaravelPortone\Events\SubscriptionEnded;
use Cable8mm\LaravelPortone\Events\SubscriptionEvent;
use Cable8mm\LaravelPortone\Events\SubscriptionPaused;
use Cable8mm\LaravelPortone\Events\SubscriptionResumed;
use Cable8mm\LaravelPortone\Events\SubscriptionStarted;
use Cable8mm\LaravelPortone\Events\SubscriptionUnpaused;
use Cable8mm\LaravelPortone\Events\SubscriptionUpdated;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * 구독 기록의 순수 판단 모음(CMP-24). 저장·시계·PortOne을 다루지 않는다.
 *
 * @phpstan-type Snapshot array{status: string, ends_at: int|null, items: list<array{product_id: string, quantity: int}>, send_invoice_email: bool, discounts: list<array{discountId: string, appliesTo: array<string, mixed>, duration: array<string, mixed>, status: string|null, remainingCount: int|null}>}
 * @phpstan-type Mirror array{values: array<string, mixed>, items: list<array{product_id: string, quantity: int}>}
 * @phpstan-type EventName array{0: class-string<SubscriptionEvent>, 1?: string}
 */
class SubscriptionLifecycle
{
    /** PortOne endDate가 뜻하는 날의 시간대(T-057: 그날 Asia/Seoul 0시에 끝난다) */
    private const END_DATE_TIMEZONE = 'Asia/Seoul';

    /**
     * PortOne 구독 상태를 구독 기록 상태로 바꾼다(FR-173).
     *
     * @param  string  $portoneStatus  PortOne 구독 status
     * @param  string  $recordStatus  지금 구독 기록의 status
     * @param  bool  $failedInvoiceSet  failed_invoice_id가 있는지(실패 청구서 단계 뒤의 값)
     */
    public function status(string $portoneStatus, string $recordStatus, bool $failedInvoiceSet): string
    {
        return match ($portoneStatus) {
            'ENDED' => $recordStatus === 'EXPIRED' ? 'EXPIRED' : 'ENDED',
            'PAUSED' => 'PAUSED',
            'INCOMPLETE' => 'INCOMPLETE',
            'ACTIVE' => $failedInvoiceSet ? 'PAST_DUE' : 'ACTIVE',
            default => throw new \UnexpectedValueException('Unknown PortOne subscription status.'),
        };
    }

    /**
     * PortOne 구독을 구독 기록의 거울 필드와 구독 항목으로 바꾼다(FR-172). status는 정하지 않는다.
     *
     * @param  array<string, mixed>  $subscription  getSubscription의 subscription
     * @return Mirror
     */
    public function mirror(array $subscription): array
    {
        $interval = $subscription['interval'] ?? null;
        $endDate = $subscription['endDate'] ?? null;

        return [
            'values' => [
                'interval' => is_array($interval) && isset($interval['count'], $interval['unit'])
                    && is_int($interval['count']) && is_string($interval['unit'])
                    ? $interval['count'].' '.$interval['unit']
                    : null,
                'ends_at' => is_string($endDate) && $endDate !== ''
                    ? CarbonImmutable::parse($endDate, self::END_DATE_TIMEZONE)->startOfDay()->setTimezone(date_default_timezone_get())
                    : null,
                'next_billing_at' => $this->instant($subscription['nextBillingAt'] ?? null),
                'last_billed_at' => $this->instant($subscription['lastBilledAt'] ?? null),
                'send_invoice_email' => ($subscription['sendInvoiceEmail'] ?? false) === true,
                'discounts' => $this->discounts($subscription['discounts'] ?? []),
                'end_reason' => is_string($subscription['endReason'] ?? null) ? $subscription['endReason'] : null,
                'ended_at' => $this->instant($subscription['endedAt'] ?? null),
            ],
            'items' => $this->items($subscription['items'] ?? []),
        ];
    }

    /**
     * 저장 전후 스냅숏의 차이에서 보낼 구독 이벤트를 정한다(FR-174). 바뀐 것이 없으면 빈 목록이다.
     *
     * 구독 동기화가 쓰므로 next_billing_at의 변화(EL-109가 아닌)로는 SubscriptionUpdated를 보내지 않는다.
     * 할인 적용은 discountId와 appliesTo 종류로 구별하며, status·remainingCount의 변화로는 보내지 않는다.
     *
     * @param  Snapshot  $before  저장 전
     * @param  Snapshot  $after  저장 뒤
     * @return list<EventName>
     */
    public function events(array $before, array $after): array
    {
        $events = [];

        if ($after['status'] === 'ACTIVE' && $before['status'] === 'INCOMPLETE') {
            $events[] = [SubscriptionStarted::class];
        }

        if ($after['status'] === 'PAUSED' && $before['status'] !== 'PAUSED') {
            $events[] = [SubscriptionPaused::class];
        }

        if ($after['status'] === 'ACTIVE' && $before['status'] === 'PAUSED') {
            $events[] = [SubscriptionUnpaused::class];
        }

        if ($before['ends_at'] === null && $after['ends_at'] !== null) {
            $events[] = [SubscriptionCancelled::class];
        }

        if ($before['ends_at'] !== null && $after['ends_at'] === null) {
            $events[] = [SubscriptionResumed::class];
        }

        if ($after['status'] === 'ENDED' && $before['status'] !== 'ENDED') {
            $events[] = [SubscriptionEnded::class];
        }

        // A record without items has never been mirrored: its first sync fills it in as part of its creation, so the
        // items, the invoice email setting, and the discounts it gets then are not changes (FR-170, FR-190).
        if ($before['items'] === []) {
            return $events;
        }

        if ($before['items'] !== $after['items'] || $before['send_invoice_email'] !== $after['send_invoice_email']) {
            $events[] = [SubscriptionUpdated::class];
        }

        $beforeApplications = $this->applications($before['discounts']);
        $afterApplications = $this->applications($after['discounts']);

        foreach (array_diff_key($afterApplications, $beforeApplications) as $discountId) {
            $events[] = [SubscriptionDiscountApplied::class, $discountId];
        }

        foreach (array_diff_key($beforeApplications, $afterApplications) as $discountId) {
            $events[] = [SubscriptionDiscountRemoved::class, $discountId];
        }

        return $events;
    }

    /**
     * 청구서 결제가 failed_attempts번째로 실패했을 때 다음 재시도 시각을 정한다(FR-177, EL-058). 재시도 대기 목록의
     * 항목 수를 넘으면 null(만료)이다.
     *
     * @param  int  $failedAttempts  이번 실패를 더한 실패 횟수(1부터)
     * @param  CarbonInterface  $now  현재 시각
     */
    public function nextRetryAt(int $failedAttempts, CarbonInterface $now): ?CarbonInterface
    {
        $days = $this->retryDays()[$failedAttempts - 1] ?? null;

        return $days === null ? null : CarbonImmutable::instance($now)->addDays($days);
    }

    /**
     * subscription_retry_after(EL-058)의 대기 일수 목록. 쉼표로 나눈 정수이며, 정수가 아닌 항목은 건너뛴다.
     *
     * @return list<int>
     */
    private function retryDays(): array
    {
        $value = config('portone.subscription_retry_after');
        $days = [];

        foreach (explode(',', is_string($value) && $value !== '' ? $value : '1,3,5') as $entry) {
            $entry = trim($entry);

            if (preg_match('/^\d+$/', $entry) === 1) {
                $days[] = (int) $entry;
            }
        }

        return $days;
    }

    /**
     * 할인 적용을 "discountId appliesTo종류" 키로 모은다.
     *
     * @param  list<array{discountId: string, appliesTo: array<string, mixed>}>  $discounts
     * @return array<string, string> 키 => discountId
     */
    private function applications(array $discounts): array
    {
        $applications = [];

        foreach ($discounts as $discount) {
            $type = $discount['appliesTo']['type'] ?? '';
            $applications[$discount['discountId'].' '.(is_string($type) ? $type : '')] = $discount['discountId'];
        }

        return $applications;
    }

    /**
     * @return list<array{discountId: string, appliesTo: array<string, mixed>, duration: array<string, mixed>, status: string|null, remainingCount: int|null}>
     */
    private function discounts(mixed $discounts): array
    {
        $result = [];

        foreach (is_array($discounts) ? $discounts : [] as $discount) {
            if (! is_array($discount) || ! is_string($discount['discountId'] ?? null)) {
                continue;
            }

            $appliesTo = $discount['appliesTo'] ?? [];
            $duration = $discount['duration'] ?? [];
            $result[] = [
                'discountId' => $discount['discountId'],
                'appliesTo' => is_array($appliesTo) ? $appliesTo : [],
                'duration' => is_array($duration) ? $duration : [],
                'status' => is_string($discount['status'] ?? null) ? $discount['status'] : null,
                'remainingCount' => is_int($discount['remainingCount'] ?? null) ? $discount['remainingCount'] : null,
            ];
        }

        return $result;
    }

    /**
     * @return list<array{product_id: string, quantity: int}>
     */
    private function items(mixed $items): array
    {
        $result = [];

        foreach (is_array($items) ? $items : [] as $item) {
            if (is_array($item) && is_string($item['productId'] ?? null) && is_int($item['quantity'] ?? null)) {
                $result[] = ['product_id' => $item['productId'], 'quantity' => $item['quantity']];
            }
        }

        return $result;
    }

    private function instant(mixed $value): ?CarbonInterface
    {
        // Eloquent stores a date as formatted, without converting its timezone, so convert to the application's timezone first.
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value)->setTimezone(date_default_timezone_get()) : null;
    }
}

<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone;

use Cable8mm\LaravelPortone\Events\PaymentEventSource;
use Cable8mm\LaravelPortone\Events\SubscriptionEvent;
use Cable8mm\LaravelPortone\Events\SubscriptionExpired;
use Cable8mm\LaravelPortone\Events\SubscriptionRenewalFailed;
use Cable8mm\LaravelPortone\Events\SubscriptionRenewed;
use Cable8mm\LaravelPortone\Exceptions\AmountMismatchException;
use Cable8mm\LaravelPortone\Exceptions\ConfigurationException;
use Cable8mm\LaravelPortone\Exceptions\InvalidBillingKeyException;
use Cable8mm\LaravelPortone\Exceptions\InvalidCouponException;
use Cable8mm\LaravelPortone\Exceptions\InvalidSubscriptionStatusException;
use Cable8mm\LaravelPortone\Exceptions\PaymentNotFoundException;
use Cable8mm\LaravelPortone\Exceptions\PaymentNotPaidException;
use Cable8mm\LaravelPortone\Models\BillingKey;
use Cable8mm\LaravelPortone\Models\Subscription;
use Cable8mm\PortonePhp\Exception\PortOneException;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Cache;

/**
 * 구독 흐름을 조율하는 서비스(CMP-25). 구독 시작(SF-19), 구독 동기화(SF-17), 구독·청구서·고객 웹훅(SF-18),
 * 실패한 청구서의 재시도(SF-21)를 맡는다.
 *
 * PortOne 요청은 SubscriptionGateway로, 결제 레코드는 PaymentOperations로, 판단은 SubscriptionLifecycle로, 저장은
 * SubscriptionLedger로, 이벤트는 EventDispatcher로 넘긴다. 구독 기록의 배타 접근은 애플리케이션 캐시의 원자적 잠금이며
 * (RD-58), 각 저장은 그 잠금 안에서 행 잠금을 잡고 다시 읽은 기록에 대해 한다.
 */
class SubscriptionOperations
{
    /** 잠금이 저절로 풀리기까지의 초(작업이 중단되었을 때). */
    private const LOCK_SECONDS = 300;

    /** 다른 작업이 잡은 잠금을 기다리는 최대 초. */
    private const LOCK_WAIT_SECONDS = 120;

    /** 할인 사용 기한(redeemBy)을 비교하는 날짜의 시간대. */
    private const PORTONE_TIMEZONE = 'Asia/Seoul';

    /** 끝나지 않은 구독 기록의 상태(ENDED·EXPIRED가 아닌 상태). */
    private const OPEN = ['INCOMPLETE', 'ACTIVE', 'PAST_DUE', 'PAUSED'];

    public function __construct(
        private readonly SubscriptionGateway $gateway,
        private readonly SubscriptionLedger $subscriptions,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly PaymentOperations $payments,
        private readonly EventDispatcher $events,
        private readonly BillingKeyRegistry $billingKeys,
        private readonly CustomerRegistry $customers,
    ) {}

    /**
     * 이 모델의 구독 기록 관계(최신순)를 반환한다.
     *
     * @template TBillable of Model
     *
     * @param  TBillable  $billable  조회할 Billable 모델
     * @return MorphMany<Subscription, TBillable>
     */
    public function subscriptions(Model $billable): MorphMany
    {
        return $this->subscriptions->subscriptions($billable);
    }

    /**
     * 빌링키를 PortOne 구독 고객에 등록하고 구독을 시작한다(FR-168 to FR-171, SF-19).
     *
     * 이름·항목·빌링키·쿠폰을 모두 확인한 뒤에야 PortOne에 쓰는 요청을 보낸다. createSubscription이 성공한 뒤의 단계가
     * 실패해도 PortOne 구독과 구독 기록은 남고, 나중의 웹훅이나 portone:sync-subscriptions가 기록을 채운다(FR-171).
     *
     * @param  Model  $billable  구독을 소유할 Billable 모델
     * @param  string  $issueId  이 모델의 ISSUED 빌링키 기록의 Issue ID
     * @param  string  $name  구독 이름(빈 문자열 불가)
     * @param  array<array-key, mixed>  $items  상품 ID => 수량, 또는 키 없는 상품 ID(수량 1)
     * @param  array<array-key, mixed>  $coupons  Coupon 목록
     * @param  bool|null  $sendInvoiceEmail  PortOne 청구서 이메일 발송 여부, null이면 PortOne 기본값
     * @return Subscription 동기화한 구독 기록
     *
     * @throws \InvalidArgumentException 이름이 비었거나, 항목이 없거나, 수량이 1보다 작거나, 쿠폰이 Coupon이 아닐 때(요청 없음)
     * @throws InvalidBillingKeyException 빌링키 기록이 이 모델의 ISSUED 기록이 아닐 때(요청 없음)
     * @throws InvalidCouponException 쿠폰의 할인이 없거나, 보관되었거나, 사용 기한이 지났을 때(쓰는 요청 없음)
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function subscribe(Model $billable, string $issueId, string $name, array $items, array $coupons, ?bool $sendInvoiceEmail): Subscription
    {
        $items = $this->items($name, $items);
        $coupons = $this->coupons($coupons);

        [$billingKeyId, $billingKey] = $this->billingKeys->withExclusiveAccess($billable, $issueId, function (?BillingKey $record): array {
            $billingKey = $record?->status === 'ISSUED' ? $this->billingKeys->plainKey($record) : null;

            if ($record === null || $billingKey === null) {
                throw new InvalidBillingKeyException('The billing key is not an issued billing key of this Billable model.');
            }

            return [$record->id, $billingKey];
        });

        // ERR-028: without the API Secret no request is sent and no Customer record is created.
        $this->gateway->assertConfigured();

        foreach ($coupons as $coupon) {
            $this->assertRedeemable($coupon);
        }

        $customerId = $this->customers->ensureId($billable);
        $this->gateway->createSubscriptionCustomer($customerId, $this->customerName($billable, $customerId), $this->customerEmail($billable), $billingKey);
        $this->customers->setSubscriptionBillingKey($billable, $billingKeyId);

        $remote = $this->gateway->createSubscription(
            $customerId,
            $items,
            array_map(static fn (Coupon $coupon): array => $coupon->toPortOne(), $coupons),
            $sendInvoiceEmail,
        );
        $portoneSubscriptionId = $remote['id'] ?? null;

        if (! is_string($portoneSubscriptionId) || $portoneSubscriptionId === '') {
            throw new \UnexpectedValueException('PortOne created a subscription without an id.');
        }

        $record = $this->subscriptions->create($billable, $portoneSubscriptionId, $name);

        return $this->sync($record->id, PaymentEventSource::Subscription);
    }

    /**
     * 결제수단 등록 전의 PortOne 구독을 만들고 INCOMPLETE 구독 기록을 돌려준다(EL-103, FR-190, SF-19). 결제수단은
     * Payer가 브라우저 구독 등록 SDK로 등록하며, 그 뒤 웹훅이 기록을 ACTIVE로 만든다(FLOW-009).
     *
     * @param  array<array-key, mixed>  $items  상품 ID => 수량, 또는 키 없는 상품 ID(수량 1)
     * @param  array<array-key, mixed>  $coupons  Coupon 목록
     *
     * @throws \InvalidArgumentException 이름이 비었거나, 항목이 없거나, 수량이 1보다 작을 때(요청 없음)
     * @throws InvalidCouponException 쿠폰의 할인이 없거나, 보관되었거나, 사용 기한이 지났을 때(쓰는 요청 없음)
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function preRegister(Model $billable, string $name, array $items, array $coupons, ?bool $sendInvoiceEmail): Subscription
    {
        $items = $this->items($name, $items);
        $coupons = $this->coupons($coupons);
        $this->gateway->assertConfigured();

        foreach ($coupons as $coupon) {
            $this->assertRedeemable($coupon);
        }

        $customerId = $this->customers->ensureId($billable);
        $email = $this->customerEmail($billable);
        $customer = ['id' => $customerId, 'name' => $this->customerName($billable, $customerId)] + ($email === null ? [] : ['email' => $email]);

        $remote = $this->gateway->preRegisterSubscription(
            $customer,
            $items,
            array_map(static fn (Coupon $coupon): array => $coupon->toPortOne(), $coupons),
            $sendInvoiceEmail,
        );
        $portoneSubscriptionId = $remote['subscription']['id'] ?? null;

        if (! is_string($portoneSubscriptionId) || $portoneSubscriptionId === '') {
            throw new \UnexpectedValueException('PortOne pre-registered a subscription without an id.');
        }

        $record = $this->subscriptions->create($billable, $portoneSubscriptionId, $name, $remote['registrationSecret']);

        return $this->sync($record->id, PaymentEventSource::Subscription);
    }

    /**
     * 브라우저 구독 등록 SDK에 넘길 값을 요청 없이 돌려준다(EL-104, FR-191).
     *
     * @return array{storeId: string, channelKey: string, subscriptionId: string, registrationSecret: string}
     *
     * @throws InvalidSubscriptionStatusException EL-103으로 만든 INCOMPLETE 기록이 아닐 때
     * @throws ConfigurationException store_id나 billing_channel_key가 설정되지 않았을 때
     */
    public function registrationParameters(Subscription $subscription): array
    {
        $secret = $subscription->status === 'INCOMPLETE' ? $subscription->registration_secret : null;

        if ($secret === null || $secret === '') {
            throw new InvalidSubscriptionStatusException('Only an INCOMPLETE pre-registered subscription has registration parameters.');
        }

        $storeId = config('portone.store_id');
        $channelKey = config('portone.billing_channel_key');

        if (! is_string($storeId) || $storeId === '' || ! is_string($channelKey) || $channelKey === '') {
            throw new ConfigurationException('PORTONE_STORE_ID and PORTONE_BILLING_CHANNEL_KEY must be set to register a subscription in the browser.');
        }

        return ['storeId' => $storeId, 'channelKey' => $channelKey, 'subscriptionId' => $subscription->portone_subscription_id, 'registrationSecret' => $secret];
    }

    /**
     * 현재 기간이 끝날 때 구독을 끝내도록 예약한다(EL-081, FR-181). endDate는 next_billing_at의 Asia/Seoul 날짜다.
     * 이미 예약되어 있으면 아무것도 바꾸지 않고 아무것도 보내지 않는다.
     *
     * @throws InvalidSubscriptionStatusException ACTIVE·PAST_DUE가 아닐 때(요청 없음)
     */
    public function cancel(Subscription $subscription): Subscription
    {
        return $this->change($subscription, ['ACTIVE', 'PAST_DUE'], function (Subscription $record): bool {
            if ($record->ends_at !== null) {
                return false;
            }

            $nextBillingAt = $record->next_billing_at ?? throw new InvalidSubscriptionStatusException('The subscription has no next billing time to end at.');
            $this->gateway->updateSubscription($record->portone_subscription_id, ['endDate' => $nextBillingAt->copy()->setTimezone(self::PORTONE_TIMEZONE)->toDateString()]);

            return true;
        });
    }

    /**
     * EL-081의 예약을 기간이 끝나기 전에 취소한다(EL-082, FR-182). PortOne에 endDate null을 보낸다.
     *
     * @throws InvalidSubscriptionStatusException ACTIVE·PAST_DUE가 아니거나 ends_at이 없거나 지났을 때(요청 없음)
     */
    public function resume(Subscription $subscription): Subscription
    {
        return $this->change($subscription, static fn (Subscription $record): bool => in_array($record->status, ['ACTIVE', 'PAST_DUE'], true) && $record->ends_at?->isFuture() === true, function (Subscription $record): bool {
            $this->gateway->updateSubscription($record->portone_subscription_id, ['endDate' => null]);

            return true;
        });
    }

    /**
     * 구독을 바로 끝낸다(EL-094, FR-183).
     *
     * @throws InvalidSubscriptionStatusException ENDED·EXPIRED일 때(요청 없음)
     */
    public function cancelNow(Subscription $subscription): Subscription
    {
        return $this->change($subscription, self::OPEN, function (Subscription $record): bool {
            $this->gateway->cancelSubscription($record->portone_subscription_id);

            return true;
        });
    }

    /**
     * 청구와 결제를 멈춘다(EL-095, FR-184).
     *
     * @throws InvalidSubscriptionStatusException ACTIVE가 아닐 때(요청 없음)
     */
    public function pause(Subscription $subscription): Subscription
    {
        return $this->change($subscription, ['ACTIVE'], function (Subscription $record): bool {
            $this->gateway->pauseSubscription($record->portone_subscription_id);

            return true;
        });
    }

    /**
     * EL-095를 되돌린다(EL-096, FR-184).
     *
     * @throws InvalidSubscriptionStatusException PAUSED가 아닐 때(요청 없음)
     */
    public function unpause(Subscription $subscription): Subscription
    {
        return $this->change($subscription, ['PAUSED'], function (Subscription $record): bool {
            $this->gateway->resumeSubscription($record->portone_subscription_id);

            return true;
        });
    }

    /**
     * 같은 Billable 모델의 다른 ISSUED 빌링키로 다음 결제부터 이 모델의 모든 구독을 결제한다(EL-083, FR-185).
     *
     * @throws InvalidSubscriptionStatusException ENDED·EXPIRED일 때(요청 없음)
     * @throws InvalidBillingKeyException 빌링키 기록이 이 모델의 ISSUED 기록이 아닐 때(요청 없음)
     */
    public function changeBillingKey(Subscription $subscription, string $issueId): Subscription
    {
        return $this->change($subscription, self::OPEN, function (Subscription $record) use ($issueId): bool {
            $billable = $record->billable()->first() ?? throw (new ModelNotFoundException)->setModel($record->billable_type, [$record->billable_id]);

            [$billingKeyId, $billingKey] = $this->billingKeys->withExclusiveAccess($billable, $issueId, function (?BillingKey $key): array {
                $plain = $key?->status === 'ISSUED' ? $this->billingKeys->plainKey($key) : null;

                if ($key === null || $plain === null) {
                    throw new InvalidBillingKeyException('The billing key is not an issued billing key of this Billable model.');
                }

                return [$key->id, $plain];
            });

            $customerId = $this->customers->ensureId($billable);
            $this->gateway->createSubscriptionCustomer($customerId, $this->customerName($billable, $customerId), $this->customerEmail($billable), $billingKey);
            $this->customers->setSubscriptionBillingKey($billable, $billingKeyId);

            return true;
        });
    }

    /**
     * 구독 항목을 통째로 바꾼다(EL-105, FR-186). $items는 subscribe()의 모양이다.
     *
     * @param  array<array-key, mixed>  $items  상품 ID => 수량, 또는 수량 1인 상품 ID 목록
     *
     * @throws \InvalidArgumentException 항목이 없거나 수량이 1보다 작을 때(요청 없음)
     * @throws InvalidSubscriptionStatusException ENDED·EXPIRED일 때(요청 없음)
     */
    public function swap(Subscription $subscription, array $items): Subscription
    {
        $list = $this->items($subscription->name, $items);

        return $this->change($subscription, self::OPEN, function (Subscription $record) use ($list): bool {
            $this->gateway->updateSubscription($record->portone_subscription_id, ['items' => $list]);

            return true;
        });
    }

    /**
     * 한 상품의 수량을 바꾼다(EL-106, FR-186).
     *
     * @throws \InvalidArgumentException 수량이 1보다 작거나 구독에 그 상품이 없을 때(요청 없음)
     * @throws InvalidSubscriptionStatusException ENDED·EXPIRED일 때(요청 없음)
     */
    public function updateQuantity(Subscription $subscription, string $productId, int $quantity): Subscription
    {
        return $this->changeItems($subscription, function (array $items) use ($productId, $quantity): array {
            if (! array_key_exists($productId, $items)) {
                throw new \InvalidArgumentException('The subscription has no item of this product.');
            }

            return [...$items, $productId => $quantity];
        });
    }

    /**
     * 항목을 더한다(EL-107, FR-186). 이미 있는 상품이면 그 수량에 더한다.
     *
     * @throws \InvalidArgumentException 수량이 1보다 작을 때(요청 없음)
     * @throws InvalidSubscriptionStatusException ENDED·EXPIRED일 때(요청 없음)
     */
    public function addProduct(Subscription $subscription, string $productId, int $quantity = 1): Subscription
    {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('A subscription item quantity must be at least 1.');
        }

        return $this->changeItems($subscription, static fn (array $items): array => [...$items, $productId => ($items[$productId] ?? 0) + $quantity]);
    }

    /**
     * 항목을 뺀다(EL-108, FR-186).
     *
     * @throws \InvalidArgumentException 구독에 그 상품이 없거나 마지막 항목일 때(요청 없음)
     * @throws InvalidSubscriptionStatusException ENDED·EXPIRED일 때(요청 없음)
     */
    public function removeProduct(Subscription $subscription, string $productId): Subscription
    {
        return $this->changeItems($subscription, function (array $items) use ($productId): array {
            if (! array_key_exists($productId, $items)) {
                throw new \InvalidArgumentException('The subscription has no item of this product.');
            }

            unset($items[$productId]);

            return $items;
        });
    }

    /**
     * 쿠폰을 붙인다(EL-098, FR-187). 할인을 먼저 확인한다(ERR-030).
     *
     * @throws InvalidSubscriptionStatusException ENDED·EXPIRED일 때(요청 없음)
     * @throws InvalidCouponException 쿠폰의 할인이 없거나, 보관되었거나, 사용 기한이 지났을 때(쓰는 요청 없음)
     */
    public function applyCoupon(Subscription $subscription, Coupon $coupon): Subscription
    {
        return $this->change($subscription, self::OPEN, function (Subscription $record) use ($coupon): bool {
            $this->assertRedeemable($coupon);
            $this->gateway->addSubscriptionDiscount($record->portone_subscription_id, $coupon->toPortOne());

            return true;
        });
    }

    /**
     * 할인의 모든 적용을 뗀다(EL-099, FR-187).
     *
     * @throws \InvalidArgumentException 할인 ID가 비었을 때(요청 없음)
     * @throws InvalidSubscriptionStatusException ENDED·EXPIRED일 때(요청 없음)
     */
    public function removeCoupon(Subscription $subscription, string $discountId): Subscription
    {
        if ($discountId === '') {
            throw new \InvalidArgumentException('A discount id must not be empty.');
        }

        return $this->change($subscription, self::OPEN, function (Subscription $record) use ($discountId): bool {
            $this->gateway->removeSubscriptionDiscount($record->portone_subscription_id, $discountId);

            return true;
        });
    }

    /**
     * 다음 청구일을 옮긴다(EL-109, FR-188). PortOne에는 그 날짜의 Asia/Seoul 날짜를 보낸다.
     *
     * @throws InvalidSubscriptionStatusException ACTIVE·PAST_DUE가 아닐 때(요청 없음)
     */
    public function changeBillingDate(Subscription $subscription, DateTimeInterface $date): Subscription
    {
        $nextBillingDate = CarbonImmutable::instance($date)->setTimezone(self::PORTONE_TIMEZONE)->toDateString();

        return $this->change($subscription, ['ACTIVE', 'PAST_DUE'], function (Subscription $record) use ($nextBillingDate): bool {
            $this->gateway->updateSubscription($record->portone_subscription_id, ['nextBillingDate' => $nextBillingDate]);

            return true;
        });
    }

    /**
     * PortOne 청구서 메일을 켜거나 끈다(EL-110, FR-189).
     *
     * @throws InvalidSubscriptionStatusException ENDED·EXPIRED일 때(요청 없음)
     */
    public function sendInvoiceEmails(Subscription $subscription, bool $send): Subscription
    {
        return $this->change($subscription, self::OPEN, function (Subscription $record) use ($send): bool {
            $this->gateway->updateSubscription($record->portone_subscription_id, ['sendInvoiceEmail' => $send]);

            return true;
        });
    }

    /**
     * 재시도할 때가 된 PAST_DUE 구독 기록의 키(FR-179).
     *
     * @return list<int>
     */
    public function dueRetryIds(): array
    {
        return $this->subscriptions->dueRetryIds();
    }

    /**
     * Subscription 웹훅: 그 PortOne 구독의 구독 기록을 동기화한다(FR-175). 기록이 없으면 아무것도 하지 않는다.
     *
     * @param  string  $portoneSubscriptionId  웹훅 data의 subscriptionId
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     * @throws PortOneException PortOne이 조회를 거절했을 때(원문 그대로)
     */
    public function applySubscriptionWebhook(string $portoneSubscriptionId): void
    {
        $record = $this->subscriptions->findByPortOneId($portoneSubscriptionId);

        if ($record !== null) {
            $this->sync($record->id, PaymentEventSource::Webhook);
        }
    }

    /**
     * Customer.PaymentMethodRevoked 웹훅: 그 고객 ID의 고객 기록에서 subscription_billing_key를 비운다(FR-175).
     *
     * @param  string  $customerId  웹훅 data의 customerId
     */
    public function applyPaymentMethodRevoked(string $customerId): void
    {
        $this->customers->clearSubscriptionBillingKey($customerId);
    }

    /**
     * Invoice 웹훅을 그 구독 기록에 적용한다(FR-176 to FR-178, SF-18). 기록이 없거나 알 수 없는 종류면 아무것도 하지
     * 않는다. 결제 이벤트의 source는 webhook이다.
     *
     * @param  string  $type  웹훅 종류(Invoice.Paid, Invoice.PaymentFailed, Invoice.Canceled, Invoice.Regenerated,
     *                        Invoice.PaymentRefunded)
     * @param  string  $invoiceId  웹훅 data의 invoiceId
     * @param  string  $portoneSubscriptionId  웹훅 data의 subscriptionId
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function applyInvoiceWebhook(string $type, string $invoiceId, string $portoneSubscriptionId): void
    {
        $record = $this->subscriptions->findByPortOneId($portoneSubscriptionId);

        if ($record === null) {
            return;
        }

        $this->withExclusiveAccess($record->id, function () use ($type, $invoiceId, $record): void {
            match ($type) {
                'Invoice.Paid' => $this->invoicePaid($record->id, $invoiceId),
                'Invoice.PaymentFailed' => $this->invoiceFailed($record->id, $invoiceId),
                'Invoice.Canceled' => $this->invoiceCanceled($record->id, $invoiceId),
                'Invoice.Regenerated' => $this->syncLocked($record->id, PaymentEventSource::Webhook),
                'Invoice.PaymentRefunded' => $this->invoiceRefunded($invoiceId),
                default => null,
            };
        });
    }

    /**
     * 재시도할 때가 된 PAST_DUE 구독의 FAILED 청구서 결제를 PortOne에 다시 요청한다(FR-180, SF-21).
     *
     * 실행 시점에 PAST_DUE가 아니거나 next_retry_at이 없거나 아직이면 아무것도 하지 않는다. 요청이 받아들여지면
     * next_retry_at을 비우고, 결과는 Invoice 웹훅으로 온다. PortOne이 오류 응답으로 거절하면 Invoice.PaymentFailed처럼
     * 실패 한 번으로 센다(FR-177).
     *
     * @param  int  $subscriptionId  구독 기록의 키
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(아무것도 바꾸지 않는다)
     * @throws PortOneException 오류 응답이 아닌 실패(네트워크 등)일 때(아무것도 바꾸지 않는다)
     */
    public function retry(int $subscriptionId): void
    {
        $this->withExclusiveAccess($subscriptionId, function () use ($subscriptionId): void {
            $record = $this->subscriptions->find($subscriptionId);
            $invoiceId = $record?->failed_invoice_id;

            if ($record === null || $record->status !== 'PAST_DUE' || $invoiceId === null || $record->next_retry_at === null || $record->next_retry_at->isAfter(now())) {
                return;
            }

            try {
                $this->gateway->retrySubscriptionInvoice($invoiceId);
            } catch (PortOneException $exception) {
                if ($exception->status === null) {
                    throw $exception;
                }

                $this->invoiceFailed($subscriptionId, $invoiceId);

                return;
            }

            $this->subscriptions->write($subscriptionId, function (Subscription $locked): void {
                $locked->forceFill(['next_retry_at' => null])->save();
            });
        });
    }

    /**
     * 동기화할(ENDED·EXPIRED가 아닌) 구독 기록의 키(FR-192).
     *
     * @return list<int>
     */
    public function syncableIds(): array
    {
        return $this->subscriptions->syncableIds();
    }

    /**
     * 구독 기록을 PortOne 구독으로 다시 읽어 덮어쓴다(FR-172 to FR-174, SF-17).
     *
     * failed_invoice_id의 청구서가 PAID면 그 결제 레코드를 확정하고 재시도 필드를 비운 뒤 상태를 정한다. 저장 뒤에는
     * 구독의 PAID 청구서 중 결제 ID의 PAID 결제 레코드가 없는 것마다 결제 레코드를 만들고 확정한다(RD-56).
     * PortOne이 결제 완료로 표시하지 않았거나 금액이 다른 청구서 결제는 그 결과만 남기고 나머지 동기화를 계속한다.
     *
     * @param  int  $subscriptionId  구독 기록의 키
     * @param  PaymentEventSource  $source  결제 이벤트의 source
     * @return Subscription 저장 뒤의 구독 기록
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(아무것도 바꾸지 않는다)
     * @throws PortOneException PortOne이 조회를 거절했을 때(아무것도 바꾸지 않는다)
     * @throws LockTimeoutException 다른 작업이 잡은 잠금이 풀리지 않을 때
     * @throws ModelNotFoundException 구독 기록이 없을 때
     */
    public function sync(int $subscriptionId, PaymentEventSource $source): Subscription
    {
        return $this->withExclusiveAccess($subscriptionId, fn (): Subscription => $this->syncLocked($subscriptionId, $source));
    }

    /**
     * sync()의 본문. 호출자가 구독 기록의 배타 접근을 잡고 있어야 한다.
     *
     * @param  int  $subscriptionId  구독 기록의 키
     * @param  PaymentEventSource  $source  결제 이벤트의 source
     */
    private function syncLocked(int $subscriptionId, PaymentEventSource $source): Subscription
    {
        $record = $this->subscriptions->find($subscriptionId) ?? throw (new ModelNotFoundException)->setModel(Subscription::class, [$subscriptionId]);
        $billable = $record->billable()->first() ?? throw (new ModelNotFoundException)->setModel($record->billable_type, [$record->billable_id]);

        $remote = $this->gateway->subscription($record->portone_subscription_id);
        $failedInvoicePaid = false;

        if ($record->failed_invoice_id !== null) {
            $invoice = $this->gateway->subscriptionInvoice($record->failed_invoice_id);

            if (($invoice['status'] ?? null) === 'PAID') {
                $this->completeInvoicePayment($billable, $record, $invoice, $source);
                $failedInvoicePaid = true;
            }
        }

        $invoices = $this->gateway->subscriptionInvoices($record->portone_subscription_id);
        $mirror = $this->lifecycle->mirror($remote);
        $status = is_string($remote['status'] ?? null) ? $remote['status'] : '';

        $saved = $this->subscriptions->write($subscriptionId, function (Subscription $locked) use ($mirror, $status, $failedInvoicePaid): Subscription {
            $before = $this->subscriptions->snapshot($locked);
            $values = $mirror['values'];

            if ($failedInvoicePaid) {
                $values += ['failed_invoice_id' => null, 'failed_attempts' => 0, 'next_retry_at' => null];
            }

            $values['status'] = $this->lifecycle->status($status, $locked->status, $failedInvoicePaid ? false : $locked->failed_invoice_id !== null);

            if ($values['status'] !== 'INCOMPLETE') {
                $values['registration_secret'] = null;
            }

            $this->subscriptions->save($locked, $values, $mirror['items']);

            foreach ($this->lifecycle->events($before, $this->subscriptions->snapshot($locked)) as $event) {
                $this->events->dispatchAfterCommit($this->event($locked, $event));
            }

            return $locked;
        });

        foreach ($invoices as $invoice) {
            $paymentId = $invoice['payment']['paymentId'] ?? null;

            if (($invoice['status'] ?? null) === 'PAID' && is_string($paymentId) && ! $this->payments->hasPaidRecord($paymentId)) {
                $this->completeInvoicePayment($billable, $saved, $invoice, $source);
            }
        }

        return $saved;
    }

    /**
     * 청구서의 결제에 FR-176의 결제 레코드 단계를 적용한다. 청구서에 결제가 없으면 아무것도 하지 않는다.
     *
     * PortOne이 결제 완료로 표시하지 않은 결제(T-057: 환불된 청구서 결제는 PAID 청구서에 남는다)와 금액이 다른 결제는
     * 그 결과를 남긴 채 넘어간다. 동기화가 한 청구서 때문에 매번 실패하지 않게 하기 위해서다.
     *
     * @param  array<string, mixed>  $invoice  PortOne 청구서
     */
    private function completeInvoicePayment(Model $billable, Subscription $subscription, array $invoice, PaymentEventSource $source): void
    {
        $paymentId = $invoice['payment']['paymentId'] ?? null;
        $amount = $invoice['totalAmount'] ?? null;

        if (! is_string($paymentId) || ! is_int($amount)) {
            return;
        }

        try {
            $this->payments->completeSubscriptionInvoicePayment($billable, $subscription->id, $subscription->name, $paymentId, $amount, $source);
        } catch (PaymentNotPaidException|AmountMismatchException) {
            // The record keeps the result; the next sync or the expiry check looks at it again.
        }
    }

    /**
     * @param  array{0: class-string<SubscriptionEvent>, 1?: string}  $event
     */
    private function event(Subscription $subscription, array $event): SubscriptionEvent
    {
        $class = $event[0];

        return isset($event[1]) ? new $class($subscription, $event[1]) : new $class($subscription);
    }

    /**
     * 구독 기록의 배타 접근 안에서 연산을 실행한다. 같은 구독의 다른 연산은 끝날 때까지 기다린다.
     *
     * @template TResult
     *
     * @param  int  $subscriptionId  구독 기록의 키
     * @param  Closure(): TResult  $operation  배타 접근 안에서 실행할 연산
     * @return TResult 연산이 반환한 값
     *
     * @throws LockTimeoutException 기다려도 잠금을 얻지 못했을 때
     */
    private function withExclusiveAccess(int $subscriptionId, Closure $operation): mixed
    {
        return Cache::lock('portone-subscription:'.$subscriptionId, self::LOCK_SECONDS)
            ->block(self::LOCK_WAIT_SECONDS, $operation);
    }

    /**
     * 구독 이름과 항목을 확인하고 PortOne 항목 목록으로 바꾼다(FR-168, ERR-029).
     *
     * @param  string  $name  구독 이름
     * @param  array<array-key, mixed>  $items  상품 ID => 수량, 또는 키 없는 상품 ID(수량 1)
     * @return list<array{productId: string, quantity: int}>
     *
     * @throws \InvalidArgumentException 이름이 비었거나, 항목이 없거나, 수량이 1보다 작거나, 항목 모양이 틀렸을 때
     */
    private function items(string $name, array $items): array
    {
        if ($name === '') {
            throw new \InvalidArgumentException('A subscription name must not be empty.');
        }

        if ($items === []) {
            throw new \InvalidArgumentException('A subscription must have at least one item.');
        }

        $list = [];

        foreach ($items as $key => $value) {
            [$productId, $quantity] = is_int($key) ? [$value, 1] : [$key, $value];

            if (! is_string($productId) || $productId === '' || ! is_int($quantity)) {
                throw new \InvalidArgumentException('Subscription items must map product ids to integer quantities.');
            }

            if ($quantity < 1) {
                throw new \InvalidArgumentException('A subscription item quantity must be at least 1.');
            }

            $list[] = ['productId' => $productId, 'quantity' => $quantity];
        }

        return $list;
    }

    /**
     * @param  array<array-key, mixed>  $coupons  Coupon 목록
     * @return list<Coupon>
     *
     * @throws \InvalidArgumentException Coupon이 아닌 값이 있을 때
     */
    private function coupons(array $coupons): array
    {
        $list = [];

        foreach ($coupons as $coupon) {
            if (! $coupon instanceof Coupon) {
                throw new \InvalidArgumentException('Coupons must be '.Coupon::class.' values.');
            }

            $list[] = $coupon;
        }

        return $list;
    }

    /**
     * 쿠폰의 할인을 PortOne에서 읽고, 없거나 보관되었거나 사용 기한(redeemBy, Asia/Seoul 날짜)이 오늘보다 앞서면
     * 거절한다(FR-187, ERR-030). T-058 관측: 기한 다음 날부터 PortOne이 새 적용을 거절한다.
     *
     * @throws InvalidCouponException 쓸 수 없는 할인일 때
     * @throws PortOneException PortOne이 다른 이유로 조회를 거절했을 때(원문 그대로)
     */
    private function assertRedeemable(Coupon $coupon): void
    {
        try {
            $discount = $this->gateway->discount($coupon->discountId);
        } catch (PortOneException $exception) {
            if ($exception->errorType === 'SUBSCRIPTION_DISCOUNT_NOT_FOUND') {
                throw new InvalidCouponException($coupon->discountId, 'The coupon discount does not exist.', $exception);
            }

            throw $exception;
        }

        if (($discount['archived'] ?? false) === true) {
            throw new InvalidCouponException($coupon->discountId, 'The coupon discount is archived.');
        }

        $redeemBy = $discount['redeemBy'] ?? null;

        if (is_string($redeemBy) && $redeemBy < now(self::PORTONE_TIMEZONE)->toDateString()) {
            throw new InvalidCouponException($coupon->discountId, 'The coupon discount can no longer be redeemed.');
        }
    }

    /**
     * PortOne 구독 고객 이름(EL-113). Billable 트레이트의 portoneCustomerName()을 쓰고, 없으면 그 기본값을 쓴다.
     */
    private function customerName(Model $billable, string $customerId): string
    {
        $name = method_exists($billable, 'portoneCustomerName') ? $billable->portoneCustomerName() : $billable->getAttribute('name');

        return is_string($name) && $name !== '' ? $name : $customerId;
    }

    /**
     * PortOne 구독 고객 이메일(EL-114). Billable 트레이트의 portoneCustomerEmail()을 쓰고, 없으면 그 기본값을 쓴다.
     */
    private function customerEmail(Model $billable): ?string
    {
        $email = method_exists($billable, 'portoneCustomerEmail') ? $billable->portoneCustomerEmail() : $billable->getAttribute('email');

        return is_string($email) && $email !== '' ? $email : null;
    }

    /**
     * SF-20: 기록 잠금 안에서 상태를 확인하고(받아들이지 않으면 InvalidSubscriptionStatusException, ERR-027), PortOne 요청 하나를 보낸 뒤 동기화한다(SF-17). $request가
     * false를 돌려주면 아무것도 보내지 않은 것이므로 기록을 그대로 돌려준다.
     *
     * @param  list<string>|Closure(Subscription): bool  $accepts  받아들이는 상태 목록, 또는 판정 함수
     * @param  Closure(Subscription): bool  $request  PortOne 요청을 보내는 함수
     */
    private function change(Subscription $subscription, array|Closure $accepts, Closure $request): Subscription
    {
        return $this->withExclusiveAccess($subscription->id, function () use ($subscription, $accepts, $request): Subscription {
            $record = $this->subscriptions->find($subscription->id) ?? throw (new ModelNotFoundException)->setModel(Subscription::class, [$subscription->id]);
            $accepted = is_array($accepts) ? in_array($record->status, $accepts, true) : $accepts($record);

            if (! $accepted) {
                throw new InvalidSubscriptionStatusException(sprintf('The subscription is %s, which this change does not accept.', $record->status));
            }

            return $request($record) ? $this->syncLocked($record->id, PaymentEventSource::Subscription) : $record;
        });
    }

    /**
     * EL-106 to EL-108: 현재 항목 기록으로 상품 ID => 수량 목록을 만들고, 한 가지를 바꿔 EL-105처럼 보낸다(FR-186). 바꾼 목록이 비었거나 수량이 1보다 작으면
     * InvalidArgumentException(ERR-029)을 던지고 아무것도 보내지 않는다.
     *
     * @param  Closure(array<string, int>): array<string, int>  $apply  바꾼 목록을 돌려주는 함수
     */
    private function changeItems(Subscription $subscription, Closure $apply): Subscription
    {
        return $this->change($subscription, self::OPEN, function (Subscription $record) use ($apply): bool {
            $current = [];

            foreach ($record->items()->get() as $item) {
                $current[$item->product_id] = ($current[$item->product_id] ?? 0) + $item->quantity;
            }

            $list = $this->items($record->name, $apply($current));
            $this->gateway->updateSubscription($record->portone_subscription_id, ['items' => $list]);

            return true;
        });
    }

    /**
     * Invoice.Paid(FR-176): 청구서 결제의 결제 레코드를 만들고 확정한 뒤 재시도 필드를 비우고 동기화한다. 첫 회차가
     * 아니면 SubscriptionRenewed를 보낸다. 호출자가 배타 접근을 잡고 있어야 한다.
     */
    private function invoicePaid(int $subscriptionId, string $invoiceId): void
    {
        $record = $this->subscriptions->find($subscriptionId) ?? throw (new ModelNotFoundException)->setModel(Subscription::class, [$subscriptionId]);
        $billable = $record->billable()->first() ?? throw (new ModelNotFoundException)->setModel($record->billable_type, [$record->billable_id]);
        $invoice = $this->gateway->subscriptionInvoice($invoiceId);

        $this->completeInvoicePayment($billable, $record, $invoice, PaymentEventSource::Webhook);
        $this->clearRetry($subscriptionId);
        $saved = $this->syncLocked($subscriptionId, PaymentEventSource::Webhook);

        if (($invoice['sequence'] ?? null) !== 1) {
            $this->events->dispatchAfterCommit(new SubscriptionRenewed($saved));
        }
    }

    /**
     * Invoice.PaymentFailed(FR-177): 실패 횟수를 늘리고, EL-058의 다음 대기 뒤로 재시도를 잡는다. 대기 목록을 다 쓰면
     * PortOne 구독을 먼저 끝내고 기록을 EXPIRED로 만든다. 호출자가 배타 접근을 잡고 있어야 한다.
     */
    private function invoiceFailed(int $subscriptionId, string $invoiceId): void
    {
        $record = $this->subscriptions->find($subscriptionId) ?? throw (new ModelNotFoundException)->setModel(Subscription::class, [$subscriptionId]);
        $attempt = $record->failed_attempts + 1;
        $nextRetryAt = $this->lifecycle->nextRetryAt($attempt, now());

        if ($nextRetryAt === null) {
            $this->gateway->cancelSubscription($record->portone_subscription_id);
        }

        $this->subscriptions->write($subscriptionId, function (Subscription $locked) use ($invoiceId, $attempt, $nextRetryAt): void {
            $values = ['failed_invoice_id' => $invoiceId, 'failed_attempts' => $attempt];

            if ($nextRetryAt !== null) {
                $locked->forceFill([...$values, 'status' => 'PAST_DUE', 'next_retry_at' => $nextRetryAt])->save();
                $this->events->dispatchAfterCommit(new SubscriptionRenewalFailed($locked, $attempt, $nextRetryAt));

                return;
            }

            $locked->forceFill([...$values, 'status' => 'EXPIRED', 'next_retry_at' => null, 'ended_at' => now()])->save();
            $this->events->dispatchAfterCommit(new SubscriptionExpired($locked));
        });
    }

    /**
     * Invoice.Canceled(FR-178): 실패한 청구서가 취소되었으면 재시도 필드를 비우고 동기화한다. 다른 청구서면 아무것도
     * 하지 않는다. 호출자가 배타 접근을 잡고 있어야 한다.
     */
    private function invoiceCanceled(int $subscriptionId, string $invoiceId): void
    {
        if ($this->subscriptions->find($subscriptionId)?->failed_invoice_id !== $invoiceId) {
            return;
        }

        $this->clearRetry($subscriptionId);
        $this->syncLocked($subscriptionId, PaymentEventSource::Webhook);
    }

    /**
     * Invoice.PaymentRefunded(FR-178): 청구서 결제의 결제 레코드에 환불 동기화(FR-083)를 적용한다. 이 패키지가 모르는
     * 결제면 아무것도 하지 않는다.
     */
    private function invoiceRefunded(string $invoiceId): void
    {
        $paymentId = $this->gateway->subscriptionInvoice($invoiceId)['payment']['paymentId'] ?? null;

        if (! is_string($paymentId)) {
            return;
        }

        try {
            $this->payments->syncByPaymentId($paymentId, PaymentEventSource::Webhook);
        } catch (PaymentNotFoundException) {
            // A payment the Package did not record.
        }
    }

    /**
     * failed_invoice_id, failed_attempts, next_retry_at을 비운다.
     */
    private function clearRetry(int $subscriptionId): void
    {
        $this->subscriptions->write($subscriptionId, function (Subscription $locked): void {
            $locked->forceFill(['failed_invoice_id' => null, 'failed_attempts' => 0, 'next_retry_at' => null])->save();
        });
    }
}

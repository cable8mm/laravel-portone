<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone;

use Cable8mm\LaravelPortone\Events\PaymentEventSource;
use Cable8mm\LaravelPortone\Events\SubscriptionEvent;
use Cable8mm\LaravelPortone\Exceptions\AmountMismatchException;
use Cable8mm\LaravelPortone\Exceptions\ConfigurationException;
use Cable8mm\LaravelPortone\Exceptions\InvalidBillingKeyException;
use Cable8mm\LaravelPortone\Exceptions\InvalidCouponException;
use Cable8mm\LaravelPortone\Exceptions\PaymentNotPaidException;
use Cable8mm\LaravelPortone\Models\BillingKey;
use Cable8mm\LaravelPortone\Models\Subscription;
use Cable8mm\PortonePhp\Exception\PortOneException;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Cache;

/**
 * 구독 흐름을 조율하는 서비스(CMP-25). 구독 시작(SF-19)과 구독 동기화(SF-17)를 맡는다.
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
        return $this->withExclusiveAccess($subscriptionId, function () use ($subscriptionId, $source): Subscription {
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
        });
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
}

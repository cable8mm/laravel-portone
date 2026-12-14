<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone;

use Cable8mm\LaravelPortone\Events\PaymentEventSource;
use Cable8mm\LaravelPortone\Events\SubscriptionEvent;
use Cable8mm\LaravelPortone\Exceptions\AmountMismatchException;
use Cable8mm\LaravelPortone\Exceptions\ConfigurationException;
use Cable8mm\LaravelPortone\Exceptions\PaymentNotPaidException;
use Cable8mm\LaravelPortone\Models\Subscription;
use Cable8mm\PortonePhp\Exception\PortOneException;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Cache;

/**
 * 구독 흐름을 조율하는 서비스(CMP-25). 지금은 구독 동기화(SF-17)를 맡는다.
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

    public function __construct(
        private readonly SubscriptionGateway $gateway,
        private readonly SubscriptionLedger $subscriptions,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly PaymentOperations $payments,
        private readonly EventDispatcher $events,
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
}

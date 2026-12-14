<?php

declare(strict_types=1);

namespace Tests\Unit;

use Cable8mm\LaravelPortone\Concerns\Billable;
use Cable8mm\LaravelPortone\Events\PaymentCompleted;
use Cable8mm\LaravelPortone\Events\PaymentEventSource;
use Cable8mm\LaravelPortone\Events\PaymentRefunded;
use Cable8mm\LaravelPortone\Events\SubscriptionEnded;
use Cable8mm\LaravelPortone\Events\SubscriptionExpired;
use Cable8mm\LaravelPortone\Events\SubscriptionRenewalFailed;
use Cable8mm\LaravelPortone\Events\SubscriptionRenewed;
use Cable8mm\LaravelPortone\Exceptions\ConfigurationException;
use Cable8mm\LaravelPortone\Jobs\RetrySubscription;
use Cable8mm\LaravelPortone\Models\BillingKey;
use Cable8mm\LaravelPortone\Models\Customer;
use Cable8mm\LaravelPortone\Models\Payment;
use Cable8mm\LaravelPortone\Models\Subscription;
use Cable8mm\LaravelPortone\Models\SubscriptionItem;
use Cable8mm\LaravelPortone\PortOneGateway;
use Cable8mm\LaravelPortone\PortOneServiceProvider;
use Cable8mm\LaravelPortone\SubscriptionGateway;
use Cable8mm\LaravelPortone\Testing\FakePaymentGateway;
use Cable8mm\LaravelPortone\Testing\SignedWebhook;
use Cable8mm\PortonePhp\Exception\TransportException;
use Cable8mm\PortonePhp\Exception\UnknownException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * T-062: subscription webhooks and retry (EL-058, EL-084, EL-085, FR-039, FR-098, FR-099, FR-175 to FR-180, AC-034,
 * AC-119 to AC-123, AC-125, AC-136, AC-138).
 *
 * Every PortOne value below is traced to probes/2026-12-10-subscription-billing/observation.json (T-057):
 * - Webhook bodies: Invoice.Paid, Invoice.PaymentFailed, Invoice.Canceled, Invoice.Regenerated, Invoice.PaymentRefunded,
 *   Subscription.Ended, Customer.PaymentMethodRevoked, and Customer.Updated carry data storeId, customerId, and, for
 *   Subscription and Invoice webhooks, subscriptionId and invoiceId.
 * - Invoices: the first invoice (sequence 1, PAID, totalAmount 1000) and F1 (sequence 2, FAILED, then PAID after
 *   retrySubscriptionInvoice with the same invoiceId and paymentId).
 * - cancelSubscription: the subscription becomes ENDED with endReason CANCELED and endedAt.
 * - A refused retry: 409 SUBSCRIPTION_CUSTOMER_HAS_NO_BILLING_KEY (UnknownException), with no webhook.
 * - getSubscription of an ENDED subscription: t057-s3 (endedAt 2026-12-10T15:00:04.724843Z, endReason END_DATE_REACHED).
 */
class SubscriptionWebhookTest extends TestCase
{
    private const S1 = 't057-s1-8d5d0117';

    private const C1 = 't057-c1-8d5d0117';

    private const STORE = 'store-720c15ca-0a45-4811-9e40-c8321ca05e8e';

    private const FIRST_INVOICE = 'inv-01a25ecc-5ff1-734c-a5ed-91ffef608018';

    private const FIRST_PAYMENT = '01a25ecc5ff1734ca5ed91ffef608018';

    private const FAILED_INVOICE = 'inv-01a25ecc-9342-762c-ad62-941f4c3b06dd';

    private const FAILED_PAYMENT = '01a25ecc9342762cad62941f4c3b06dd';

    private FakePaymentGateway $payments;

    private FakeSubscriptionGateway $portone;

    /** @var list<object> */
    private array $events = [];

    protected function getPackageProviders($app): array
    {
        return [PortOneServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('portone.webhook_secret', 'whsec_'.base64_encode(str_repeat('s', 32)));
        $app['config']->set('portone.subscription_retry_after', '1,3,5');
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') ?: [] as $migration) {
            $this->artisan('migrate', ['--path' => $migration, '--realpath' => true, '--force' => true])->assertExitCode(0);
        }

        Schema::create('subscription_webhook_users', function (Blueprint $table): void {
            $table->id();
        });

        $this->payments = FakePaymentGateway::bind();
        $this->portone = new FakeSubscriptionGateway;
        $this->app->instance(SubscriptionGateway::class, $this->portone);
        $this->portone->subscriptions[self::S1] = $this->t057Active();

        Event::listen([PaymentCompleted::class, PaymentRefunded::class, 'Cable8mm\LaravelPortone\Events\Subscription*'], function (string|object $name, array $payload = []): void {
            $this->events[] = is_object($name) ? $name : $payload[0];
        });

        $this->travelTo(Carbon::parse('2026-12-10 07:13:15'));
    }

    public function test_invoice_paid_creates_and_completes_one_subscription_payment_and_a_repeated_webhook_id_changes_nothing(): void
    {
        $record = $this->record(['status' => 'ACTIVE']);
        $this->portone->invoices[self::FAILED_INVOICE] = $this->failedInvoiceAfterRetry();
        $this->payments->payment(self::FAILED_PAYMENT, 'PAID', totalAmount: 1000, cancelledAmount: 0);

        $body = $this->body('Invoice.Paid', ['invoiceId' => self::FAILED_INVOICE, 'subscriptionId' => self::S1]);
        $headers = SignedWebhook::headers($body);
        $this->send($body, $headers)->assertOk();

        $payment = Payment::query()->sole();
        $this->assertSame([self::FAILED_PAYMENT, 'PAID', 1000, 'Pro', true, $record->id], [$payment->payment_id, $payment->status, $payment->amount, $payment->order_name, $payment->for_subscription, $payment->subscription_id]);
        $this->assertSame([PaymentCompleted::class, SubscriptionRenewed::class], $this->eventClasses());
        $this->assertSame(PaymentEventSource::Webhook, $this->events[0]->source);

        $requests = $this->portone->requests;
        $this->events = [];
        $this->send($body, $headers)->assertOk();

        $this->assertSame(1, Payment::query()->count());
        $this->assertSame([], $this->events);
        $this->assertSame($requests, $this->portone->requests);
    }

    public function test_the_first_invoice_dispatches_no_renewal(): void
    {
        $this->record(['status' => 'ACTIVE']);
        $this->portone->invoices[self::FIRST_INVOICE] = $this->firstInvoice();
        $this->payments->payment(self::FIRST_PAYMENT, 'PAID', totalAmount: 1000, cancelledAmount: 0);

        $this->webhook('Invoice.Paid', ['invoiceId' => self::FIRST_INVOICE, 'subscriptionId' => self::S1])->assertOk();

        $this->assertSame([PaymentCompleted::class], $this->eventClasses());
    }

    public function test_a_subscription_payment_of_a_single_payment_model_with_a_paid_order_is_still_paid_without_a_cancellation(): void
    {
        $record = $this->record(['status' => 'ACTIVE'], SingleWebhookUser::class);
        $order = SingleWebhookUser::query()->findOrFail($record->billable_id)->preparePayment(5000, 'Order');
        $order->forceFill(['status' => 'PAID', 'paid_amount' => 5000])->save();
        $this->portone->invoices[self::FAILED_INVOICE] = $this->failedInvoiceAfterRetry();
        $this->payments->payment(self::FAILED_PAYMENT, 'PAID', totalAmount: 1000, cancelledAmount: 0);

        $this->webhook('Invoice.Paid', ['invoiceId' => self::FAILED_INVOICE, 'subscriptionId' => self::S1])->assertOk();

        $this->assertSame('PAID', Payment::query()->where('payment_id', self::FAILED_PAYMENT)->value('status'));
        $this->assertSame([], $this->payments->cancellations());
    }

    public function test_three_failures_schedule_retries_by_el_058_and_the_fourth_cancels_at_portone_and_expires(): void
    {
        $record = $this->record(['status' => 'ACTIVE']);

        foreach ([1 => 1, 2 => 3, 3 => 5] as $attempt => $days) {
            $this->events = [];
            $this->webhook('Invoice.PaymentFailed', ['invoiceId' => self::FAILED_INVOICE, 'subscriptionId' => self::S1])->assertOk();
            $fresh = $record->fresh();

            $this->assertSame(['PAST_DUE', self::FAILED_INVOICE, $attempt], [$fresh?->status, $fresh?->failed_invoice_id, $fresh?->failed_attempts]);
            $this->assertSame(now()->addDays($days)->toDateTimeString(), $fresh?->next_retry_at?->toDateTimeString());
            $event = $this->firstEvent();
            $this->assertInstanceOf(SubscriptionRenewalFailed::class, $event);
            $this->assertSame([$attempt, now()->addDays($days)->toDateTimeString()], [$event->attempt, $event->nextRetryAt->toDateTimeString()]);
            $this->assertCount(1, $this->events);
        }

        $this->events = [];
        $this->webhook('Invoice.PaymentFailed', ['invoiceId' => self::FAILED_INVOICE, 'subscriptionId' => self::S1])->assertOk();
        $fresh = $record->fresh();

        $this->assertSame(['EXPIRED', 4, null], [$fresh?->status, $fresh?->failed_attempts, $fresh?->next_retry_at]);
        $this->assertSame(now()->toDateTimeString(), $fresh?->ended_at?->toDateTimeString());
        $this->assertSame([SubscriptionExpired::class], $this->eventClasses());
        $this->assertSame(['cancelSubscription '.self::S1], $this->portone->requests);
    }

    public function test_the_retry_command_queues_one_job_per_due_past_due_record_and_sends_nothing(): void
    {
        Queue::fake();
        $due = $this->record(['status' => 'PAST_DUE', 'failed_invoice_id' => self::FAILED_INVOICE, 'failed_attempts' => 1, 'next_retry_at' => now()->subMinute()]);
        $this->record(['status' => 'PAST_DUE', 'failed_invoice_id' => self::FAILED_INVOICE, 'failed_attempts' => 1, 'next_retry_at' => now()->addMinute()], portoneId: 't057-s2');
        $this->record(['status' => 'PAST_DUE', 'failed_invoice_id' => self::FAILED_INVOICE, 'failed_attempts' => 1, 'next_retry_at' => null], portoneId: 't057-s3');
        $this->record(['status' => 'ACTIVE', 'next_retry_at' => now()->subMinute()], portoneId: 't057-s4');

        $this->artisan('portone:retry-subscriptions')->assertExitCode(0);

        Queue::assertPushed(RetrySubscription::class, 1);
        Queue::assertPushed(RetrySubscription::class, fn (RetrySubscription $job): bool => $job->subscriptionId === $due->id);
        $this->assertSame([], $this->portone->requests);
    }

    public function test_the_retry_job_retries_once_and_a_later_invoice_paid_restores_active(): void
    {
        $record = $this->record(['status' => 'PAST_DUE', 'failed_invoice_id' => self::FAILED_INVOICE, 'failed_attempts' => 1, 'next_retry_at' => now()->subMinute()]);

        dispatch_sync(new RetrySubscription($record->id));
        dispatch_sync(new RetrySubscription($record->id));

        $this->assertSame(['retrySubscriptionInvoice '.self::FAILED_INVOICE], $this->portone->requests);
        $this->assertSame(['PAST_DUE', null], [$record->fresh()?->status, $record->fresh()?->next_retry_at]);

        $this->portone->invoices[self::FAILED_INVOICE] = $this->failedInvoiceAfterRetry();
        $this->payments->payment(self::FAILED_PAYMENT, 'PAID', totalAmount: 1000, cancelledAmount: 0);
        $this->webhook('Invoice.Paid', ['invoiceId' => self::FAILED_INVOICE, 'subscriptionId' => self::S1])->assertOk();

        $fresh = $record->fresh();
        $this->assertSame(['ACTIVE', null, 0, null], [$fresh?->status, $fresh?->failed_invoice_id, $fresh?->failed_attempts, $fresh?->next_retry_at]);
    }

    public function test_a_retry_refused_with_an_error_response_counts_as_a_failure_and_completes_the_job(): void
    {
        $record = $this->record(['status' => 'PAST_DUE', 'failed_invoice_id' => self::FAILED_INVOICE, 'failed_attempts' => 1, 'next_retry_at' => now()->subMinute()]);
        $this->portone->failures['retrySubscriptionInvoice'] = new UnknownException('retrySubscriptionInvoice', 'PortOne returned an error response.', 409, '{"type":"SUBSCRIPTION_CUSTOMER_HAS_NO_BILLING_KEY"}', null, 'SUBSCRIPTION_CUSTOMER_HAS_NO_BILLING_KEY');

        dispatch_sync(new RetrySubscription($record->id));

        $fresh = $record->fresh();
        $this->assertSame(['PAST_DUE', 2, now()->addDays(3)->toDateTimeString()], [$fresh?->status, $fresh?->failed_attempts, $fresh?->next_retry_at?->toDateTimeString()]);
        $this->assertSame([SubscriptionRenewalFailed::class], $this->eventClasses());

        // After the last entry the refusal cancels at PortOne and expires the record.
        $record->refresh()->forceFill(['failed_attempts' => 3, 'next_retry_at' => now()->subMinute()])->save();
        $this->events = [];
        dispatch_sync(new RetrySubscription($record->id));

        $this->assertSame('EXPIRED', $record->fresh()?->status);
        $this->assertSame([SubscriptionExpired::class], $this->eventClasses());
        $this->assertSame('cancelSubscription '.self::S1, $this->portone->requests[array_key_last($this->portone->requests)]);
    }

    public function test_any_other_retry_failure_leaves_the_record_unchanged_and_fails_the_job(): void
    {
        $record = $this->record(['status' => 'PAST_DUE', 'failed_invoice_id' => self::FAILED_INVOICE, 'failed_attempts' => 1, 'next_retry_at' => now()->subMinute()]);
        $before = $record->fresh()?->only(['status', 'failed_attempts', 'next_retry_at']);
        $transport = new TransportException('Network down.');
        $this->portone->failures['retrySubscriptionInvoice'] = $transport;

        $this->assertSame($transport, $this->caught(fn () => dispatch_sync(new RetrySubscription($record->id))));

        $this->app->instance(SubscriptionGateway::class, new PortOneGateway);
        $this->assertInstanceOf(ConfigurationException::class, $this->caught(fn () => dispatch_sync(new RetrySubscription($record->id))));

        $this->assertEquals($before, $record->fresh()?->only(['status', 'failed_attempts', 'next_retry_at']));
        $this->assertSame([], $this->events);
    }

    public function test_subscription_ended_sets_ended_and_dispatches_ended_once(): void
    {
        $record = $this->record(['status' => 'ACTIVE'], portoneId: 't057-s3-8d5d0117');
        $this->portone->subscriptions['t057-s3-8d5d0117'] = $this->t057Ended();

        $this->webhook('Subscription.Ended', ['subscriptionId' => 't057-s3-8d5d0117'])->assertOk();

        $fresh = $record->fresh();
        $this->assertSame(['ENDED', 'END_DATE_REACHED', '2026-12-10 15:00:04'], [$fresh?->status, $fresh?->end_reason, $fresh?->ended_at?->toDateTimeString()]);
        $this->assertSame(1, count(array_filter($this->events, static fn (object $event): bool => $event instanceof SubscriptionEnded)));
    }

    public function test_webhooks_for_an_unknown_subscription_change_nothing_and_succeed(): void
    {
        $record = $this->record(['status' => 'ACTIVE']);
        $before = $record->fresh()?->toArray();

        foreach (['Subscription.Updated', 'Invoice.Paid', 'Invoice.PaymentFailed', 'Invoice.Canceled', 'Invoice.Regenerated', 'Invoice.PaymentRefunded'] as $type) {
            $this->webhook($type, ['invoiceId' => self::FAILED_INVOICE, 'subscriptionId' => 'unknown-subscription'])->assertOk();
        }

        $this->assertSame([], $this->portone->requests);
        $this->assertSame($before, $record->fresh()?->toArray());
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame([], $this->events);
    }

    public function test_payment_method_revoked_clears_the_subscription_billing_key_and_other_customer_webhooks_change_nothing(): void
    {
        $record = $this->record(['status' => 'ACTIVE']);
        $user = $record->billable()->firstOrFail();
        $key = BillingKey::query()->create([
            'issue_id' => 'bk-1', 'billable_type' => $user->getMorphClass(), 'billable_id' => (string) $user->getKey(),
            'customer_id' => self::C1, 'issue_name' => 'Card', 'billing_key' => Crypt::encryptString('billing-key-1'), 'status' => 'ISSUED', 'issued_at' => now(),
        ]);
        Customer::query()->update(['subscription_billing_key_id' => $key->id]);

        foreach (['Customer.Created', 'Customer.Updated', 'Customer.PaymentMethodRegistered'] as $type) {
            $this->webhook($type, ['customerId' => self::C1])->assertOk();
        }
        $this->assertSame($key->id, Customer::query()->sole()->subscription_billing_key_id);

        $this->webhook('Customer.PaymentMethodRevoked', ['customerId' => self::C1])->assertOk();

        $this->assertNull(Customer::query()->sole()->subscription_billing_key_id);
        $this->assertSame([], $this->portone->requests);
    }

    public function test_invoice_canceled_clears_the_retry_of_its_failed_invoice_only_and_regenerated_syncs(): void
    {
        $record = $this->record(['status' => 'PAST_DUE', 'failed_invoice_id' => self::FAILED_INVOICE, 'failed_attempts' => 2, 'next_retry_at' => now()->addDay()]);

        $this->webhook('Invoice.Canceled', ['invoiceId' => 'inv-other', 'subscriptionId' => self::S1])->assertOk();
        $this->assertSame([self::FAILED_INVOICE, 2], [$record->fresh()?->failed_invoice_id, $record->fresh()?->failed_attempts]);
        $this->assertSame([], $this->portone->requests);

        $this->webhook('Invoice.Canceled', ['invoiceId' => self::FAILED_INVOICE, 'subscriptionId' => self::S1])->assertOk();
        $fresh = $record->fresh();
        $this->assertSame(['ACTIVE', null, 0, null], [$fresh?->status, $fresh?->failed_invoice_id, $fresh?->failed_attempts, $fresh?->next_retry_at]);
        $this->assertSame(['getSubscription '.self::S1, 'getSubscriptionInvoices '.self::S1], $this->portone->requests);

        $this->portone->requests = [];
        $this->webhook('Invoice.Regenerated', ['invoiceId' => 'inv-01a25ecc-e1e1-7307-92cb-21cc868e0b6e', 'subscriptionId' => self::S1, 'originalInvoiceId' => 'inv-01a25ecc-d0b2-7506-8c6a-72a2c5676f8c'])->assertOk();
        $this->assertSame(['getSubscription '.self::S1, 'getSubscriptionInvoices '.self::S1], $this->portone->requests);
    }

    public function test_invoice_payment_refunded_syncs_the_cancellation_of_its_payment_record(): void
    {
        $record = $this->record(['status' => 'ACTIVE']);
        $this->portone->invoices[self::FIRST_INVOICE] = $this->firstInvoice();
        $this->payments->payment(self::FIRST_PAYMENT, 'PAID', totalAmount: 1000, cancelledAmount: 0);
        $this->webhook('Invoice.Paid', ['invoiceId' => self::FIRST_INVOICE, 'subscriptionId' => self::S1])->assertOk();
        $this->assertSame($record->id, Payment::query()->sole()->subscription_id);

        $this->payments->payment(self::FIRST_PAYMENT, 'CANCELLED', totalAmount: 1000, cancelledAmount: 1000);
        $this->events = [];
        $this->webhook('Invoice.PaymentRefunded', ['invoiceId' => self::FIRST_INVOICE, 'subscriptionId' => self::S1])->assertOk();

        $this->assertSame(['CANCELLED', 1000], [Payment::query()->sole()->status, Payment::query()->sole()->cancelled_amount]);
        $this->assertSame([PaymentRefunded::class], $this->eventClasses());
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  class-string<WebhookUser>  $model
     */
    private function record(array $values, string $model = WebhookUser::class, string $portoneId = self::S1): Subscription
    {
        $user = $model::query()->first() ?? $model::query()->create();
        $customerId = $user->createOrGetPortOneCustomerId();
        Customer::query()->where('customer_id', $customerId)->update(['customer_id' => self::C1]);

        $record = Subscription::query()->create([
            'billable_type' => $user->getMorphClass(),
            'billable_id' => (string) $user->getKey(),
            'portone_subscription_id' => $portoneId,
            'name' => 'Pro',
            'discounts' => [],
            ...$values,
        ]);
        SubscriptionItem::query()->create(['subscription_id' => $record->id, 'product_id' => 't057-product-8d5d0117', 'quantity' => 1]);

        return $record->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function body(string $type, array $data): string
    {
        return json_encode([
            'type' => $type,
            'timestamp' => '2026-12-10T07:13:15.089114Z',
            'data' => ['storeId' => self::STORE, 'customerId' => self::C1, ...$data],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function webhook(string $type, array $data): TestResponse
    {
        $body = $this->body($type, $data);

        return $this->send($body, SignedWebhook::headers($body));
    }

    /**
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function send(string $body, array $headers): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json'];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', route('portone.webhook', absolute: false), [], [], [], $server, $body);
    }

    /**
     * @return list<class-string>
     *
     * @phpstan-impure
     */
    private function eventClasses(): array
    {
        return array_map(static fn (object $event): string => $event::class, $this->events);
    }

    /** @return array<string, mixed> */
    private function t057Active(): array
    {
        return ['id' => self::S1, 'customerId' => self::C1, 'items' => [['productId' => 't057-product-8d5d0117', 'quantity' => 1]], 'interval' => ['unit' => 'MONTH', 'count' => 1], 'billStartDate' => '2026-12-10', 'anchorDate' => '2026-12-10', 'anchorTime' => '16:13', 'lastBilledAt' => '2026-12-10T07:13:01.937771Z', 'nextBillingAt' => '2027-01-10T07:13:00Z', 'discounts' => [], 'sendInvoiceEmail' => false, 'status' => 'ACTIVE', 'metadata' => [], 'paymentOptions' => [], 'isTest' => true];
    }

    /** @return array<string, mixed> */
    private function t057Ended(): array
    {
        return ['id' => 't057-s3-8d5d0117', 'customerId' => 't057-c3-8d5d0117', 'items' => [['productId' => 't057-product-8d5d0117', 'quantity' => 1]], 'interval' => ['unit' => 'MONTH', 'count' => 1], 'billStartDate' => '2026-12-10', 'endDate' => '2026-12-11', 'anchorDate' => '2026-12-10', 'anchorTime' => '16:15', 'lastBilledAt' => '2026-12-10T07:15:49.05638Z', 'discounts' => [], 'sendInvoiceEmail' => false, 'status' => 'ENDED', 'endedAt' => '2026-12-10T15:00:04.724843Z', 'endReason' => 'END_DATE_REACHED', 'metadata' => [], 'paymentOptions' => [], 'isTest' => true];
    }

    /** @return array<string, mixed> */
    private function firstInvoice(): array
    {
        return ['id' => self::FIRST_INVOICE, 'subscriptionId' => self::S1, 'customerId' => self::C1, 'sequence' => 1, 'regenerationSeq' => 0, 'status' => 'PAID', 'source' => 'AUTO', 'billingAt' => '2026-12-10T07:13:00Z', 'currency' => 'KRW', 'supplyAmount' => 909, 'vatAmount' => 91, 'totalAmount' => 1000, 'method' => 'CARD_BILLING', 'payment' => ['paymentId' => self::FIRST_PAYMENT, 'attemptCount' => 1, 'lastAttemptedAt' => '2026-12-10T07:13:02.324438Z', 'refunds' => []], 'paidAt' => '2026-12-10T07:13:02.324438Z'];
    }

    /** @return array<string, mixed> */
    private function failedInvoiceAfterRetry(): array
    {
        return ['id' => self::FAILED_INVOICE, 'subscriptionId' => self::S1, 'customerId' => self::C1, 'sequence' => 2, 'regenerationSeq' => 0, 'status' => 'PAID', 'source' => 'AUTO', 'billingAt' => '2027-01-10T07:13:00Z', 'currency' => 'KRW', 'supplyAmount' => 909, 'vatAmount' => 91, 'totalAmount' => 1000, 'method' => 'CARD_BILLING', 'payment' => ['paymentId' => self::FAILED_PAYMENT, 'attemptCount' => 2, 'lastAttemptedAt' => '2026-12-10T07:13:18.264043Z', 'refunds' => []], 'paidAt' => '2026-12-10T07:13:18.264043Z'];
    }

    /**
     * @phpstan-impure
     */
    private function firstEvent(): ?object
    {
        return $this->events[0] ?? null;
    }

    private function caught(\Closure $operation): ?Throwable
    {
        try {
            $operation();
        } catch (Throwable $exception) {
            return $exception;
        }

        return null;
    }
}

class WebhookUser extends Model
{
    use Billable;

    protected $table = 'subscription_webhook_users';

    public $timestamps = false;

    protected $guarded = [];
}

class SingleWebhookUser extends WebhookUser
{
    public function allowsOnlyOnePaidPayment(): bool
    {
        return true;
    }
}

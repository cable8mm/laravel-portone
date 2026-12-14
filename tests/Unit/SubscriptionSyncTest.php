<?php

declare(strict_types=1);

namespace Tests\Unit;

use Cable8mm\LaravelPortone\BillingKeyGateway;
use Cable8mm\LaravelPortone\Concerns\Billable;
use Cable8mm\LaravelPortone\Events\BillingKeyDeleted;
use Cable8mm\LaravelPortone\Events\PaymentCompleted;
use Cable8mm\LaravelPortone\Events\PaymentEventSource;
use Cable8mm\LaravelPortone\Events\SubscriptionCancelled;
use Cable8mm\LaravelPortone\Events\SubscriptionDiscountApplied;
use Cable8mm\LaravelPortone\Events\SubscriptionDiscountRemoved;
use Cable8mm\LaravelPortone\Events\SubscriptionEnded;
use Cable8mm\LaravelPortone\Events\SubscriptionPaused;
use Cable8mm\LaravelPortone\Events\SubscriptionResumed;
use Cable8mm\LaravelPortone\Events\SubscriptionStarted;
use Cable8mm\LaravelPortone\Events\SubscriptionUnpaused;
use Cable8mm\LaravelPortone\Events\SubscriptionUpdated;
use Cable8mm\LaravelPortone\Exceptions\ConfigurationException;
use Cable8mm\LaravelPortone\Exceptions\InvalidBillingKeyException;
use Cable8mm\LaravelPortone\GatewayBillingKey;
use Cable8mm\LaravelPortone\Models\BillingKey;
use Cable8mm\LaravelPortone\Models\Customer;
use Cable8mm\LaravelPortone\Models\Payment;
use Cable8mm\LaravelPortone\Models\Subscription;
use Cable8mm\LaravelPortone\Models\SubscriptionItem;
use Cable8mm\LaravelPortone\PortOneGateway;
use Cable8mm\LaravelPortone\PortOneServiceProvider;
use Cable8mm\LaravelPortone\SubscriptionGateway;
use Cable8mm\LaravelPortone\SubscriptionOperations;
use Cable8mm\LaravelPortone\Testing\FakePaymentGateway;
use Cable8mm\PortonePhp\Exception\UnknownException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Throwable;

/**
 * T-060: subscription storage and sync (EL-078, EL-080, EL-086, EL-097, EL-102, FR-065, FR-123, FR-144, FR-164,
 * FR-172 to FR-174, FR-192, FR-194, ERR-028, ERR-031, AC-066, AC-134, AC-139).
 *
 * Every PortOne value below is traced to a recorded observation or the PortOne OpenAPI document:
 * - Subscriptions: probes/2026-12-10-subscription-billing/observation.json (t057-s1 createSubscription ACTIVE, t057-s3
 *   getSubscription ENDED with endDate 2026-12-11, endedAt 2026-12-10T15:00:04.724843Z, endReason END_DATE_REACHED) and
 *   probes/2026-12-11-subscription-changes/observation.json (t058-s1 with two items and two discount applications).
 * - INCOMPLETE then ACTIVE: probes/2026-12-14-subscription-pre-registration/observation.json (t059-s1).
 * - PAUSED: the status enum of the Subscription schema in the PortOne OpenAPI document (not observed live).
 * - Invoices: t057 getSubscriptionInvoice first (PAID, totalAmount 1000, payment.paymentId) and F1 (FAILED, then PAID after
 *   retrySubscriptionInvoice), and getSubscriptionInvoices (items with page number 0, size 20, totalCount).
 * - getPayment of an invoice payment: PAID with amount.total equal to invoice.totalAmount (t057 U1).
 * - A refused request: PortOne error responses are thrown as PortOneException subclasses (UnknownException 409, t057 U3).
 */
class SubscriptionSyncTest extends TestCase
{
    private const S1 = 't057-s1-8d5d0117';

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
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') ?: [] as $migration) {
            $this->artisan('migrate', ['--path' => $migration, '--realpath' => true, '--force' => true])->assertExitCode(0);
        }

        Schema::create('subscription_sync_users', function (Blueprint $table): void {
            $table->id();
        });

        $this->payments = FakePaymentGateway::bind();
        $this->portone = new FakeSubscriptionGateway;
        $this->app->instance(SubscriptionGateway::class, $this->portone);

        Event::listen([PaymentCompleted::class, BillingKeyDeleted::class, 'Cable8mm\LaravelPortone\Events\Subscription*'], function (string|object $name, array $payload = []): void {
            $this->events[] = is_object($name) ? $name : $payload[0];
        });

        $this->travelTo(Carbon::parse('2026-12-14 10:00:00'));
    }

    public function test_the_migration_recreates_the_subscription_table_and_adds_items_and_the_customer_billing_key(): void
    {
        $this->assertTrue(Schema::hasColumns('portone_subscriptions', [
            'billable_type', 'billable_id', 'portone_subscription_id', 'name', 'status', 'interval', 'ends_at', 'next_billing_at',
            'last_billed_at', 'send_invoice_email', 'discounts', 'failed_invoice_id', 'failed_attempts', 'next_retry_at',
            'registration_secret', 'end_reason', 'ended_at', 'created_at', 'updated_at',
        ]));
        $this->assertFalse(Schema::hasColumn('portone_subscriptions', 'next_charge_at'));
        $this->assertTrue(Schema::hasColumns('portone_subscription_items', ['subscription_id', 'product_id', 'quantity']));
        $this->assertTrue(Schema::hasColumn('portone_customers', 'subscription_billing_key_id'));
        $this->assertTrue(Schema::hasColumn('portone_payments', 'subscription_id'));
    }

    public function test_the_migration_drops_self_billed_rows_and_unlinks_their_payments(): void
    {
        $migrations = glob(dirname(__DIR__, 2).'/database/migrations/*.php') ?: [];
        $recreate = array_values(array_filter($migrations, static fn (string $path): bool => str_contains($path, 'recreate_portone_subscriptions')))[0];
        $this->artisan('migrate:rollback', ['--path' => $recreate, '--realpath' => true, '--force' => true])->assertExitCode(0);

        $user = SubscriptionSyncUser::query()->create();
        $key = $this->issuedKey($user);
        DB::table('portone_subscriptions')->insert([
            'billable_type' => $user->getMorphClass(), 'billable_id' => (string) $user->getKey(), 'billing_key_id' => $key->id,
            'name' => 'Pro', 'amount' => 100, 'order_name' => 'Pro monthly', 'interval' => '1m', 'status' => 'ACTIVE',
            'cancel_at_period_end' => false, 'current_period_start' => now(), 'current_period_end' => now(), 'next_charge_at' => now(),
            'failed_attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $payment = $user->preparePayment(100, 'Pro monthly');
        DB::table('portone_payments')->where('id', $payment->id)->update(['subscription_id' => DB::table('portone_subscriptions')->value('id')]);

        $this->artisan('migrate', ['--path' => $recreate, '--realpath' => true, '--force' => true])->assertExitCode(0);

        $this->assertSame(0, DB::table('portone_subscriptions')->count());
        $this->assertNull($payment->fresh()->subscription_id);
        $this->assertSame('PENDING', $payment->fresh()->status);
    }

    public function test_sync_mirrors_every_portone_field_and_the_items(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $record = $this->record($user, 't058-s1-e8f40f18', ['status' => 'ACTIVE'], [['t058-p1-e8f40f18', 2], ['t058-p2-e8f40f18', 1]]);
        $this->portone->subscriptions['t058-s1-e8f40f18'] = $this->t058Active();

        $synced = $this->sync($record);

        $this->assertSame(['ACTIVE', '1 MONTH', false, null, null, null], [
            $synced->status, $synced->interval, $synced->send_invoice_email, $synced->ends_at, $synced->end_reason, $synced->ended_at,
        ]);
        $this->assertSame('2027-01-11 03:03:00', $synced->next_billing_at?->toDateTimeString());
        $this->assertSame('2026-12-11 03:03:59', $synced->last_billed_at?->toDateTimeString());
        $this->assertSame([
            ['discountId' => 't058-d-percent-e8f40f18', 'appliesTo' => ['type' => 'SUBSCRIPTION'], 'duration' => ['type' => 'ONCE'], 'status' => 'EXHAUSTED', 'remainingCount' => 0],
            ['discountId' => 't058-d-amount-e8f40f18', 'appliesTo' => ['type' => 'PRODUCTS', 'productIds' => ['t058-p2-e8f40f18']], 'duration' => ['type' => 'CYCLES', 'count' => 2], 'status' => 'ACTIVE', 'remainingCount' => 1],
        ], $synced->fresh()?->discounts);
        $this->assertSame([['t058-p1-e8f40f18', 2], ['t058-p2-e8f40f18', 1]], $synced->items()->get()->map(fn (SubscriptionItem $item): array => [$item->product_id, $item->quantity])->all());
        $this->assertSame('Pro', $synced->name);
        $this->assertSame(['getSubscription t058-s1-e8f40f18', 'getSubscriptionInvoices t058-s1-e8f40f18'], $this->portone->requests);
    }

    public function test_sync_marks_items_portone_no_longer_has_as_removed_and_never_deletes_them(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $record = $this->record($user, 't058-s1-e8f40f18', ['status' => 'ACTIVE'], [['t058-p1-e8f40f18', 1], ['t058-p2-e8f40f18', 2]]);
        $kept = SubscriptionItem::query()->where('product_id', 't058-p1-e8f40f18')->sole();
        $changed = [...$this->t058Active(), 'discounts' => []];

        // A x1 and B x2 become A x1 and B x3 (AC-140).
        $changed['items'] = [['productId' => 't058-p1-e8f40f18', 'quantity' => 1], ['productId' => 't058-p2-e8f40f18', 'quantity' => 3]];
        $this->portone->subscriptions['t058-s1-e8f40f18'] = $changed;
        $synced = $this->sync($record);

        $this->assertSame([SubscriptionUpdated::class], $this->eventClasses());
        $this->assertSame([[$kept->id, 't058-p1-e8f40f18', 1, false], [$kept->id + 1, 't058-p2-e8f40f18', 2, true], [$kept->id + 2, 't058-p2-e8f40f18', 3, false]], $this->history($synced));

        // B leaves the subscription.
        $this->events = [];
        $changed['items'] = [['productId' => 't058-p1-e8f40f18', 'quantity' => 1]];
        $this->portone->subscriptions['t058-s1-e8f40f18'] = $changed;
        $synced = $this->sync($record);

        $this->assertSame([SubscriptionUpdated::class], $this->eventClasses());
        $this->assertSame(3, SubscriptionItem::query()->count());
        $this->assertSame([['t058-p1-e8f40f18', 1]], $synced->items()->get()->map(fn (SubscriptionItem $item): array => [$item->product_id, $item->quantity])->all());
        $this->assertSame([false, true, true], array_column($this->history($synced), 3));

        // A second sync with the same items changes nothing.
        $this->events = [];
        $this->sync($record);
        $this->assertSame([], $this->events);
        $this->assertSame(3, SubscriptionItem::query()->count());
    }

    public function test_an_ended_subscription_maps_end_date_reason_and_end_time_and_dispatches_cancelled_and_ended_once(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $record = $this->record($user, 't057-s3-8d5d0117', ['status' => 'ACTIVE']);
        $this->portone->subscriptions['t057-s3-8d5d0117'] = $this->t057Ended();

        $synced = $this->sync($record);

        // endDate 2026-12-11 ends the subscription at 00:00 Asia/Seoul of that date.
        $this->assertSame('2026-12-10 15:00:00', $synced->ends_at?->utc()->toDateTimeString());
        $this->assertSame(['ENDED', 'END_DATE_REACHED', '2026-12-10 15:00:04'], [$synced->status, $synced->end_reason, $synced->ended_at?->utc()->toDateTimeString()]);
        $this->assertNull($synced->next_billing_at);
        $this->assertSame([SubscriptionCancelled::class, SubscriptionEnded::class], $this->eventClasses());

        $this->sync($record);
        $this->assertSame([SubscriptionCancelled::class, SubscriptionEnded::class], $this->eventClasses());
    }

    public function test_an_expired_record_stays_expired_when_portone_reports_ended(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $record = $this->record($user, self::S1, ['status' => 'EXPIRED']);
        $this->portone->subscriptions[self::S1] = ['status' => 'ENDED', 'endReason' => 'CANCELED', 'endedAt' => '2026-12-10T16:30:39.771602Z'] + $this->t057Active();

        $this->assertSame('EXPIRED', $this->sync($record)->status);
        $this->assertSame([], $this->eventClasses());
    }

    public function test_an_incomplete_record_becomes_active_clears_the_registration_secret_and_starts(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $record = $this->record($user, 't059-s1-059a89a3', ['status' => 'INCOMPLETE', 'registration_secret' => str_repeat('s', 48)], [['t059-product-059a89a3', 1]]);
        $this->portone->subscriptions['t059-s1-059a89a3'] = ['id' => 't059-s1-059a89a3', 'status' => 'INCOMPLETE', 'items' => [['productId' => 't059-product-059a89a3', 'quantity' => 1]], 'interval' => ['unit' => 'MONTH', 'count' => 1], 'discounts' => [], 'sendInvoiceEmail' => false];

        $incomplete = $this->sync($record);
        $this->assertSame(['INCOMPLETE', str_repeat('s', 48), null], [$incomplete->status, $incomplete->registration_secret, $incomplete->next_billing_at]);
        $this->assertSame([], $this->eventClasses());

        $this->portone->subscriptions['t059-s1-059a89a3'] = ['status' => 'ACTIVE', 'billStartDate' => '2026-12-14', 'lastBilledAt' => '2026-12-14T07:03:41.081052Z', 'nextBillingAt' => '2027-01-14T07:03:00Z'] + $this->portone->subscriptions['t059-s1-059a89a3'];
        $active = $this->sync($record);

        $this->assertSame(['ACTIVE', null], [$active->status, $active->registration_secret]);
        $this->assertSame([SubscriptionStarted::class], $this->eventClasses());
    }

    public function test_the_registration_secret_is_stored_encrypted_and_hidden(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $record = $this->record($user, 't059-s1-059a89a3', ['status' => 'INCOMPLETE', 'registration_secret' => 'secret-value']);

        $stored = DB::table('portone_subscriptions')->where('id', $record->id)->value('registration_secret');
        $this->assertIsString($stored);
        $this->assertStringNotContainsString('secret-value', $stored);
        $this->assertSame('secret-value', Crypt::decryptString($stored));
        $this->assertArrayNotHasKey('registration_secret', $record->fresh()?->toArray() ?? []);
    }

    public function test_paused_and_unpaused_are_dispatched_on_their_transitions(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $record = $this->record($user, self::S1, ['status' => 'ACTIVE']);
        $this->portone->subscriptions[self::S1] = $this->t057Active();
        $this->sync($record);
        $this->events = [];

        $this->portone->subscriptions[self::S1] = ['status' => 'PAUSED'] + $this->t057Active();
        $this->assertSame('PAUSED', $this->sync($record)->status);
        $this->assertSame([SubscriptionPaused::class], $this->eventClasses());

        $this->portone->subscriptions[self::S1] = $this->t057Active();
        $this->assertSame('ACTIVE', $this->sync($record)->status);
        $this->assertSame([SubscriptionPaused::class, SubscriptionUnpaused::class], $this->eventClasses());
    }

    public function test_changes_dispatch_one_event_each_and_an_unchanged_sync_dispatches_none(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $record = $this->record($user, 't058-s1-e8f40f18', ['status' => 'ACTIVE'], [['t058-p1-e8f40f18', 2], ['t058-p2-e8f40f18', 1]]);
        $this->portone->subscriptions['t058-s1-e8f40f18'] = $this->t058Active();
        $this->sync($record);
        $this->events = [];

        $this->sync($record);
        $this->assertSame([], $this->eventClasses());

        // A changed status or remainingCount of a discount application and a moved next billing time dispatch nothing.
        $changed = $this->t058Active();
        $changed['discounts'][1]['remainingCount'] = 0;
        $changed['discounts'][1]['status'] = 'EXHAUSTED';
        $changed['nextBillingAt'] = '2027-02-11T03:03:00Z';
        $this->portone->subscriptions['t058-s1-e8f40f18'] = $changed;
        $this->sync($record);
        $this->assertSame([], $this->events);

        // endDate set, items and sendInvoiceEmail changed, one application removed, another added.
        $changed['endDate'] = '2027-01-11';
        $changed['items'] = [['productId' => 't058-p1-e8f40f18', 'quantity' => 3]];
        $changed['sendInvoiceEmail'] = true;
        $changed['discounts'] = [$changed['discounts'][1], ['discountId' => 't058-d-percent-e8f40f18', 'appliedAt' => '2026-12-11T03:03:59.711352Z', 'status' => 'ACTIVE', 'appliesTo' => ['type' => 'PRODUCTS', 'productIds' => ['t058-p1-e8f40f18']], 'duration' => ['type' => 'FOREVER']]];
        $this->portone->subscriptions['t058-s1-e8f40f18'] = $changed;
        $synced = $this->sync($record);

        $this->assertSame([
            [SubscriptionCancelled::class, null],
            [SubscriptionUpdated::class, null],
            [SubscriptionDiscountApplied::class, 't058-d-percent-e8f40f18'],
            [SubscriptionDiscountRemoved::class, 't058-d-percent-e8f40f18'],
        ], array_map(static fn (object $event): array => [$event::class, $event->discountId ?? null], $this->events));
        $this->assertSame([['t058-p1-e8f40f18', 3]], $synced->items()->get()->map(fn (SubscriptionItem $item): array => [$item->product_id, $item->quantity])->all());
        $this->assertNull($synced->fresh()?->discounts[1]['remainingCount']);

        $this->events = [];
        unset($changed['endDate']);
        $this->portone->subscriptions['t058-s1-e8f40f18'] = $changed;
        $this->sync($record);
        $this->assertSame([SubscriptionResumed::class], $this->eventClasses());
    }

    public function test_a_record_with_a_failed_invoice_is_past_due_and_keeps_its_retry_fields(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $retryAt = now()->addDay();
        $record = $this->record($user, self::S1, ['status' => 'PAST_DUE', 'failed_invoice_id' => self::FAILED_INVOICE, 'failed_attempts' => 1, 'next_retry_at' => $retryAt]);
        $this->portone->subscriptions[self::S1] = $this->t057Active();
        $this->portone->invoices[self::FAILED_INVOICE] = $this->failedInvoice();

        $synced = $this->sync($record);

        $this->assertSame(['PAST_DUE', self::FAILED_INVOICE, 1, $retryAt->toDateTimeString()], [$synced->status, $synced->failed_invoice_id, $synced->failed_attempts, $synced->next_retry_at?->toDateTimeString()]);
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame([], $this->eventClasses());
    }

    public function test_a_paid_failed_invoice_completes_its_payment_record_and_clears_the_retry_fields(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $record = $this->record($user, self::S1, ['status' => 'PAST_DUE', 'failed_invoice_id' => self::FAILED_INVOICE, 'failed_attempts' => 2, 'next_retry_at' => now()->addDay()]);
        $this->portone->subscriptions[self::S1] = $this->t057Active();
        $this->portone->invoices[self::FAILED_INVOICE] = $this->failedInvoiceAfterRetry();
        $this->payments->payment(self::FAILED_PAYMENT, 'PAID', totalAmount: 1000, cancelledAmount: 0);

        $synced = $this->sync($record, PaymentEventSource::Webhook);

        $this->assertSame(['ACTIVE', null, 0, null], [$synced->status, $synced->failed_invoice_id, $synced->failed_attempts, $synced->next_retry_at]);
        $payment = Payment::query()->where('payment_id', self::FAILED_PAYMENT)->sole();
        $this->assertSame(['PAID', 1000, 'Pro', true, $record->id, $user->portOneId()], [$payment->status, $payment->amount, $payment->order_name, $payment->for_subscription, $payment->subscription_id, $payment->customer_id]);
        $this->assertSame([PaymentCompleted::class], $this->eventClasses());
        $this->assertSame(PaymentEventSource::Webhook, $this->events[0]->source);
    }

    public function test_a_paid_invoice_without_a_paid_payment_record_gets_one_and_a_paid_record_is_not_looked_up_again(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $record = $this->record($user, self::S1, ['status' => 'ACTIVE']);
        $this->portone->subscriptions[self::S1] = $this->t057Active();
        $this->portone->lists[self::S1] = [$this->firstInvoice(), $this->failedInvoice()];
        $this->payments->payment(self::FIRST_PAYMENT, 'PAID', totalAmount: 1000, cancelledAmount: 0);

        $this->sync($record);

        $payment = Payment::query()->sole();
        $this->assertSame([self::FIRST_PAYMENT, 'PAID', true, $record->id], [$payment->payment_id, $payment->status, $payment->for_subscription, $payment->subscription_id]);
        $this->assertSame(PaymentEventSource::Subscription, $this->events[0]->source);
        $this->payments->assertLookedUp(self::FIRST_PAYMENT, 1);

        $this->sync($record);
        $this->payments->assertLookedUp(self::FIRST_PAYMENT, 1);
        $this->assertSame(1, Payment::query()->count());
    }

    public function test_a_pending_record_of_a_paid_invoice_is_completed_and_an_unpaid_lookup_does_not_stop_the_sync(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $record = $this->record($user, self::S1, ['status' => 'ACTIVE']);
        $this->portone->subscriptions[self::S1] = $this->t057Active();
        // A refunded invoice payment stays on a PAID invoice (T-057 U12); its payment is not PAID at PortOne.
        $this->portone->lists[self::S1] = [$this->firstInvoice(), ['payment' => ['paymentId' => self::FAILED_PAYMENT]] + $this->failedInvoiceAfterRetry()];
        $this->payments->payment(self::FIRST_PAYMENT, 'CANCELLED', totalAmount: 1000, cancelledAmount: 1000);
        $this->payments->payment(self::FAILED_PAYMENT, 'PAID', totalAmount: 1000, cancelledAmount: 0);

        $this->sync($record);

        $this->assertSame(['PENDING', 'PAID'], Payment::query()->orderBy('id')->pluck('status')->all());
    }

    public function test_a_missing_api_secret_or_a_portone_refusal_changes_nothing(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $record = $this->record($user, self::S1, ['status' => 'ACTIVE']);

        $this->app->instance(SubscriptionGateway::class, new PortOneGateway);
        $this->assertInstanceOf(ConfigurationException::class, $this->caught(fn () => $this->sync($record)));

        $this->app->instance(SubscriptionGateway::class, $this->portone);
        $refusal = new UnknownException('getSubscription', 'PortOne returned an error response.', 409, '{"type":"SUBSCRIPTION_NOT_FOUND"}', null, 'SUBSCRIPTION_NOT_FOUND');
        $this->portone->failures['getSubscription'] = $refusal;
        $this->assertSame($refusal, $this->caught(fn () => $this->sync($record)));

        $this->assertSame(['ACTIVE', null], [$record->fresh()?->status, $record->fresh()?->interval]);
        $this->assertSame([['t057-product-8d5d0117', 1]], SubscriptionItem::query()->get()->map(fn (SubscriptionItem $item): array => [$item->product_id, $item->quantity])->all());
        $this->assertSame([], $this->events);
    }

    public function test_the_sync_command_syncs_every_open_record_continues_after_a_failure_and_exits_with_a_failure_code(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $failing = $this->record($user, 'missing', ['status' => 'ACTIVE']);
        $open = $this->record($user, self::S1, ['status' => 'PAST_DUE', 'failed_invoice_id' => self::FAILED_INVOICE, 'failed_attempts' => 1]);
        $this->record($user, 'ended', ['status' => 'ENDED']);
        $this->record($user, 'expired', ['status' => 'EXPIRED']);
        $this->portone->subscriptions[self::S1] = $this->t057Active();
        $this->portone->invoices[self::FAILED_INVOICE] = $this->failedInvoiceAfterRetry();
        $this->payments->payment(self::FAILED_PAYMENT, 'PAID', totalAmount: 1000, cancelledAmount: 0);

        $this->artisan('portone:sync-subscriptions')->assertExitCode(1);

        $this->assertSame(['ACTIVE', null], [$open->fresh()?->status, $open->fresh()?->failed_invoice_id]);
        $this->assertSame('ACTIVE', $failing->fresh()?->status);
        $this->assertSame(['getSubscription missing', 'getSubscription '.self::S1, 'getSubscriptionInvoice '.self::FAILED_INVOICE, 'getSubscriptionInvoices '.self::S1], $this->portone->requests);
        $this->assertSame([PaymentCompleted::class], $this->eventClasses());
        $this->assertSame(PaymentEventSource::Subscription, $this->events[0]->source);

        $this->portone->subscriptions['missing'] = $this->t057Active();
        $this->artisan('portone:sync-subscriptions')->assertExitCode(0);
    }

    public function test_the_package_schedules_nothing(): void
    {
        $this->assertSame([], $this->app->make(Schedule::class)->events());
    }

    public function test_the_subscriptions_relation_lists_the_models_records_newest_first(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $other = SubscriptionSyncUser::query()->create();
        $first = $this->record($user, 'a', ['status' => 'ACTIVE']);
        $this->travel(1)->minutes();
        $second = $this->record($user, 'b', ['status' => 'ACTIVE']);
        $this->record($other, 'c', ['status' => 'ACTIVE']);

        $this->assertSame([$second->id, $first->id], $user->subscriptions()->pluck('id')->all());
    }

    public function test_a_billing_key_registered_on_a_subscription_customer_with_an_open_subscription_cannot_be_deleted(): void
    {
        $gateway = new SyncBillingKeyGateway;
        $this->app->instance(BillingKeyGateway::class, $gateway);
        $user = SubscriptionSyncUser::query()->create();
        $key = $this->issuedKey($user);
        $record = $this->record($user, self::S1, ['status' => 'ACTIVE']);
        Customer::query()->where('customer_id', $user->portOneId())->update(['subscription_billing_key_id' => $key->id]);

        foreach (['INCOMPLETE', 'ACTIVE', 'PAST_DUE', 'PAUSED'] as $status) {
            $record->forceFill(['status' => $status])->save();
            $this->assertInstanceOf(InvalidBillingKeyException::class, $this->caught(fn () => $user->deleteBillingKey($key->issue_id, 'Card removed')), $status);
        }

        $this->assertSame([], $gateway->requests);
        $record->forceFill(['status' => 'ENDED'])->save();

        $this->assertSame('DELETED', $user->deleteBillingKey($key->issue_id, 'Card removed')->status);
        $this->assertSame([['deleteBillingKey', 'Card removed']], $gateway->requests);
    }

    public function test_a_subscription_invoice_payment_is_never_a_duplicate_and_does_not_count_against_ordinary_payments(): void
    {
        $user = SingleSubscriptionSyncUser::query()->create();
        $order = $user->preparePayment(100, 'Order A');
        $this->payments->payment($order->payment_id, 'PAID', totalAmount: 100, cancelledAmount: 0);
        $this->assertSame('PAID', $user->completePayment($order->payment_id)->status);

        $record = $this->record($user, self::S1, ['status' => 'ACTIVE']);
        $this->portone->subscriptions[self::S1] = $this->t057Active();
        $this->portone->lists[self::S1] = [$this->firstInvoice()];
        $this->payments->payment(self::FIRST_PAYMENT, 'PAID', totalAmount: 1000, cancelledAmount: 0);

        $this->sync($record);

        $this->assertSame('PAID', Payment::query()->where('payment_id', self::FIRST_PAYMENT)->sole()->status);
        $this->payments->assertNothingCancelled();

        $second = $user->preparePayment(100, 'Order B');
        $this->payments->payment($second->payment_id, 'PAID', totalAmount: 100, cancelledAmount: 0);
        $this->caught(fn () => $user->completePayment($second->payment_id));
        $this->assertSame('DUPLICATE_CANCELLED', $second->fresh()?->status);
    }

    public function test_subscription_events_are_dispatched_after_commit_and_discarded_on_rollback(): void
    {
        $user = SubscriptionSyncUser::query()->create();
        $record = $this->record($user, self::S1, ['status' => 'INCOMPLETE']);
        $this->portone->subscriptions[self::S1] = $this->t057Active();

        $this->caught(fn () => DB::transaction(function () use ($record): void {
            $this->sync($record);
            $this->assertSame([], $this->events);

            throw new \RuntimeException('rollback');
        }));

        $this->assertSame([], $this->events);
        $this->assertSame('INCOMPLETE', $record->fresh()?->status);

        $this->sync($record);
        $this->assertSame([SubscriptionStarted::class], $this->eventClasses());
        $this->assertSame($record->id, $this->firstEvent()->subscription->id);
    }

    /**
     * @return list<array{0: int, 1: string, 2: int, 3: bool}> key, product, quantity, and whether removed_at is set
     */
    private function history(Subscription $record): array
    {
        return array_values($record->itemHistory()->get()->map(fn (SubscriptionItem $item): array => [$item->id, $item->product_id, $item->quantity, $item->removed_at !== null])->all());
    }

    private function sync(Subscription $record, PaymentEventSource $source = PaymentEventSource::Subscription): Subscription
    {
        return $this->app->make(SubscriptionOperations::class)->sync($record->id, $source);
    }

    /**
     * A record as EL-103 leaves it: its items are those it was created with.
     *
     * @param  array<string, mixed>  $values
     * @param  list<array{0: string, 1: int}>  $items
     */
    private function record(SubscriptionSyncUser $user, string $portoneId, array $values, array $items = [['t057-product-8d5d0117', 1]]): Subscription
    {
        $user->createOrGetPortOneCustomerId();

        $record = Subscription::query()->create([
            'billable_type' => $user->getMorphClass(),
            'billable_id' => (string) $user->getKey(),
            'portone_subscription_id' => $portoneId,
            'name' => 'Pro',
            'discounts' => [],
            ...$values,
        ]);

        foreach ($items as [$productId, $quantity]) {
            SubscriptionItem::query()->create(['subscription_id' => $record->id, 'product_id' => $productId, 'quantity' => $quantity]);
        }

        return $record->refresh();
    }

    private function issuedKey(SubscriptionSyncUser $user): BillingKey
    {
        return BillingKey::query()->create([
            'issue_id' => 'bk-'.$user->getKey(),
            'billable_type' => $user->getMorphClass(),
            'billable_id' => (string) $user->getKey(),
            'customer_id' => $user->createOrGetPortOneCustomerId(),
            'issue_name' => 'Card',
            'billing_key' => Crypt::encryptString('billing-key-00000000-0000-0000-0000-000000000001'),
            'status' => 'ISSUED',
            'issued_at' => now(),
        ]);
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
        return ['id' => self::S1, 'customerId' => 't057-c1-8d5d0117', 'items' => [['productId' => 't057-product-8d5d0117', 'quantity' => 1]], 'interval' => ['unit' => 'MONTH', 'count' => 1], 'billStartDate' => '2026-12-10', 'anchorDate' => '2026-12-10', 'anchorTime' => '16:13', 'lastBilledAt' => '2026-12-10T07:13:01.937771Z', 'nextBillingAt' => '2027-01-10T07:13:00Z', 'discounts' => [], 'sendInvoiceEmail' => false, 'status' => 'ACTIVE', 'metadata' => [], 'paymentOptions' => [], 'isTest' => true, 'createdAt' => '2026-12-10T07:13:01.859303Z', 'updatedAt' => '2026-12-10T07:13:02.374911Z'];
    }

    /** @return array<string, mixed> */
    private function t057Ended(): array
    {
        return ['id' => 't057-s3-8d5d0117', 'customerId' => 't057-c3-8d5d0117', 'items' => [['productId' => 't057-product-8d5d0117', 'quantity' => 1]], 'interval' => ['unit' => 'MONTH', 'count' => 1], 'billStartDate' => '2026-12-10', 'endDate' => '2026-12-11', 'anchorDate' => '2026-12-10', 'anchorTime' => '16:15', 'lastBilledAt' => '2026-12-10T07:15:49.05638Z', 'discounts' => [], 'sendInvoiceEmail' => false, 'status' => 'ENDED', 'endedAt' => '2026-12-10T15:00:04.724843Z', 'endReason' => 'END_DATE_REACHED', 'metadata' => [], 'paymentOptions' => [], 'isTest' => true];
    }

    /** @return array<string, mixed> */
    private function t058Active(): array
    {
        return ['id' => 't058-s1-e8f40f18', 'customerId' => 't058-c1-e8f40f18', 'items' => [['productId' => 't058-p1-e8f40f18', 'quantity' => 2], ['productId' => 't058-p2-e8f40f18', 'quantity' => 1]], 'interval' => ['unit' => 'MONTH', 'count' => 1], 'billStartDate' => '2026-12-11', 'anchorDate' => '2026-12-11', 'anchorTime' => '12:03', 'lastBilledAt' => '2026-12-11T03:03:59.963613Z', 'nextBillingAt' => '2027-01-11T03:03:00Z', 'discounts' => [['discountId' => 't058-d-percent-e8f40f18', 'appliedAt' => '2026-12-11T03:03:59.711352Z', 'remainingCount' => 0, 'status' => 'EXHAUSTED', 'appliesTo' => ['type' => 'SUBSCRIPTION'], 'duration' => ['type' => 'ONCE']], ['discountId' => 't058-d-amount-e8f40f18', 'appliedAt' => '2026-12-11T03:03:59.711352Z', 'remainingCount' => 1, 'status' => 'ACTIVE', 'appliesTo' => ['type' => 'PRODUCTS', 'productIds' => ['t058-p2-e8f40f18']], 'duration' => ['type' => 'CYCLES', 'count' => 2]]], 'sendInvoiceEmail' => false, 'status' => 'ACTIVE', 'metadata' => [], 'paymentOptions' => [], 'isTest' => true];
    }

    /** @return array<string, mixed> */
    private function firstInvoice(): array
    {
        return ['id' => self::FIRST_INVOICE, 'subscriptionId' => self::S1, 'customerId' => 't057-c1-8d5d0117', 'sequence' => 1, 'regenerationSeq' => 0, 'status' => 'PAID', 'source' => 'AUTO', 'billingAt' => '2026-12-10T07:13:00Z', 'currency' => 'KRW', 'supplyAmount' => 909, 'vatAmount' => 91, 'totalAmount' => 1000, 'method' => 'CARD_BILLING', 'payment' => ['paymentId' => self::FIRST_PAYMENT, 'attemptCount' => 1, 'lastAttemptedAt' => '2026-12-10T07:13:02.324438Z', 'refunds' => []], 'paidAt' => '2026-12-10T07:13:02.324438Z'];
    }

    /** @return array<string, mixed> */
    private function failedInvoice(): array
    {
        return ['id' => self::FAILED_INVOICE, 'subscriptionId' => self::S1, 'customerId' => 't057-c1-8d5d0117', 'sequence' => 2, 'regenerationSeq' => 0, 'status' => 'FAILED', 'source' => 'AUTO', 'billingAt' => '2027-01-10T07:13:00Z', 'currency' => 'KRW', 'supplyAmount' => 909, 'vatAmount' => 91, 'totalAmount' => 1000, 'method' => 'CARD_BILLING', 'payment' => ['paymentId' => self::FAILED_PAYMENT, 'failure' => ['type' => 'PG_PROVIDER', 'pgCode' => 'LOOP_TEST_FAILURE', 'reason' => 'OTHER'], 'attemptCount' => 1, 'refunds' => []]];
    }

    /** @return array<string, mixed> */
    private function failedInvoiceAfterRetry(): array
    {
        return ['status' => 'PAID', 'payment' => ['paymentId' => self::FAILED_PAYMENT, 'attemptCount' => 2, 'lastAttemptedAt' => '2026-12-10T07:13:18.264043Z', 'refunds' => []], 'paidAt' => '2026-12-10T07:13:18.264043Z'] + $this->failedInvoice();
    }

    /**
     * @phpstan-impure
     */
    private function firstEvent(): object
    {
        return $this->events[0] ?? throw new \LogicException('No event was dispatched.');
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

class SubscriptionSyncUser extends Model
{
    use Billable;

    protected $table = 'subscription_sync_users';

    public $timestamps = false;

    protected $guarded = [];
}

class SingleSubscriptionSyncUser extends SubscriptionSyncUser
{
    public function allowsOnlyOnePaidPayment(): bool
    {
        return true;
    }
}

final class FakeSubscriptionGateway implements SubscriptionGateway
{
    /** @var array<string, array<string, mixed>> */
    public array $subscriptions = [];

    /** @var array<string, array<string, mixed>> */
    public array $invoices = [];

    /** @var array<string, list<array<string, mixed>>> */
    public array $lists = [];

    /** @var array<string, Throwable> */
    public array $failures = [];

    /** @var list<string> */
    public array $requests = [];

    public function subscription(string $subscriptionId): array
    {
        $this->requests[] = 'getSubscription '.$subscriptionId;

        if (isset($this->failures['getSubscription'])) {
            throw $this->failures['getSubscription'];
        }

        return $this->subscriptions[$subscriptionId] ?? throw new UnknownException('getSubscription', 'PortOne returned an error response.', 404, '{"type":"SUBSCRIPTION_NOT_FOUND"}', null, 'SUBSCRIPTION_NOT_FOUND');
    }

    public function subscriptionInvoice(string $invoiceId): array
    {
        $this->requests[] = 'getSubscriptionInvoice '.$invoiceId;

        return $this->invoices[$invoiceId] ?? throw new \LogicException('The test set no invoice '.$invoiceId);
    }

    public function subscriptionInvoices(string $subscriptionId): array
    {
        $this->requests[] = 'getSubscriptionInvoices '.$subscriptionId;

        return $this->lists[$subscriptionId] ?? [];
    }
}

final class SyncBillingKeyGateway implements BillingKeyGateway
{
    /** @var list<list<string>> */
    public array $requests = [];

    public function assertConfigured(): void {}

    public function billingKeyInfo(#[\SensitiveParameter] string $billingKey): GatewayBillingKey
    {
        throw new \LogicException('Not used.');
    }

    public function deleteBillingKey(#[\SensitiveParameter] string $billingKey, string $reason): void
    {
        $this->requests[] = ['deleteBillingKey', $reason];
    }

    public function payWithBillingKey(string $paymentId, #[\SensitiveParameter] string $billingKey, string $orderName, int $amount): void
    {
        throw new \LogicException('Not used.');
    }
}

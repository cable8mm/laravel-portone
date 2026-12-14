<?php

declare(strict_types=1);

namespace Tests\Unit;

use Cable8mm\LaravelPortone\Concerns\Billable;
use Cable8mm\LaravelPortone\Coupon;
use Cable8mm\LaravelPortone\DiscountDuration;
use Cable8mm\LaravelPortone\Events\PaymentCompleted;
use Cable8mm\LaravelPortone\Events\SubscriptionStarted;
use Cable8mm\LaravelPortone\Exceptions\ConfigurationException;
use Cable8mm\LaravelPortone\Exceptions\InvalidBillingKeyException;
use Cable8mm\LaravelPortone\Exceptions\InvalidCouponException;
use Cable8mm\LaravelPortone\Models\BillingKey;
use Cable8mm\LaravelPortone\Models\Customer;
use Cable8mm\LaravelPortone\Models\Payment;
use Cable8mm\LaravelPortone\Models\Subscription;
use Cable8mm\LaravelPortone\Models\SubscriptionItem;
use Cable8mm\LaravelPortone\PortOneGateway;
use Cable8mm\LaravelPortone\PortOneServiceProvider;
use Cable8mm\LaravelPortone\SubscriptionGateway;
use Cable8mm\LaravelPortone\Testing\FakePaymentGateway;
use Cable8mm\PortonePhp\Exception\UnknownException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Throwable;

/**
 * T-061: subscription start (EL-079, EL-100, EL-113 to EL-115, FR-168 to FR-171, FR-187, ERR-024, ERR-028 to ERR-031,
 * AC-116 to AC-118, AC-130, AC-137).
 *
 * Every PortOne value below is traced to probes/2026-12-11-subscription-changes/observation.json (T-058):
 * - createSubscription S1 (P1 x2, P2 x1, a SUBSCRIPTION ONCE and a PRODUCTS CYCLES 2 discount): the request shape of the
 *   discounts and the response subscription; S2 (two products, no discount) has discounts [].
 * - The first invoice of S1: PAID, totalAmount 3780, payment.paymentId 01a2630ebcdb7617baff9c0f01201a59.
 * - getSubscriptionDiscount: the discount (id, type, value, redeemBy, archived); an unknown id is a 404
 *   SUBSCRIPTION_DISCOUNT_NOT_FOUND; a redeemBy of today is accepted, and refused from the next day.
 * - A refused createSubscription: 409 SUBSCRIPTION_INTERVAL_MISMATCH (UnknownException).
 */
class SubscriptionStartTest extends TestCase
{
    private const SUBSCRIPTION = 't058-s1-e8f40f18';

    private const P1 = 't058-p1-e8f40f18';

    private const P2 = 't058-p2-e8f40f18';

    private const PAYMENT = '01a2630ebcdb7617baff9c0f01201a59';

    private const BILLING_KEY = 'billing-key-00000000-0000-0000-0000-000000000001';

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

        Schema::create('subscription_start_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
        });

        $this->payments = FakePaymentGateway::bind();
        $this->portone = new FakeSubscriptionGateway;
        $this->app->instance(SubscriptionGateway::class, $this->portone);

        Event::listen([PaymentCompleted::class, 'Cable8mm\LaravelPortone\Events\Subscription*'], function (string|object $name, array $payload = []): void {
            $this->events[] = is_object($name) ? $name : $payload[0];
        });

        $this->travelTo(Carbon::parse('2026-12-11 03:03:58'));
    }

    public function test_subscribe_registers_the_billing_key_creates_the_subscription_and_returns_an_active_record(): void
    {
        $user = StartUser::query()->create(['name' => 'Kim', 'email' => 'kim@example.com']);
        $key = $this->issuedKey($user);
        $this->started([['productId' => self::P1, 'quantity' => 1], ['productId' => self::P2, 'quantity' => 2]]);

        $subscription = $user->subscribe($key->issue_id, 'Pro', [self::P1 => 1, self::P2 => 2]);

        $customerId = $user->portOneId();
        $this->assertIsString($customerId);
        $this->assertSame([
            'createSubscriptionCustomer '.$customerId,
            'createSubscription '.$customerId,
            'getSubscription '.self::SUBSCRIPTION,
            'getSubscriptionInvoices '.self::SUBSCRIPTION,
        ], $this->portone->requests);
        $this->assertSame([['customerId' => $customerId, 'name' => 'Kim', 'email' => 'kim@example.com', 'billingKey' => self::BILLING_KEY]], $this->portone->customers);
        $this->assertSame([[
            'customerId' => $customerId,
            'items' => [['productId' => self::P1, 'quantity' => 1], ['productId' => self::P2, 'quantity' => 2]],
            'discounts' => [],
            'sendInvoiceEmail' => null,
        ]], $this->portone->created);

        $this->assertSame(['ACTIVE', 'Pro', self::SUBSCRIPTION, '1 MONTH'], [$subscription->status, $subscription->name, $subscription->portone_subscription_id, $subscription->interval]);
        $this->assertSame([[self::P1, 1], [self::P2, 2]], $subscription->items()->get()->map(fn (SubscriptionItem $item): array => [$item->product_id, $item->quantity])->all());
        $this->assertSame($key->id, Customer::query()->sole()->subscription_billing_key_id);
        $this->assertTrue($subscription->billable()->first()?->is($user));

        $payment = Payment::query()->where('payment_id', self::PAYMENT)->sole();
        $this->assertSame(['PAID', 3780, true, $subscription->id], [$payment->status, $payment->amount, $payment->for_subscription, $payment->subscription_id]);
        $this->assertSame([SubscriptionStarted::class, PaymentCompleted::class], $this->eventClasses());
    }

    public function test_a_list_entry_without_a_key_is_a_product_with_quantity_one_and_send_invoice_email_is_passed(): void
    {
        $user = StartUser::query()->create();
        $key = $this->issuedKey($user);
        $this->started([['productId' => self::P1, 'quantity' => 1], ['productId' => self::P2, 'quantity' => 2]]);

        $user->subscribe($key->issue_id, 'Pro', [self::P1, self::P2 => 2], sendInvoiceEmail: false);

        $this->assertSame([['productId' => self::P1, 'quantity' => 1], ['productId' => self::P2, 'quantity' => 2]], $this->portone->created[0]['items']);
        $this->assertFalse($this->portone->created[0]['sendInvoiceEmail']);
    }

    public function test_the_customer_name_defaults_to_the_customer_id_and_the_email_to_null_and_both_can_be_overridden(): void
    {
        $user = StartUser::query()->create();
        $this->started([['productId' => self::P1, 'quantity' => 1]]);
        $user->subscribe($this->issuedKey($user)->issue_id, 'Pro', [self::P1]);

        $this->assertSame([$user->portOneId(), null], [$this->portone->customers[0]['name'], $this->portone->customers[0]['email']]);

        $custom = CustomNameStartUser::query()->create(['name' => 'Kim']);
        $this->portone->createResponse['id'] = 't058-s2-e8f40f18';
        $custom->subscribe($this->issuedKey($custom)->issue_id, 'Pro', [self::P1]);

        $this->assertSame(['Store customer', 'billing@example.com'], [$this->portone->customers[1]['name'], $this->portone->customers[1]['email']]);
    }

    public function test_an_empty_name_no_items_or_a_quantity_below_one_throws_and_sends_nothing(): void
    {
        $user = StartUser::query()->create();
        $key = $this->issuedKey($user);
        Customer::query()->delete();

        foreach ([
            ['', [self::P1]],
            ['Pro', []],
            ['Pro', [self::P1 => 0]],
            ['Pro', [self::P1 => '1']],
        ] as [$name, $items]) {
            $this->assertInstanceOf(\InvalidArgumentException::class, $this->caught(fn () => $user->subscribe($key->issue_id, $name, $items)));
        }

        $this->assertInstanceOf(\InvalidArgumentException::class, $this->caught(fn () => $user->subscribe($key->issue_id, 'Pro', [self::P1], ['WELCOME'])));
        $this->assertSame([], $this->portone->requests);
        $this->assertSame(0, Customer::query()->count());
        $this->assertSame(0, Subscription::query()->count());
    }

    public function test_a_billing_key_that_is_not_issued_or_belongs_to_another_model_throws_and_sends_nothing(): void
    {
        $user = StartUser::query()->create();
        $other = StartUser::query()->create();
        $pending = $this->issuedKey($user, 'bk-pending');
        $pending->forceFill(['status' => 'PENDING', 'billing_key' => null])->save();
        $deleted = $this->issuedKey($user, 'bk-deleted');
        $deleted->forceFill(['status' => 'DELETED'])->save();
        $othersKey = $this->issuedKey($other, 'bk-other');

        foreach (['bk-pending', 'bk-deleted', $othersKey->issue_id, 'bk-unknown'] as $issueId) {
            $this->assertInstanceOf(InvalidBillingKeyException::class, $this->caught(fn () => $user->subscribe($issueId, 'Pro', [self::P1])));
        }

        $this->assertSame([], $this->portone->requests);
        $this->assertSame(0, Subscription::query()->count());
        $this->assertNull(Customer::query()->where('billable_id', (string) $user->getKey())->value('subscription_billing_key_id'));
    }

    public function test_a_missing_api_secret_throws_sends_nothing_and_creates_no_customer_record(): void
    {
        $this->app->instance(SubscriptionGateway::class, new PortOneGateway);
        $user = StartUser::query()->create();
        $key = $this->issuedKey($user);
        Customer::query()->delete();

        $this->assertInstanceOf(ConfigurationException::class, $this->caught(fn () => $user->subscribe($key->issue_id, 'Pro', [self::P1])));
        $this->assertSame(0, Customer::query()->count());
        $this->assertSame(0, Subscription::query()->count());
    }

    public function test_coupons_are_checked_first_and_sent_with_create_subscription(): void
    {
        $user = StartUser::query()->create();
        $key = $this->issuedKey($user);
        $this->portone->discounts = [
            't058-d-percent-e8f40f18' => ['id' => 't058-d-percent-e8f40f18', 'name' => 'T-058 10%', 'type' => 'PERCENT', 'value' => 10, 'archived' => false],
            't058-d-amount-e8f40f18' => ['id' => 't058-d-amount-e8f40f18', 'name' => 'T-058 300 KRW', 'type' => 'AMOUNT', 'value' => 300, 'redeemBy' => '2026-12-11', 'archived' => false],
        ];
        $this->started([['productId' => self::P1, 'quantity' => 2], ['productId' => self::P2, 'quantity' => 1]], $this->t058Discounts());

        $subscription = $user->subscribe($key->issue_id, 'Pro', [self::P1 => 2, self::P2 => 1], [
            new Coupon('t058-d-percent-e8f40f18', DiscountDuration::once()),
            new Coupon('t058-d-amount-e8f40f18', DiscountDuration::cycles(2), [self::P2]),
        ]);

        $this->assertSame(['getSubscriptionDiscount t058-d-percent-e8f40f18', 'getSubscriptionDiscount t058-d-amount-e8f40f18'], array_slice($this->portone->requests, 0, 2));
        $this->assertSame([
            ['discountId' => 't058-d-percent-e8f40f18', 'appliesTo' => ['type' => 'SUBSCRIPTION'], 'duration' => ['type' => 'ONCE']],
            ['discountId' => 't058-d-amount-e8f40f18', 'appliesTo' => ['type' => 'PRODUCTS', 'productIds' => [self::P2]], 'duration' => ['type' => 'CYCLES', 'count' => 2]],
        ], $this->portone->created[0]['discounts']);
        $this->assertSame(['t058-d-percent-e8f40f18', 't058-d-amount-e8f40f18'], array_column($subscription->discounts, 'discountId'));
        $this->assertSame([SubscriptionStarted::class, PaymentCompleted::class], $this->eventClasses());
        $this->assertSame(['type' => 'FOREVER'], DiscountDuration::forever()->toPortOne());
        $this->assertInstanceOf(\InvalidArgumentException::class, $this->caught(fn () => DiscountDuration::cycles(0)));
        $this->assertInstanceOf(\InvalidArgumentException::class, $this->caught(fn () => new Coupon('', DiscountDuration::once())));
    }

    public function test_a_coupon_whose_discount_is_missing_archived_or_past_redeem_by_throws_with_the_discount_id_before_any_write(): void
    {
        $user = StartUser::query()->create();
        $key = $this->issuedKey($user);
        Customer::query()->delete();
        $this->portone->discounts = [
            't058-d-archived-e8f40f18' => ['id' => 't058-d-archived-e8f40f18', 'name' => 'T-058 archived', 'type' => 'PERCENT', 'value' => 5, 'archived' => true],
            't058-d-today-e8f40f18' => ['id' => 't058-d-today-e8f40f18', 'name' => 'T-058 today', 'type' => 'PERCENT', 'value' => 5, 'redeemBy' => '2026-12-11', 'archived' => false],
        ];

        // 2026-12-12 00:24 Asia/Seoul: the redeemBy 2026-12-11 discount has passed (T-058 check phase).
        $this->travelTo(Carbon::parse('2026-12-11 15:24:37'));

        foreach (['t058-d-missing', 't058-d-archived-e8f40f18', 't058-d-today-e8f40f18'] as $discountId) {
            $exception = $this->caught(fn () => $user->subscribe($key->issue_id, 'Pro', [self::P1], [new Coupon($discountId, DiscountDuration::forever())]));

            $this->assertInstanceOf(InvalidCouponException::class, $exception);
            $this->assertSame($discountId, $exception->discountId());
        }

        $this->assertSame(['getSubscriptionDiscount t058-d-missing', 'getSubscriptionDiscount t058-d-archived-e8f40f18', 'getSubscriptionDiscount t058-d-today-e8f40f18'], $this->portone->requests);
        $this->assertSame(0, Customer::query()->count());
        $this->assertSame(0, Subscription::query()->count());
    }

    public function test_a_failure_after_create_subscription_keeps_the_record_and_a_later_sync_completes_it_without_cancelling(): void
    {
        $user = StartUser::query()->create();
        $key = $this->issuedKey($user);
        $this->started([['productId' => self::P1, 'quantity' => 1]]);
        $refusal = new UnknownException('getSubscription', 'PortOne returned an error response.', 500, '{"type":"UNKNOWN"}', null, 'UNKNOWN');
        $this->portone->failures['getSubscription'] = $refusal;

        $this->assertSame($refusal, $this->caught(fn () => $user->subscribe($key->issue_id, 'Pro', [self::P1])));

        $record = Subscription::query()->sole();
        $this->assertSame(['INCOMPLETE', self::SUBSCRIPTION, 'Pro'], [$record->status, $record->portone_subscription_id, $record->name]);
        $this->assertSame([], $this->events);

        unset($this->portone->failures['getSubscription']);
        $this->artisan('portone:sync-subscriptions')->assertExitCode(0);

        $this->assertSame('ACTIVE', $record->fresh()?->status);
        $this->assertSame([SubscriptionStarted::class, PaymentCompleted::class], $this->eventClasses());
        $this->assertSame([], array_values(array_filter($this->portone->requests, static fn (string $request): bool => str_starts_with($request, 'cancel'))));
    }

    public function test_a_refused_create_subscription_is_thrown_unwrapped_and_creates_no_subscription_record(): void
    {
        $user = StartUser::query()->create();
        $key = $this->issuedKey($user);
        $refusal = new UnknownException('createSubscription', 'PortOne returned an error response.', 409, '{"type":"SUBSCRIPTION_INTERVAL_MISMATCH"}', null, 'SUBSCRIPTION_INTERVAL_MISMATCH');
        $this->portone->failures['createSubscription'] = $refusal;

        $this->assertSame($refusal, $this->caught(fn () => $user->subscribe($key->issue_id, 'Pro', [self::P1, 't058-p3-e8f40f18'])));
        $this->assertSame(0, Subscription::query()->count());
        $this->assertSame(0, SubscriptionItem::query()->count());
        $this->assertSame([], $this->events);
    }

    /**
     * Makes createSubscription return the T-058 S1 subscription with the given items and discounts, its first invoice PAID.
     *
     * @param  list<array{productId: string, quantity: int}>  $items
     * @param  list<array<string, mixed>>  $discounts
     */
    private function started(array $items, array $discounts = []): void
    {
        $this->portone->createResponse = [
            'id' => self::SUBSCRIPTION, 'customerId' => 't058-c1-e8f40f18', 'items' => $items, 'interval' => ['unit' => 'MONTH', 'count' => 1],
            'billStartDate' => '2026-12-11', 'anchorDate' => '2026-12-11', 'anchorTime' => '12:03', 'lastBilledAt' => '2026-12-11T03:03:59.963613Z',
            'nextBillingAt' => '2027-01-11T03:03:00Z', 'discounts' => $discounts, 'sendInvoiceEmail' => false, 'status' => 'ACTIVE',
            'metadata' => [], 'paymentOptions' => [], 'isTest' => true, 'createdAt' => '2026-12-11T03:03:59.711352Z', 'updatedAt' => '2026-12-11T03:04:00.346314Z',
        ];
        $this->portone->lists[self::SUBSCRIPTION] = [[
            'id' => 'inv-01a2630e-bcdb-7617-baff-9c0f01201a59', 'subscriptionId' => self::SUBSCRIPTION, 'customerId' => 't058-c1-e8f40f18',
            'sequence' => 1, 'regenerationSeq' => 0, 'status' => 'PAID', 'source' => 'AUTO', 'billingAt' => '2026-12-11T03:03:00Z',
            'currency' => 'KRW', 'supplyAmount' => 3436, 'vatAmount' => 344, 'totalAmount' => 3780, 'method' => 'CARD_BILLING',
            'payment' => ['paymentId' => self::PAYMENT, 'attemptCount' => 1, 'lastAttemptedAt' => '2026-12-11T03:04:00.296884597Z', 'refunds' => []],
            'paidAt' => '2026-12-11T03:04:00.296884597Z',
        ]];
        $this->payments->payment(self::PAYMENT, 'PAID', totalAmount: 3780, cancelledAmount: 0);
    }

    /** @return list<array<string, mixed>> */
    private function t058Discounts(): array
    {
        return [
            ['discountId' => 't058-d-percent-e8f40f18', 'appliedAt' => '2026-12-11T03:03:59.711352Z', 'remainingCount' => 0, 'status' => 'EXHAUSTED', 'appliesTo' => ['type' => 'SUBSCRIPTION'], 'duration' => ['type' => 'ONCE']],
            ['discountId' => 't058-d-amount-e8f40f18', 'appliedAt' => '2026-12-11T03:03:59.711352Z', 'remainingCount' => 1, 'status' => 'ACTIVE', 'appliesTo' => ['type' => 'PRODUCTS', 'productIds' => [self::P2]], 'duration' => ['type' => 'CYCLES', 'count' => 2]],
        ];
    }

    private function issuedKey(StartUser $user, ?string $issueId = null): BillingKey
    {
        return BillingKey::query()->create([
            'issue_id' => $issueId ?? 'bk-'.$user->getKey(),
            'billable_type' => $user->getMorphClass(),
            'billable_id' => (string) $user->getKey(),
            'customer_id' => $user->createOrGetPortOneCustomerId(),
            'issue_name' => 'Card',
            'billing_key' => Crypt::encryptString(self::BILLING_KEY),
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

class StartUser extends Model
{
    use Billable;

    protected $table = 'subscription_start_users';

    public $timestamps = false;

    protected $guarded = [];
}

class CustomNameStartUser extends StartUser
{
    public function getMorphClass(): string
    {
        return StartUser::class;
    }

    public function portoneCustomerName(): string
    {
        return 'Store customer';
    }

    public function portoneCustomerEmail(): ?string
    {
        return 'billing@example.com';
    }
}

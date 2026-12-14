<?php

declare(strict_types=1);

namespace Tests\Unit;

use Cable8mm\LaravelPortone\Concerns\Billable;
use Cable8mm\LaravelPortone\Coupon;
use Cable8mm\LaravelPortone\DiscountDuration;
use Cable8mm\LaravelPortone\Events\PaymentCompleted;
use Cable8mm\LaravelPortone\Events\PaymentEventSource;
use Cable8mm\LaravelPortone\Events\SubscriptionStarted;
use Cable8mm\LaravelPortone\Exceptions\ConfigurationException;
use Cable8mm\LaravelPortone\Exceptions\InvalidCouponException;
use Cable8mm\LaravelPortone\Exceptions\InvalidSubscriptionStatusException;
use Cable8mm\LaravelPortone\Models\Payment;
use Cable8mm\LaravelPortone\Models\Subscription;
use Cable8mm\LaravelPortone\PortOneServiceProvider;
use Cable8mm\LaravelPortone\SubscriptionGateway;
use Cable8mm\LaravelPortone\Testing\FakePaymentGateway;
use Cable8mm\LaravelPortone\Testing\SignedWebhook;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Throwable;

/**
 * T-064: subscription pre-registration (EL-103, EL-104, FR-190, FR-191, FLOW-009, AC-132).
 *
 * PortOne values are traced to probes/2026-12-14-subscription-pre-registration/observation.json (T-059): the
 * preRegisterSubscription response (INCOMPLETE subscription without billing times, registrationSecret of 48
 * characters), and after registration the ACTIVE subscription, its PAID first invoice, and the webhooks in receipt
 * order Customer.PaymentMethodRegistered, Customer.Created, Subscription.Created, Invoice.Paid, Subscription.Activated.
 */
class SubscriptionPreRegistrationTest extends TestCase
{
    private const S1 = 't059-s1-059a89a3';

    private const PRODUCT = 't059-product-059a89a3';

    private const INVOICE = 'inv-01a2735d-4119-71c4-bb91-7e1fa430b74c';

    private const PAYMENT = '01a2735d411971c4bb917e1fa430b74c';

    private const SECRET = 'rs-0123456789abcdef0123456789abcdef0123456789abcd';

    private FakeSubscriptionGateway $portone;

    private FakePaymentGateway $payments;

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
        $app['config']->set('portone.store_id', 'store-720c15ca-0a45-4811-9e40-c8321ca05e8e');
        $app['config']->set('portone.billing_channel_key', 'channel-key-billing');
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') ?: [] as $migration) {
            $this->artisan('migrate', ['--path' => $migration, '--realpath' => true, '--force' => true])->assertExitCode(0);
        }

        Schema::create('pre_registration_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
        });

        $this->payments = FakePaymentGateway::bind();
        $this->portone = new FakeSubscriptionGateway;
        $this->app->instance(SubscriptionGateway::class, $this->portone);
        $this->portone->preRegisterResponse = [
            'subscription' => ['id' => self::S1, 'customerId' => 't059-c1-059a89a3', 'items' => [['productId' => self::PRODUCT, 'quantity' => 1]], 'interval' => ['unit' => 'MONTH', 'count' => 1], 'discounts' => [], 'sendInvoiceEmail' => false, 'status' => 'INCOMPLETE', 'metadata' => [], 'paymentOptions' => [], 'createdAt' => '2026-12-14T06:54:42.013814Z', 'updatedAt' => '2026-12-14T06:54:42.013814Z'],
            'registrationSecret' => self::SECRET,
        ];

        Event::listen([PaymentCompleted::class, 'Cable8mm\LaravelPortone\Events\Subscription*'], function (string|object $name, array $payload = []): void {
            $this->events[] = is_object($name) ? $name : $payload[0];
        });
    }

    public function test_pre_register_sends_the_customer_items_and_coupons_and_returns_an_incomplete_record(): void
    {
        $user = PreRegistrationUser::query()->create(['name' => 'Hong', 'email' => 'hong@example.com']);
        $this->portone->discounts['t058-d-percent-e8f40f18'] = ['id' => 't058-d-percent-e8f40f18', 'name' => 'T-058 10%', 'type' => 'PERCENT', 'value' => 10, 'archived' => false];

        $subscription = $user->preRegister('Pro', [self::PRODUCT], [new Coupon('t058-d-percent-e8f40f18', DiscountDuration::once())], false);

        $this->assertSame([[
            'customer' => ['id' => $user->portOneId(), 'name' => 'Hong', 'email' => 'hong@example.com'],
            'items' => [['productId' => self::PRODUCT, 'quantity' => 1]],
            'discounts' => [['discountId' => 't058-d-percent-e8f40f18', 'appliesTo' => ['type' => 'SUBSCRIPTION'], 'duration' => ['type' => 'ONCE']]],
            'sendInvoiceEmail' => false,
        ]], $this->portone->preRegistered);
        $this->assertSame(['INCOMPLETE', self::S1, 'Pro', self::SECRET], [$subscription->status, $subscription->portone_subscription_id, $subscription->name, $subscription->registration_secret]);
        $this->assertSame([[self::PRODUCT, 1]], $subscription->items()->get()->map(static fn ($item): array => [$item->product_id, $item->quantity])->all());
        $this->assertNull($subscription->next_billing_at);

        $stored = DB::table('portone_subscriptions')->where('id', $subscription->id)->value('registration_secret');
        $this->assertIsString($stored);
        $this->assertNotSame(self::SECRET, $stored);
        $this->assertSame(self::SECRET, Crypt::decryptString($stored));
        $this->assertArrayNotHasKey('registration_secret', $subscription->toArray());
        $this->assertSame([], $this->events);
    }

    public function test_a_customer_without_email_is_sent_without_email_and_a_bad_coupon_sends_nothing(): void
    {
        $user = PreRegistrationUser::query()->create(['name' => 'Hong']);

        $exception = $this->caught(fn () => $user->preRegister('Pro', [self::PRODUCT], [new Coupon('t058-d-missing', DiscountDuration::once())]));
        $this->assertInstanceOf(InvalidCouponException::class, $exception);
        $this->assertSame([], $this->portone->preRegistered);
        $this->assertSame(0, Subscription::query()->count());

        $this->assertInstanceOf(\InvalidArgumentException::class, $this->caught(fn () => $user->preRegister('Pro', [])));
        $this->assertInstanceOf(\InvalidArgumentException::class, $this->caught(fn () => $user->preRegister('', [self::PRODUCT])));

        $user->preRegister('Pro', [self::PRODUCT]);
        $sent = $this->preRegistered();
        $this->assertCount(1, $sent);
        $this->assertSame([['id' => $user->portOneId(), 'name' => 'Hong'], null], [$sent[0]['customer'], $sent[0]['sendInvoiceEmail']]);
    }

    public function test_registration_parameters_are_returned_without_a_request_only_for_a_pre_registered_incomplete_record(): void
    {
        $user = PreRegistrationUser::query()->create(['name' => 'Hong']);
        $subscription = $user->preRegister('Pro', [self::PRODUCT]);
        $this->portone->requests = [];

        $this->assertSame([
            'storeId' => 'store-720c15ca-0a45-4811-9e40-c8321ca05e8e',
            'channelKey' => 'channel-key-billing',
            'subscriptionId' => self::S1,
            'registrationSecret' => self::SECRET,
        ], $subscription->registrationParameters());
        $this->assertSame([], $this->portone->requests);

        config(['portone.billing_channel_key' => null]);
        $this->assertInstanceOf(ConfigurationException::class, $this->caught(fn () => $subscription->registrationParameters()));

        config(['portone.billing_channel_key' => 'channel-key-billing']);
        $subscription->forceFill(['registration_secret' => null])->save();
        $this->assertInstanceOf(InvalidSubscriptionStatusException::class, $this->caught(fn () => $subscription->registrationParameters()));
        $subscription->forceFill(['registration_secret' => self::SECRET, 'status' => 'ACTIVE'])->save();
        $this->assertInstanceOf(InvalidSubscriptionStatusException::class, $this->caught(fn () => $subscription->registrationParameters()));
        $this->assertSame([], $this->portone->requests);
    }

    public function test_registration_webhooks_make_the_record_active_clear_the_secret_and_complete_the_first_payment(): void
    {
        $user = PreRegistrationUser::query()->create(['name' => 'Hong']);
        $subscription = $user->preRegister('Pro', [self::PRODUCT]);

        // After the Payer registered the card (T-059 steps 7 and 9).
        $this->portone->subscriptions[self::S1] = ['id' => self::S1, 'customerId' => 't059-c1-059a89a3', 'items' => [['productId' => self::PRODUCT, 'quantity' => 1]], 'interval' => ['unit' => 'MONTH', 'count' => 1], 'billStartDate' => '2026-12-14', 'anchorDate' => '2026-12-14', 'anchorTime' => '16:03', 'lastBilledAt' => '2026-12-14T07:03:41.081052Z', 'nextBillingAt' => '2027-01-14T07:03:00Z', 'discounts' => [], 'sendInvoiceEmail' => false, 'status' => 'ACTIVE', 'metadata' => [], 'paymentOptions' => [], 'isTest' => true];
        $invoice = ['id' => self::INVOICE, 'subscriptionId' => self::S1, 'customerId' => 't059-c1-059a89a3', 'sequence' => 1, 'regenerationSeq' => 0, 'status' => 'PAID', 'source' => 'AUTO', 'billingAt' => '2026-12-14T07:03:00Z', 'currency' => 'KRW', 'supplyAmount' => 909, 'vatAmount' => 91, 'totalAmount' => 1000, 'method' => 'CARD_BILLING', 'payment' => ['paymentId' => self::PAYMENT, 'attemptCount' => 1, 'lastAttemptedAt' => '2026-12-14T07:03:41.437721Z', 'refunds' => []], 'paidAt' => '2026-12-14T07:03:41.437721Z'];
        $this->portone->invoices[self::INVOICE] = $invoice;
        $this->portone->lists[self::S1] = [$invoice];
        $this->payments->payment(self::PAYMENT, 'PAID', totalAmount: 1000, cancelledAmount: 0);

        foreach ([
            ['Customer.PaymentMethodRegistered', []],
            ['Customer.Created', []],
            ['Subscription.Created', ['subscriptionId' => self::S1]],
            ['Invoice.Paid', ['invoiceId' => self::INVOICE, 'subscriptionId' => self::S1]],
            ['Subscription.Activated', ['subscriptionId' => self::S1]],
        ] as [$type, $data]) {
            $body = json_encode(['type' => $type, 'timestamp' => '2026-12-14T07:03:41.5Z', 'data' => ['storeId' => 'store-720c15ca-0a45-4811-9e40-c8321ca05e8e', 'customerId' => $user->portOneId(), ...$data]], JSON_THROW_ON_ERROR);
            $server = ['CONTENT_TYPE' => 'application/json'];
            foreach (SignedWebhook::headers($body) as $name => $value) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
            }
            $this->call('POST', route('portone.webhook', absolute: false), [], [], [], $server, $body)->assertOk();
        }

        $fresh = $subscription->fresh();
        $this->assertSame(['ACTIVE', null, '2027-01-14 07:03:00'], [$fresh?->status, $fresh?->registration_secret, $fresh?->next_billing_at?->toDateTimeString()]);
        $this->assertNull(DB::table('portone_subscriptions')->where('id', $subscription->id)->value('registration_secret'));
        $payment = Payment::query()->sole();
        $this->assertSame([self::PAYMENT, 'PAID', 1000, true, $subscription->id], [$payment->payment_id, $payment->status, $payment->amount, $payment->for_subscription, $payment->subscription_id]);
        $this->assertSame([SubscriptionStarted::class, PaymentCompleted::class], array_map(static fn (object $event): string => $event::class, $this->events));
        $completed = $this->events[1];
        $this->assertInstanceOf(PaymentCompleted::class, $completed);
        $this->assertSame(PaymentEventSource::Webhook, $completed->source);
    }

    /**
     * @return list<array{customer: array<string, string>, items: list<array{productId: string, quantity: int}>, discounts: list<array<string, mixed>>, sendInvoiceEmail: bool|null}>
     *
     * @phpstan-impure
     */
    private function preRegistered(): array
    {
        return $this->portone->preRegistered;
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

class PreRegistrationUser extends Model
{
    use Billable;

    protected $table = 'pre_registration_users';

    public $timestamps = false;

    protected $guarded = [];
}

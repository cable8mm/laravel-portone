<?php

declare(strict_types=1);

namespace Tests\Unit;

use Cable8mm\LaravelPortone\Concerns\Billable;
use Cable8mm\LaravelPortone\Models\Payment;
use Cable8mm\LaravelPortone\PortOneServiceProvider;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class CheckoutPrepareActionTest extends TestCase
{
    /** @var list<string> */
    private array $publishedFiles = [];

    protected function getPackageProviders($app): array
    {
        return [PortOneServiceProvider::class];
    }

    protected function tearDown(): void
    {
        Payment::flushEventListeners();
        parent::tearDown();

        foreach ($this->publishedFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function test_unauthenticated_prepare_request_does_not_create_a_payment(): void
    {
        $this->migratePackageTables();
        $this->publishAndIncludeRoutes();
        Route::get('/login', static fn () => response('login'))->name('login');

        $this->post(route('portone.checkout.prepare'), [
            'amount' => 10000,
            'orderName' => 'Order A',
        ])->assertRedirect(route('login'));

        $this->assertSame(0, Payment::query()->count());
    }

    public function test_prepare_uses_the_looked_up_product_and_returns_browser_payment_request_values(): void
    {
        $this->migratePackageTables();
        $this->publishAndIncludeRoutes();
        config(['portone.api_secret' => null]);
        config(['portone.store_id' => 'store-123', 'portone.channel_key' => 'channel-456']);
        $billable = new CheckoutBillableUser;
        $billable->setRawAttributes(['id' => 101, 'name' => '홍길동']);
        $this->actingAs($billable);

        $response = $this->post(route('portone.checkout.prepare'), [
            'product' => 1,
            'payMethod' => 'CARD',
            'amount' => 1,
            'orderName' => 'Untrusted request value',
        ]);

        $paymentId = Payment::query()->sole()->payment_id;
        $response->assertOk();
        $response->assertExactJson([
            'storeId' => 'store-123',
            'channelKey' => 'channel-456',
            'paymentId' => $paymentId,
            'orderName' => 'Order A',
            'totalAmount' => 10000,
            'redirectUrl' => route('portone.checkout.completed', ['paymentId' => $paymentId]),
            'customer' => ['customerId' => $billable->portOneId(), 'fullName' => '홍길동'],
            'payMethod' => 'CARD',
            'currency' => 'KRW',
            'forceRedirect' => true,
        ]);
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame('PENDING', Payment::query()->sole()->status);
        $this->assertSame('Order A', Payment::query()->sole()->order_name);
        $this->assertSame(10000, Payment::query()->sole()->amount);
        $this->assertSame($billable->getMorphClass(), Payment::query()->sole()->billable_type);
        $this->assertSame('101', Payment::query()->sole()->billable_id);
    }

    public function test_prepare_without_a_user_name_sends_only_the_customer_id(): void
    {
        $this->migratePackageTables();
        $this->publishAndIncludeRoutes();
        config(['portone.store_id' => 'store-123', 'portone.channel_key' => 'channel-456']);
        $billable = new CheckoutBillableUser;
        $billable->setRawAttributes(['id' => 101]);
        $this->actingAs($billable);

        $response = $this->post(route('portone.checkout.prepare'), ['product' => 1, 'payMethod' => 'CARD']);

        $response->assertOk();
        $this->assertSame(['customerId' => $billable->portOneId()], $response->json('customer'));
    }

    public function test_prepare_failure_propagates_without_wrapping(): void
    {
        $this->migratePackageTables();
        $this->publishAndIncludeRoutes();
        $billable = new CheckoutBillableUser;
        $billable->setRawAttributes(['id' => 101]);
        $this->actingAs($billable);
        Payment::creating(static function (): never {
            throw new \RuntimeException('Simulated preparation failure.');
        });
        $this->withoutExceptionHandling();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Simulated preparation failure.');

        $this->post(route('portone.checkout.prepare'), [
            'payMethod' => 'CARD',
        ]);
    }

    /**
     * @param  list<string>  $availablePayMethods
     * @param  array<string, mixed>|null  $easyPay
     */
    #[DataProvider('easyPayEntries')]
    public function test_prepare_sends_the_easy_payment_values_of_the_entry(string $entry, array $availablePayMethods, ?array $easyPay): void
    {
        $this->migratePackageTables();
        $this->publishAndIncludeRoutes();
        config([
            'portone.store_id' => 'store-123',
            'portone.channel_key' => 'channel-456',
            'portone.pay_methods' => ['CARD', $entry],
            'portone.easy_pay_available_pay_methods' => $availablePayMethods,
        ]);
        $billable = new CheckoutBillableUser;
        $billable->setRawAttributes(['id' => 101]);
        $this->actingAs($billable);

        $response = $this->post(route('portone.checkout.prepare'), ['product' => 1, 'payMethod' => $entry]);

        $response->assertOk();
        $this->assertSame('EASY_PAY', $response->json('payMethod'));
        $this->assertSame($easyPay, $response->json('easyPay'));
    }

    /**
     * @return array<string, array{string, list<string>, array<string, mixed>|null}>
     */
    public static function easyPayEntries(): array
    {
        return [
            'no provider, no restriction' => ['EASY_PAY', [], null],
            'provider, no restriction' => ['EASY_PAY:KAKAOPAY', [], ['easyPayProvider' => 'KAKAOPAY']],
            'provider and restriction' => ['EASY_PAY:KAKAOPAY', ['CARD'], ['easyPayProvider' => 'KAKAOPAY', 'availablePayMethods' => ['CARD']]],
            'restriction only' => ['EASY_PAY', ['CARD'], ['availablePayMethods' => ['CARD']]],
        ];
    }

    #[DataProvider('unknownEntries')]
    public function test_prepare_rejects_a_value_outside_the_configured_pay_methods(mixed $entry): void
    {
        $this->migratePackageTables();
        $this->publishAndIncludeRoutes();
        $billable = new CheckoutBillableUser;
        $billable->setRawAttributes(['id' => 101]);
        $this->actingAs($billable);

        $this->post(route('portone.checkout.prepare'), ['product' => 1, 'payMethod' => $entry])
            ->assertStatus(422)
            ->assertJsonStructure(['error']);

        $this->assertSame(0, Payment::query()->count());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unknownEntries(): array
    {
        return [
            'missing' => [null],
            'not configured' => ['EASY_PAY:KAKAOPAY'],
            'not a string' => [['CARD']],
        ];
    }

    private function migratePackageTables(): void
    {
        foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') ?: [] as $migration) {
            $this->artisan('migrate', [
                '--path' => $migration,
                '--realpath' => true,
                '--force' => true,
            ])->assertExitCode(0);
        }
    }

    private function publishAndIncludeRoutes(): void
    {
        $this->artisan('vendor:publish', [
            '--tag' => 'portone-stubs',
            '--force' => true,
            '--no-interaction' => true,
        ])->assertExitCode(0);

        foreach ([
            'resources/views/portone/checkout.blade.php',
            'resources/views/portone/completed.blade.php',
            'resources/js/portone-checkout.js',
            'app/Http/Controllers/PortOneCheckoutController.php',
            'routes/portone.php',
        ] as $path) {
            $file = $this->app->basePath($path);
            $this->publishedFiles[] = $file;
        }

        require_once $this->app->basePath('app/Http/Controllers/PortOneCheckoutController.php');
        require $this->app->basePath('routes/portone.php');
    }
}

class CheckoutBillableUser extends Authenticatable
{
    use Billable;
}

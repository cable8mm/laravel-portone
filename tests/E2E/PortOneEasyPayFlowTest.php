<?php

declare(strict_types=1);

namespace Tests\E2E;

use Cable8mm\LaravelPortone\Models\Payment;
use Laravel\Dusk\Browser;
use Workbench\Database\Factories\UserFactory;

/**
 * The published Blade checkout stub pays with an easy payment. Which providers open depends on the PG channel:
 * the KCP test channel refuses it (DR02), so PORTONE_E2E_EASY_PAY_CHANNEL_KEY names a test channel that accepts it.
 */
class PortOneEasyPayFlowTest extends TestCase
{
    private const CHECKOUT = '[data-portone-checkout]';

    private const BUTTON = '#portone-checkout-button';

    private const COMPLETED = '[data-portone-completed]';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('portone.pay_methods', ['EASY_PAY']);
        $app['config']->set('portone.channel_key', self::env('PORTONE_E2E_EASY_PAY_CHANNEL_KEY'));
    }

    public function test_the_published_blade_checkout_completes_a_live_easy_payment(): void
    {
        $user = UserFactory::new()->create();

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)
                ->visit(route('portone.checkout', absolute: false))
                ->waitFor(self::CHECKOUT.'[data-state="initial"]')
                ->assertPresent('[data-portone-pay-method="EASY_PAY"]')
                ->click(self::BUTTON);

            $this->instruct('Complete the 10,000 KRW PortOne test easy payment in the browser window.');
            $browser->waitFor(self::COMPLETED.', '.self::CHECKOUT.'[data-state="error"]', self::PAYER_TIMEOUT);

            $payment = Payment::query()->sole();

            $browser->assertPathIs(route('portone.checkout.completed', ['paymentId' => $payment->payment_id], false));
            self::assertSame('PAID', $browser->attribute(self::COMPLETED, 'data-status'));
            self::assertSame('PAID', $payment->status);
            self::assertSame(10000, $payment->amount);
            self::assertNotNull($payment->paid_at);

            $this->recordObservation('portone-easy-pay-flow-observation.json', [
                'recordedAt' => gmdate(DATE_ATOM),
                'publishedStubs' => true,
                'scenarios' => ['completedEasyPayment' => [
                    'payMethodEntry' => 'EASY_PAY',
                    'paymentId' => $payment->payment_id,
                    'totalAmount' => $payment->amount,
                    'paymentStatus' => $payment->status,
                ]],
            ]);
        });
    }

    private static function env(string $name): ?string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}

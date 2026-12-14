<?php

declare(strict_types=1);

namespace Tests\E2E;

use Cable8mm\LaravelPortone\Events\PaymentCompleted;
use Cable8mm\LaravelPortone\Events\SubscriptionEvent;
use Cable8mm\LaravelPortone\Models\Payment;
use Cable8mm\LaravelPortone\Models\Subscription;
use Cable8mm\LaravelPortone\PaymentGateway;
use Cable8mm\LaravelPortone\SubscriptionGateway;
use Illuminate\Support\Facades\Event;
use Workbench\Database\Factories\UserFactory;

/**
 * T-060: a live sync of PortOne subscriptions through the Package (FR-172 to FR-176, FR-192, SF-17).
 *
 * The test reads the subscriptions that T-057 and T-058 left at PortOne (probes/2026-12-10-subscription-billing,
 * probes/2026-12-11-subscription-changes): a record is created for each, portone:sync-subscriptions runs once, and the
 * records must match what the Package's SubscriptionGateway reads from PortOne, and every PAID invoice must end with a
 * Payment record whose status follows the PortOne payment. No PortOne state is changed.
 */
class PortOneSubscriptionSyncTest extends TestCase
{
    private const OBSERVATION = 'portone-subscription-sync-observation.json';

    /** Subscriptions of the T-057 and T-058 probes, all ENDED at PortOne. */
    private const SUBSCRIPTIONS = ['t057-s1-8d5d0117', 't057-s3-8d5d0117', 't058-s1-e8f40f18'];

    public function test_live_subscriptions_are_mirrored_and_their_paid_invoices_get_payment_records(): void
    {
        $events = [];
        Event::listen([PaymentCompleted::class, 'Cable8mm\LaravelPortone\Events\Subscription*'], function (string|object $name, array $payload = []) use (&$events): void {
            $event = is_object($name) ? $name : $payload[0];
            $events[] = class_basename($event).($event instanceof SubscriptionEvent ? ' '.$event->subscription->portone_subscription_id : '');
        });

        $user = UserFactory::new()->create();
        $user->createOrGetPortOneCustomerId();

        foreach (self::SUBSCRIPTIONS as $subscriptionId) {
            Subscription::query()->create([
                'billable_type' => $user->getMorphClass(),
                'billable_id' => (string) $user->getKey(),
                'portone_subscription_id' => $subscriptionId,
                'name' => 'Sync probe '.$subscriptionId,
                'status' => 'ACTIVE',
                'discounts' => [],
            ]);
        }

        $this->artisan('portone:sync-subscriptions')->assertExitCode(0);

        $gateway = $this->app->make(SubscriptionGateway::class);
        $payments = $this->app->make(PaymentGateway::class);
        $observed = [];

        foreach (self::SUBSCRIPTIONS as $subscriptionId) {
            $remote = $gateway->subscription($subscriptionId);
            $record = Subscription::query()->where('portone_subscription_id', $subscriptionId)->sole();

            self::assertSame('ENDED', $remote['status'], $subscriptionId);
            self::assertSame(['ENDED', $remote['endReason']], [$record->status, $record->end_reason], $subscriptionId);
            self::assertSame(strtotime($remote['endedAt']), $record->ended_at?->getTimestamp(), $subscriptionId);
            self::assertSame($remote['interval']['count'].' '.$remote['interval']['unit'], $record->interval, $subscriptionId);
            self::assertSame(
                array_map(static fn (array $item): array => [$item['productId'], $item['quantity']], $remote['items']),
                $record->items()->get()->map(fn ($item): array => [$item->product_id, $item->quantity])->all(),
                $subscriptionId,
            );
            self::assertSame(array_column($remote['discounts'], 'discountId'), array_column($record->discounts, 'discountId'), $subscriptionId);
            self::assertNull($record->registration_secret);

            $invoices = [];

            foreach ($gateway->subscriptionInvoices($subscriptionId) as $invoice) {
                if ($invoice['status'] !== 'PAID') {
                    continue;
                }

                $paymentId = $invoice['payment']['paymentId'];
                $live = $payments->lookup($paymentId);
                $payment = Payment::query()->where('payment_id', $paymentId)->sole();
                $expected = $live->status === 'PAID' ? 'PAID' : 'PENDING';

                self::assertSame([$expected, $invoice['totalAmount'], true, $record->id], [$payment->status, $payment->amount, $payment->for_subscription, $payment->subscription_id], $paymentId);
                $invoices[] = ['invoiceStatus' => $invoice['status'], 'totalAmount' => $invoice['totalAmount'], 'portonePaymentStatus' => $live->status, 'recordStatus' => $payment->status];
            }

            $observed[$subscriptionId] = [
                'portoneStatus' => $remote['status'],
                'endReason' => $remote['endReason'],
                'recordStatus' => $record->status,
                'itemCount' => count($remote['items']),
                'discountCount' => count($remote['discounts']),
                'paidInvoices' => $invoices,
            ];
        }

        // A second run reads the same PortOne state: ENDED records are not synced again and nothing is dispatched.
        $dispatched = $events;
        $this->artisan('portone:sync-subscriptions')->assertExitCode(0);
        self::assertSame($dispatched, $events);

        $this->recordObservation(self::OBSERVATION, [
            'recordedAt' => gmdate(DATE_ATOM),
            'subscriptions' => $observed,
            'events' => $events,
            'secretsRecorded' => false,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit;

use Cable8mm\LaravelPortone\SubscriptionGateway;
use Cable8mm\PortonePhp\Exception\UnknownException;
use Throwable;

/**
 * PortOne 구독 API의 테스트 대역. 응답은 T-057·T-058·T-059 관측과 PortOne OpenAPI 문서를 따른다.
 */
class FakeSubscriptionGateway implements SubscriptionGateway
{
    /** @var array<string, array<string, mixed>> */
    public array $subscriptions = [];

    /** @var array<string, array<string, mixed>> */
    public array $invoices = [];

    /** @var array<string, list<array<string, mixed>>> */
    public array $lists = [];

    /** @var array<string, Throwable> */
    public array $failures = [];

    /** @var list<string|array{0: string, 1: array<string, mixed>}> */
    public array $requests = [];

    /** @var array<string, string|null> */
    private array $hiddenNextBillingAt = [];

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

    /** @var array<string, array<string, mixed>> */
    public array $discounts = [];

    /** @var list<array{customerId: string, name: string, email: string|null, billingKey: string}> */
    public array $customers = [];

    /** @var list<array{customerId: string, items: list<array{productId: string, quantity: int}>, discounts: list<array<string, mixed>>, sendInvoiceEmail: bool|null}> */
    public array $created = [];

    /** @var array<string, mixed> the subscription createSubscription returns */
    public array $createResponse = [];

    /** @var list<array{customer: array<string, string>, items: list<array{productId: string, quantity: int}>, discounts: list<array<string, mixed>>, sendInvoiceEmail: bool|null}> */
    public array $preRegistered = [];

    /** @var array{subscription: array<string, mixed>, registrationSecret: string}|null what preRegisterSubscription returns */
    public ?array $preRegisterResponse = null;

    public function assertConfigured(): void {}

    public function discount(string $discountId): array
    {
        $this->requests[] = 'getSubscriptionDiscount '.$discountId;

        // T-058: an unknown discount id is a 404 SUBSCRIPTION_DISCOUNT_NOT_FOUND.
        return $this->discounts[$discountId] ?? throw new UnknownException('getSubscriptionDiscount', '구독 할인을 찾을 수 없습니다.', 404, '{"type":"SUBSCRIPTION_DISCOUNT_NOT_FOUND","message":"구독 할인을 찾을 수 없습니다."}', null, 'SUBSCRIPTION_DISCOUNT_NOT_FOUND');
    }

    public function createSubscriptionCustomer(string $customerId, string $name, ?string $email, #[\SensitiveParameter] string $billingKey): void
    {
        $this->requests[] = 'createSubscriptionCustomer '.$customerId;

        if (isset($this->failures['createSubscriptionCustomer'])) {
            throw $this->failures['createSubscriptionCustomer'];
        }

        $this->customers[] = ['customerId' => $customerId, 'name' => $name, 'email' => $email, 'billingKey' => $billingKey];
    }

    public function createSubscription(string $customerId, array $items, array $discounts, ?bool $sendInvoiceEmail): array
    {
        $this->requests[] = 'createSubscription '.$customerId;

        if (isset($this->failures['createSubscription'])) {
            throw $this->failures['createSubscription'];
        }

        $this->created[] = ['customerId' => $customerId, 'items' => $items, 'discounts' => $discounts, 'sendInvoiceEmail' => $sendInvoiceEmail];
        $id = $this->createResponse['id'] ?? null;

        if (is_string($id)) {
            $this->subscriptions[$id] = $this->createResponse;
        }

        return $this->createResponse;
    }

    public function cancelSubscription(string $subscriptionId): void
    {
        $this->requests[] = 'cancelSubscription '.$subscriptionId;

        if (isset($this->failures['cancelSubscription'])) {
            throw $this->failures['cancelSubscription'];
        }

        // T-057: cancelSubscription returns the subscription ENDED with endReason CANCELED and endedAt now.
        if (isset($this->subscriptions[$subscriptionId])) {
            $this->subscriptions[$subscriptionId] = ['status' => 'ENDED', 'endReason' => 'CANCELED', 'endedAt' => now()->utc()->format('Y-m-d\TH:i:s.u\Z')] + $this->subscriptions[$subscriptionId];
            unset($this->subscriptions[$subscriptionId]['nextBillingAt']);
        }
    }

    public function retrySubscriptionInvoice(string $invoiceId): void
    {
        $this->requests[] = 'retrySubscriptionInvoice '.$invoiceId;

        if (isset($this->failures['retrySubscriptionInvoice'])) {
            throw $this->failures['retrySubscriptionInvoice'];
        }
    }

    /**
     * Mirrors the recorded updateSubscription behavior: items replace the list (T-058); an endDate hides nextBillingAt
     * at once (T-057 U4) and clearing it brings nextBillingAt back (portone-php T-075 live check); nextBillingDate keeps the
     * time of day of the billing time (T-058 U11); sendInvoiceEmail is stored.
     *
     * @param  array{items?: list<array{productId: string, quantity: int}>, endDate?: string|null, nextBillingDate?: string, sendInvoiceEmail?: bool}  $changes
     */
    public function updateSubscription(string $subscriptionId, array $changes): void
    {
        $this->requests[] = ['updateSubscription '.$subscriptionId, $changes];
        $this->fail('updateSubscription');
        $subscription = $this->subscriptions[$subscriptionId] ?? [];

        if (isset($changes['items'])) {
            $subscription['items'] = $changes['items'];
        }

        if (array_key_exists('endDate', $changes)) {
            if ($changes['endDate'] === null) {
                unset($subscription['endDate']);
                $subscription['nextBillingAt'] = $this->hiddenNextBillingAt[$subscriptionId] ?? null;
            } else {
                $subscription['endDate'] = $changes['endDate'];
                $this->hiddenNextBillingAt[$subscriptionId] = $subscription['nextBillingAt'] ?? null;
                unset($subscription['nextBillingAt']);
            }
        }

        if (isset($changes['nextBillingDate'])) {
            $time = substr((string) ($subscription['nextBillingAt'] ?? '2026-01-01T00:00:00Z'), 10);
            $subscription['nextBillingAt'] = $changes['nextBillingDate'].$time;
        }

        if (isset($changes['sendInvoiceEmail'])) {
            $subscription['sendInvoiceEmail'] = $changes['sendInvoiceEmail'];
        }

        $this->subscriptions[$subscriptionId] = array_filter($subscription, static fn (mixed $value): bool => $value !== null);
    }

    /** PRODUCT_SPEC External Systems: pauseSubscription sets status PAUSED. */
    public function pauseSubscription(string $subscriptionId): void
    {
        $this->requests[] = 'pauseSubscription '.$subscriptionId;
        $this->fail('pauseSubscription');
        $this->subscriptions[$subscriptionId]['status'] = 'PAUSED';
    }

    /** PRODUCT_SPEC External Systems: resumeSubscription sets status ACTIVE again. */
    public function resumeSubscription(string $subscriptionId): void
    {
        $this->requests[] = 'resumeSubscription '.$subscriptionId;
        $this->fail('resumeSubscription');
        $this->subscriptions[$subscriptionId]['status'] = 'ACTIVE';
    }

    /**
     * T-058: an accepted application appears in the subscription discounts with status ACTIVE and, for ONCE and CYCLES,
     * remainingCount.
     *
     * @param  array{discountId: string, appliesTo: array<string, mixed>, duration: array<string, mixed>}  $discount
     */
    public function addSubscriptionDiscount(string $subscriptionId, array $discount): void
    {
        $this->requests[] = ['addSubscriptionDiscount '.$subscriptionId, $discount];
        $this->fail('addSubscriptionDiscount');
        $count = match ($discount['duration']['type'] ?? null) {
            'ONCE' => 1,
            'CYCLES' => $discount['duration']['count'] ?? null,
            default => null,
        };
        $this->subscriptions[$subscriptionId]['discounts'][] = array_filter([...$discount, 'status' => 'ACTIVE', 'remainingCount' => $count], static fn (mixed $value): bool => $value !== null);
    }

    /** T-058: without appliesTo every application of the discount is removed. */
    public function removeSubscriptionDiscount(string $subscriptionId, string $discountId): void
    {
        $this->requests[] = 'removeSubscriptionDiscount '.$subscriptionId.' '.$discountId;
        $this->fail('removeSubscriptionDiscount');
        $this->subscriptions[$subscriptionId]['discounts'] = array_values(array_filter(
            $this->subscriptions[$subscriptionId]['discounts'] ?? [],
            static fn (array $application): bool => ($application['discountId'] ?? null) !== $discountId,
        ));
    }

    private function fail(string $operation): void
    {
        if (isset($this->failures[$operation])) {
            throw $this->failures[$operation];
        }
    }

    /**
     * T-059: the response carries the INCOMPLETE subscription and a registrationSecret; getSubscription then returns the
     * subscription without the secret.
     *
     * @param  array{id: string, name: string, email?: string}  $customer
     * @param  list<array{productId: string, quantity: int}>  $items
     * @param  list<array<string, mixed>>  $discounts
     * @return array{subscription: array<string, mixed>, registrationSecret: string}
     */
    public function preRegisterSubscription(array $customer, array $items, array $discounts, ?bool $sendInvoiceEmail): array
    {
        $this->requests[] = 'preRegisterSubscription';
        $this->fail('preRegisterSubscription');
        $this->preRegistered[] = ['customer' => $customer, 'items' => $items, 'discounts' => $discounts, 'sendInvoiceEmail' => $sendInvoiceEmail];
        $response = $this->preRegisterResponse ?? throw new \LogicException('Set preRegisterResponse first.');
        $this->subscriptions[(string) $response['subscription']['id']] = $response['subscription'];

        return $response;
    }
}

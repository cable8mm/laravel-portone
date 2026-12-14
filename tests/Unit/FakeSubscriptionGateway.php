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

    /** @var array<string, array<string, mixed>> */
    public array $discounts = [];

    /** @var list<array{customerId: string, name: string, email: string|null, billingKey: string}> */
    public array $customers = [];

    /** @var list<array{customerId: string, items: list<array{productId: string, quantity: int}>, discounts: list<array<string, mixed>>, sendInvoiceEmail: bool|null}> */
    public array $created = [];

    /** @var array<string, mixed> the subscription createSubscription returns */
    public array $createResponse = [];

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
}

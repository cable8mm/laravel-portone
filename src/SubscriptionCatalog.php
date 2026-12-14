<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone;

use Cable8mm\LaravelPortone\Exceptions\ConfigurationException;
use Cable8mm\PortonePhp\Client\SubscriptionClient;
use Cable8mm\PortonePhp\Exception\PortOneException;
use DateTimeInterface;

/**
 * 상점의 PortOne 구독 상품, 할인, 청구서 이메일 템플릿을 관리한다(EL-101, EL-111, EL-112, CMP-31).
 *
 * 각 메서드는 PortOne 요청 하나를 보내고 그 응답을 배열로 돌려주며, 어떤 기록도 쓰지 않는다(FR-193, RD-57).
 * PortOne이 거절하면 PortOne 예외를 그대로 던진다(ERR-031).
 */
final class SubscriptionCatalog
{
    private const UNITS = ['DAY', 'WEEK', 'MONTH', 'YEAR'];

    private const DISCOUNT_TYPES = ['PERCENT', 'AMOUNT'];

    public function __construct(private readonly PortOneGateway $gateway) {}

    /**
     * 구독 상품을 만든다. $interval이 null이면 ONE_TIME 상품, 아니면 RECURRING 상품이다.
     *
     * @param  string  $name  상품 이름
     * @param  int  $amount  원화 금액
     * @param  string|null  $interval  <count> <unit> (unit은 DAY, WEEK, MONTH, YEAR)
     * @param  string|null  $id  상품 ID, null이면 PortOne이 만든다
     * @return array<string, mixed> PortOne 응답
     *
     * @throws \InvalidArgumentException $interval 형식이 틀렸을 때(요청 없음)
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function createProduct(string $name, int $amount, ?string $interval = null, ?string $id = null): array
    {
        $parsed = $interval === null ? null : $this->interval($interval);

        return $this->client()->product->createSubscriptionProduct(
            id: $id,
            name: $name,
            pricingType: $parsed === null ? 'ONE_TIME' : 'RECURRING',
            interval: $parsed,
            amount: $amount,
            currency: 'KRW',
        )->data;
    }

    /**
     * 구독 상품을 보관한다.
     *
     * @return array<string, mixed> PortOne 응답
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function archiveProduct(string $id): array
    {
        return $this->client()->product->archiveSubscriptionProduct(productId: $id)->data;
    }

    /**
     * 구독 상품 목록의 첫 페이지를 읽는다.
     *
     * @return array<string, mixed> PortOne 응답(items, page)
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function products(): array
    {
        return $this->client()->product->getSubscriptionProducts()->data;
    }

    /**
     * 구독 할인을 만든다. AMOUNT 할인은 원화로 만든다.
     *
     * @param  string  $type  PERCENT 또는 AMOUNT
     * @param  int  $value  PERCENT는 1~100, AMOUNT는 금액
     * @param  string|null  $id  할인 ID, null이면 PortOne이 만든다
     * @param  DateTimeInterface|null  $redeemBy  적용 마감일(Asia/Seoul 날짜로 보낸다)
     * @return array<string, mixed> PortOne 응답
     *
     * @throws \InvalidArgumentException $type이 PERCENT나 AMOUNT가 아닐 때(요청 없음)
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function createDiscount(string $name, string $type, int $value, ?string $id = null, ?DateTimeInterface $redeemBy = null): array
    {
        if (! in_array($type, self::DISCOUNT_TYPES, true)) {
            throw new \InvalidArgumentException('A discount type must be PERCENT or AMOUNT.');
        }

        return $this->client()->discount->createSubscriptionDiscount(
            id: $id,
            name: $name,
            type: $type,
            value: $value,
            currency: $type === 'AMOUNT' ? 'KRW' : null,
            redeemBy: $redeemBy === null ? null : \DateTimeImmutable::createFromInterface($redeemBy)->setTimezone(new \DateTimeZone('Asia/Seoul'))->format('Y-m-d'),
        )->data;
    }

    /**
     * 구독 할인을 보관한다.
     *
     * @return array<string, mixed> PortOne 응답
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function archiveDiscount(string $id): array
    {
        return $this->client()->discount->archiveSubscriptionDiscount(discountId: $id)->data;
    }

    /**
     * 보관된 구독 할인을 되살린다.
     *
     * @return array<string, mixed> PortOne 응답
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function unarchiveDiscount(string $id): array
    {
        return $this->client()->discount->unarchiveSubscriptionDiscount(discountId: $id)->data;
    }

    /**
     * 구독 할인 목록의 첫 페이지를 읽는다.
     *
     * @return array<string, mixed> PortOne 응답(items, page)
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function discounts(): array
    {
        return $this->client()->discount->getSubscriptionDiscounts()->data;
    }

    /**
     * 청구서 이메일 템플릿 목록의 첫 페이지를 읽는다.
     *
     * @return array<string, mixed> PortOne 응답(items, page)
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function invoiceEmailTemplates(): array
    {
        return $this->client()->invoiceEmailTemplate->getSubscriptionInvoiceEmailTemplates()->data;
    }

    /**
     * 청구서 이메일 템플릿을 만든다. PortOne은 fromEmail 없이는 거절한다({"type": "PORTONE"}이 받아들여진다).
     *
     * @param  array{name?: string, logoImageUrl?: string, senders?: array<string, mixed>, fromEmail?: array<string, mixed>, events?: list<string>}  $values  PortOne 필드
     * @return array<string, mixed> PortOne 응답
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function createInvoiceEmailTemplate(array $values): array
    {
        return $this->client()->invoiceEmailTemplate->createSubscriptionInvoiceEmailTemplate(
            name: $values['name'] ?? null,
            logoImageUrl: $values['logoImageUrl'] ?? null,
            senders: $values['senders'] ?? null,
            events: $values['events'] ?? null, // @phpstan-ignore argument.type (portone-php types this OpenAPI array as a map)
            fromEmail: $values['fromEmail'] ?? null,
        )->data;
    }

    /**
     * 청구서 이메일 템플릿을 고친다. $values에 없는 필드는 보내지 않는다.
     *
     * @param  array{name?: string, logoImageUrl?: string, senders?: array<string, mixed>, events?: list<string>}  $values  PortOne 필드
     * @return array<string, mixed> PortOne 응답
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function updateInvoiceEmailTemplate(string $id, array $values): array
    {
        return $this->client()->invoiceEmailTemplate->updateSubscriptionInvoiceEmailTemplate(
            invoiceEmailTemplateId: $id,
            name: $values['name'] ?? null,
            logoImageUrl: $values['logoImageUrl'] ?? null,
            senders: $values['senders'] ?? null,
            events: $values['events'] ?? null, // @phpstan-ignore argument.type (same as createInvoiceEmailTemplate)
        )->data;
    }

    /**
     * 청구서 이메일 템플릿을 활성화한다.
     *
     * @return array<string, mixed> PortOne 응답
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function activateInvoiceEmailTemplate(string $id): array
    {
        return $this->client()->invoiceEmailTemplate->activateSubscriptionInvoiceEmailTemplate(invoiceEmailTemplateId: $id)->data;
    }

    /**
     * 청구서 이메일 템플릿을 비활성화한다.
     *
     * @return array<string, mixed> PortOne 응답
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function deactivateInvoiceEmailTemplate(string $id): array
    {
        return $this->client()->invoiceEmailTemplate->deactivateSubscriptionInvoiceEmailTemplate(invoiceEmailTemplateId: $id)->data;
    }

    /**
     * 청구서 이메일 템플릿을 지운다.
     *
     * @return array<string, mixed> PortOne 응답
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function deleteInvoiceEmailTemplate(string $id): array
    {
        return $this->client()->invoiceEmailTemplate->deleteSubscriptionInvoiceEmailTemplate(invoiceEmailTemplateId: $id)->data;
    }

    /**
     * @return array{unit: string, count: int}
     *
     * @throws \InvalidArgumentException 형식이 <count> <unit>이 아닐 때
     */
    private function interval(string $interval): array
    {
        if (preg_match('/^([1-9][0-9]*) ([A-Z]+)$/', $interval, $match) !== 1 || ! in_array($match[2], self::UNITS, true)) {
            throw new \InvalidArgumentException('An interval must be <count> <unit> with unit DAY, WEEK, MONTH, or YEAR.');
        }

        return ['unit' => $match[2], 'count' => (int) $match[1]];
    }

    /**
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     */
    private function client(): SubscriptionClient
    {
        return $this->gateway->subscriptionClient();
    }
}

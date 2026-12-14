<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone;

use Cable8mm\LaravelPortone\Exceptions\ConfigurationException;
use Cable8mm\PortonePhp\Exception\PortOneException;

/**
 * PortOne 구독 API 경계. 응답은 디코딩한 PortOne 본문의 객체 그대로이다(T-057 관측 모양).
 */
interface SubscriptionGateway
{
    /**
     * PortOne 요청을 보낼 수 있는지(API Secret 설정) 확인한다. 아무 요청도 보내지 않는다.
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때
     */
    public function assertConfigured(): void;

    /**
     * PortOne 구독 1건(getSubscription의 subscription)을 반환한다.
     *
     * @param  string  $subscriptionId  PortOne 구독 ID
     * @return array<string, mixed>
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function subscription(string $subscriptionId): array;

    /**
     * PortOne 청구서 1건(getSubscriptionInvoice의 invoice)을 반환한다.
     *
     * @param  string  $invoiceId  PortOne 청구서 ID
     * @return array<string, mixed>
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function subscriptionInvoice(string $invoiceId): array;

    /**
     * 구독의 모든 청구서(getSubscriptionInvoices의 모든 페이지 items)를 반환한다.
     *
     * @param  string  $subscriptionId  PortOne 구독 ID
     * @return list<array<string, mixed>>
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function subscriptionInvoices(string $subscriptionId): array;

    /**
     * PortOne 구독 할인 1건(getSubscriptionDiscount의 discount)을 반환한다. 보관된 할인도 반환한다.
     *
     * @param  string  $discountId  PortOne 구독 할인 ID
     * @return array<string, mixed>
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로). 없는 할인은 SUBSCRIPTION_DISCOUNT_NOT_FOUND
     */
    public function discount(string $discountId): array;

    /**
     * PortOne 구독 고객을 등록하거나 갱신하고 빌링키를 등록한다(createSubscriptionCustomer).
     *
     * @param  string  $customerId  고객 ID
     * @param  string  $name  고객명
     * @param  string|null  $email  청구서 이메일을 받을 주소, null이면 보내지 않는다
     * @param  string  $billingKey  평문 빌링키
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function createSubscriptionCustomer(string $customerId, string $name, ?string $email, #[\SensitiveParameter] string $billingKey): void;

    /**
     * 구독 고객에게 구독을 만들고 그 구독(createSubscription의 subscription)을 반환한다.
     *
     * @param  string  $customerId  고객 ID
     * @param  list<array{productId: string, quantity: int}>  $items  구독 항목
     * @param  list<array<string, mixed>>  $discounts  붙일 할인(discountId, appliesTo, duration)
     * @param  bool|null  $sendInvoiceEmail  청구서 이메일 발송 여부, null이면 이 필드를 보내지 않는다(PortOne 기본값)
     * @return array<string, mixed>
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function createSubscription(string $customerId, array $items, array $discounts, ?bool $sendInvoiceEmail): array;

    /**
     * PortOne 구독을 바로 끝낸다(cancelSubscription). PortOne은 구독을 ENDED로 바꾸고 Subscription.Ended를 보낸다(T-057).
     *
     * @param  string  $subscriptionId  PortOne 구독 ID
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function cancelSubscription(string $subscriptionId): void;

    /**
     * FAILED 청구서의 결제를 다시 요청한다(retrySubscriptionInvoice). 결과는 Invoice.Paid 웹훅으로 오며, 거절은
     * 웹훅 없이 오류 응답으로 온다(T-057).
     *
     * @param  string  $invoiceId  PortOne 청구서 ID
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function retrySubscriptionInvoice(string $invoiceId): void;

    /**
     * PortOne 구독을 고친다(updateSubscription). $changes에 있는 키만 보낸다: items(전체 항목 목록), endDate(Y-m-d,
     * null이면 종료일을 지운다), nextBillingDate(Y-m-d), sendInvoiceEmail.
     *
     * @param  string  $subscriptionId  PortOne 구독 ID
     * @param  array{items?: list<array{productId: string, quantity: int}>, endDate?: string|null, nextBillingDate?: string, sendInvoiceEmail?: bool}  $changes  바꿀 값
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function updateSubscription(string $subscriptionId, array $changes): void;

    /**
     * PortOne 구독을 일시 정지한다(pauseSubscription).
     *
     * @param  string  $subscriptionId  PortOne 구독 ID
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function pauseSubscription(string $subscriptionId): void;

    /**
     * 일시 정지한 PortOne 구독을 다시 시작한다(resumeSubscription).
     *
     * @param  string  $subscriptionId  PortOne 구독 ID
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function resumeSubscription(string $subscriptionId): void;

    /**
     * PortOne 구독에 할인을 붙인다(addSubscriptionDiscount).
     *
     * @param  string  $subscriptionId  PortOne 구독 ID
     * @param  array{discountId: string, appliesTo: array<string, mixed>, duration: array<string, mixed>}  $discount  Coupon::toPortOne()의 값
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function addSubscriptionDiscount(string $subscriptionId, array $discount): void;

    /**
     * PortOne 구독에서 할인의 모든 적용을 뗀다(removeSubscriptionDiscount, appliesTo 없이; T-058).
     *
     * @param  string  $subscriptionId  PortOne 구독 ID
     * @param  string  $discountId  PortOne 할인 ID
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function removeSubscriptionDiscount(string $subscriptionId, string $discountId): void;

    /**
     * 결제수단 등록 전의 PortOne 구독을 만든다(preRegisterSubscription). 응답의 registrationSecret은 다시 읽을 수 없다(T-059).
     *
     * @param  array{id: string, name: string, email?: string}  $customer  구독 고객
     * @param  list<array{productId: string, quantity: int}>  $items  구독 항목
     * @param  list<array<string, mixed>>  $discounts  Coupon::toPortOne()의 값 목록
     * @param  bool|null  $sendInvoiceEmail  청구서 이메일 발송 여부, null이면 보내지 않는다
     * @return array{subscription: array<string, mixed>, registrationSecret: string}
     *
     * @throws ConfigurationException API Secret이 설정되지 않았을 때(요청 없음)
     * @throws PortOneException PortOne이 요청을 거절했을 때(원문 그대로)
     */
    public function preRegisterSubscription(array $customer, array $items, array $discounts, ?bool $sendInvoiceEmail): array;
}

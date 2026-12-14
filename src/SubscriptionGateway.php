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
}

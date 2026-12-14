<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Http\Controllers;

use Cable8mm\LaravelPortone\Events\PaymentEventSource;
use Cable8mm\LaravelPortone\Events\WebhookFailed;
use Cable8mm\LaravelPortone\Events\WebhookReceived;
use Cable8mm\LaravelPortone\Exceptions\AmountMismatchException;
use Cable8mm\LaravelPortone\Exceptions\ConfigurationException;
use Cable8mm\LaravelPortone\Exceptions\DuplicatePaymentException;
use Cable8mm\LaravelPortone\Exceptions\PaymentNotFoundException;
use Cable8mm\LaravelPortone\Exceptions\PaymentNotPaidException;
use Cable8mm\LaravelPortone\PaymentOperations;
use Cable8mm\LaravelPortone\PortOneWebhookVerifier;
use Cable8mm\LaravelPortone\SubscriptionOperations;
use Cable8mm\LaravelPortone\WebhookLog;
use Cable8mm\PortonePhp\Exception\PortOneException;
use Cable8mm\PortonePhp\Exception\WebhookVerificationException;
use Cable8mm\PortonePhp\Webhook\UnrecognizedWebhook;
use Cable8mm\PortonePhp\Webhook\Webhook;
use Cable8mm\PortonePhp\Webhook\WebhookBillingKey;
use Cable8mm\PortonePhp\Webhook\WebhookCustomer;
use Cable8mm\PortonePhp\Webhook\WebhookInvoice;
use Cable8mm\PortonePhp\Webhook\WebhookSubscription;
use Cable8mm\PortonePhp\Webhook\WebhookTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * 포트원 웹훅 수신 컨트롤러.
 *
 * 원문(raw body)으로 서명을 검증한 뒤, 어떤 효과보다 먼저 webhook-id의 웹훅 기록을 남기고(WebhookLog),
 * 처음 처리하는 webhook-id만 처리한다. Transaction.Paid면 결제 ID로 결제를 확정하고, 취소 웹훅(Transaction.Cancelled·
 * Transaction.PartialCancelled)이면 PortOne을 조회해 취소 상태를 맞춘다(둘 다 source webhook). BillingKey.Issued·BillingKey.Deleted는
 * 빌링키 기록을 ISSUED·DELETED로 바꾼다. Subscription·Invoice 웹훅은 그 구독 기록에, Customer.PaymentMethodRevoked는 그
 * 고객 기록에 적용한다(FR-175 to FR-178). 그 밖의 종류는 레코드를 건드리지 않는다. 효과와 처리 완료 표시는 한 트랜잭션이며, 커밋 뒤 결제 이벤트, 이어서 WebhookReceived를 발송한다.
 * 이미 처리된 webhook-id는 아무것도 하지 않고 200을 반환한다. 설정 누락이나 PortOne 예외로 처리가 실패하면 효과를
 * 롤백하고 기록을 실패로 표시한 뒤 WebhookFailed만 발송하고 예외를 전파해 PortOne이 다시 보내게 한다.
 * 성공 200(빈 응답), 검증 실패 400, Secret 미설정 500을 반환한다.
 */
final class WebhookController
{
    /**
     * 웹훅 요청을 검증하고 이벤트로 변환한다.
     *
     * @param  Request  $request  포트원 웹훅 HTTP 요청
     * @param  PortOneWebhookVerifier  $verifier  서명 검증기
     * @param  PaymentOperations  $operations  결제 확정과 취소 동기화
     * @param  WebhookLog  $log  webhook-id별 웹훅 기록
     * @param  SubscriptionOperations  $subscriptions  구독·청구서·고객 웹훅 처리
     * @return Response 빈 응답 (200 검증 성공, 400 검증 실패, 500 Secret 미설정)
     *
     * @throws ConfigurationException|PortOneException 처리가 실패했을 때(WebhookFailed 발송 뒤)
     */
    public function __invoke(Request $request, PortOneWebhookVerifier $verifier, PaymentOperations $operations, WebhookLog $log, SubscriptionOperations $subscriptions): Response
    {
        $secret = config('portone.webhook_secret');

        if (! is_string($secret) || $secret === '') {
            return response('', 500);
        }

        $webhookId = $request->headers->get('webhook-id');

        try {
            $webhook = $verifier->verify(
                $request->getContent(),
                $webhookId,
                $request->headers->get('webhook-signature'),
                $request->headers->get('webhook-timestamp'),
                $secret,
            );
        } catch (WebhookVerificationException) {
            return response('', 400);
        }

        if ($webhookId === null) {
            return response('', 400);
        }

        $type = $this->type($webhook);

        try {
            $processed = $log->process(
                $webhookId,
                $type,
                $this->recordedBody($webhook, $request->getContent()),
                fn () => $this->applyEffect($webhook, $operations, $subscriptions),
            );
        } catch (ConfigurationException|PortOneException $exception) {
            $log->markFailed($webhookId, $exception);
            event(new WebhookFailed($webhookId, $type, $exception));

            throw $exception;
        }

        if (! $processed) {
            return response('', 200);
        }

        event(new WebhookReceived($webhook, $webhookId));

        return response('', 200);
    }

    /**
     * 웹훅 기록에 남길 본문을 반환한다. BillingKey 웹훅은 빌링키 값을 [REDACTED]로 바꾸고, 나머지는 받은 그대로이다.
     *
     * @param  Webhook  $webhook  검증된 포트원 웹훅 객체
     * @param  string  $body  받은 그대로의 요청 본문
     */
    private function recordedBody(Webhook $webhook, string $body): string
    {
        if (! $webhook instanceof WebhookBillingKey || $webhook->data->billingKey === '') {
            return $body;
        }

        return str_replace($webhook->data->billingKey, '[REDACTED]', $body);
    }

    /**
     * 웹훅 종류를 반환한다. 알 수 없는 웹훅은 본문의 type, 그것도 없으면 빈 문자열이다.
     *
     * @param  Webhook  $webhook  검증된 포트원 웹훅 객체
     */
    private function type(Webhook $webhook): string
    {
        if ($webhook instanceof WebhookTransaction || $webhook instanceof WebhookBillingKey || $webhook instanceof WebhookSubscription || $webhook instanceof WebhookInvoice || $webhook instanceof WebhookCustomer) {
            return $webhook->type;
        }

        $type = $webhook instanceof UnrecognizedWebhook ? ($webhook->body['type'] ?? null) : null;

        return is_string($type) ? $type : '';
    }

    /**
     * 웹훅 종류의 효과를 적용한다. 결제 레코드가 없으면 건너뛴다.
     *
     * Transaction.Paid는 결제를 확정한다. PortOne이 아직 결제되지 않았다고 하면 레코드를 그대로 두고, 금액이 다르면
     * 금액 불일치 결과를 저장한 뒤 처리를 마친다. 취소 웹훅은 취소 상태를 맞춘다. BillingKey.Issued·BillingKey.Deleted는
     * PortOne에 빌링키를 조회해 찾은 빌링키 기록을 ISSUED·DELETED로 바꾼다.
     *
     * @param  Webhook  $webhook  검증된 포트원 웹훅 객체
     * @param  PaymentOperations  $operations  결제 확정과 취소 동기화
     * @param  SubscriptionOperations  $subscriptions  구독·청구서·고객 웹훅 처리
     */
    private function applyEffect(Webhook $webhook, PaymentOperations $operations, SubscriptionOperations $subscriptions): void
    {
        if ($webhook instanceof WebhookSubscription) {
            $subscriptions->applySubscriptionWebhook($webhook->data->subscriptionId);

            return;
        }

        if ($webhook instanceof WebhookInvoice) {
            $subscriptions->applyInvoiceWebhook($webhook->type, $webhook->data->invoiceId, $webhook->data->subscriptionId);

            return;
        }

        if ($webhook instanceof WebhookCustomer) {
            if ($webhook->type === 'Customer.PaymentMethodRevoked') {
                $subscriptions->applyPaymentMethodRevoked($webhook->data->customerId);
            }

            return;
        }

        if ($webhook instanceof WebhookBillingKey) {
            $operations->applyBillingKeyWebhook($webhook->type, $webhook->data->billingKey);

            return;
        }

        if (! $webhook instanceof WebhookTransaction) {
            return;
        }

        try {
            match ($webhook->type) {
                'Transaction.Paid' => $operations->completeByPaymentId($webhook->data->paymentId, PaymentEventSource::Webhook),
                'Transaction.Cancelled', 'Transaction.PartialCancelled' => $operations->syncByPaymentId($webhook->data->paymentId, PaymentEventSource::Webhook),
                default => null,
            };
        } catch (PaymentNotFoundException|PaymentNotPaidException|AmountMismatchException|DuplicatePaymentException) {
            // 이 패키지로 만들지 않은 결제, 아직 결제되지 않은 결제, 저장을 마친 금액 불일치·중복 결제는 처리 성공이다.
        }
    }
}

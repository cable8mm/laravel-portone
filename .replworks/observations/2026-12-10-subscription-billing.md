# 2026-12-10 subscription-billing

- Task: T-057
- Boundary: PRODUCT_SPEC.md External Systems, "PortOne V2 subscriptions" U1, U2, U3, U4, U5, U7, U12
- Probe: `probes/2026-12-10-subscription-billing/probe.php` (phases `run`, `lists`, `check`) and `receiver.php` (served on 127.0.0.1:8001 behind the cloudflared tunnel registered as the V2 webhook URL, webhook version 2024-04-25)
- Recorded result: `probes/2026-12-10-subscription-billing/observation.json` (billing keys, card numbers, BIN, approval numbers, and raw PG responses replaced by `[REDACTED]`)
- Observed at: 2026-12-10T07:13Z to 07:21Z and 16:30Z (`check`), https://api.portone.io, test store, KCP_V2 test channel (`PORTONE_E2E_CHANNEL_KEY`), billing keys issued server-side from the `PORTONE_E2E_CARD_*` test card
- Status: U1, U2, U3, U4, U5, U7, U12 recorded.

## Scenario

1. setup: issueBillingKey K1, createSubscriptionCustomer C1, createSubscriptionProduct (RECURRING, 1 MONTH, 1000 KRW).
2. U1: createSubscription S1; getSubscription, getSubscriptionInvoice, getPayment of the invoice payment.
3. U2, U7: chargeTestSubscription S1 `simulateFailure: true` (F1); getSubscription, getSubscriptionInvoice F1, the three invoice lists.
4. U3: retrySubscriptionInvoice F1.
5. U12: chargeTestSubscription failure (F2), cancelSubscriptionInvoice F2, regenerateSubscriptionInvoice F2; cancelPayment of the first invoice payment.
6. U3: chargeTestSubscription failure (F3), revokeSubscriptionCustomerPaymentMethod C1, retrySubscriptionInvoice F3.
7. U5: createSubscriptionCustomer C2 without a billing key; createSubscription S2 for C2. issueBillingKey K3, createSubscriptionCustomer C4, deleteBillingKey K3, createSubscription S4.
8. U4: issueBillingKey K2, createSubscriptionCustomer C3, createSubscription S3, updateSubscription S3 endDate today, then endDate tomorrow.
9. `lists` phase (about 5 minutes later): the three invoice lists again.
10. `check` phase (2026-12-11 01:30 KST): getSubscription and getSubscriptionInvoices S3; cleanup: cancelSubscription S1, archiveSubscriptionProduct.

All 29 webhooks (27 in the run, 2 later) passed `WebhookVerifier::verify()` with the real webhook secret. No duplicate delivery happened.

## Observation

### U1: paid first invoice

- createSubscription returned the subscription ACTIVE; nextBillingAt one month later, lastBilledAt now.
- Webhooks, all in the same second: Subscription.Created, Invoice.Paid, Subscription.Activated (Invoice.Paid arrived before Subscription.Activated).
- No Transaction.Paid webhook was sent for the invoice payment, nor for any later invoice payment (retry, regenerate). No Transaction.Failed was sent for any failed invoice payment.
- The invoice: status PAID, sequence 1, regenerationSeq 0, source AUTO, method CARD_BILLING, isTest true, totalAmount 1000; `payment` has paymentId, billingKey, attemptCount 1, lastAttemptedAt, refunds [].
- getPayment(invoice.payment.paymentId): status PAID, amount.total 1000 (= totalAmount), amount.paid 1000, method PaymentMethodCard, billingKey present, channel TEST / KCP_V2, transactionId, paidAt. The paymentId equals the invoice id without the `inv-` prefix and hyphens (observed only; not documented).

### U2: failed invoice payment (chargeTestSubscription `simulateFailure: true`)

- Webhook: Invoice.PaymentFailed only. No Subscription webhook.
- The subscription stayed ACTIVE. nextBillingAt moved to the cycle after the charged one (chargeTestSubscription charges the next due cycle early, so this move belongs to the test charge, not necessarily to a scheduled failure).
- The invoice: status FAILED, sequence 2, `payment.failure` {type PG_PROVIDER, pgCode LOOP_TEST_FAILURE, pgMessage, reason OTHER}, attemptCount 1, a paymentId.

### U3: retrySubscriptionInvoice

- Success (F1, billing key valid): the response is the same invoice, now PAID, same invoiceId, same paymentId, attemptCount 2. Webhook: Invoice.Paid with the same invoiceId; no Transaction webhook. getPayment of that paymentId: PAID, 1000. The subscription stayed ACTIVE, nextBillingAt and lastBilledAt unchanged.
- Failure (F3, payment method revoked): synchronous 409 `SUBSCRIPTION_CUSTOMER_HAS_NO_BILLING_KEY`. No webhook. The invoice stayed FAILED with attemptCount 1; the subscription stayed ACTIVE.
- Not observed: a retry that reaches the PG and is declined (simulateFailure exists only on chargeTestSubscription).

### U5: createSubscription without a usable payment method

- createSubscriptionCustomer without billingKey: 400 `INVALID_REQUEST`, "missing required field billingKey"; a subscription customer always has a billing key.
- createSubscription for that (non-existent) customer: 404 `SUBSCRIPTION_CUSTOMER_NOT_FOUND`.
- deleteBillingKey on the billing key of C4 directly: BillingKey.Deleted webhook only; no Customer.PaymentMethodRevoked; getSubscriptionCustomer still returned the customer ACTIVE with its billingKey and card summary.
- createSubscription for C4 then: synchronous 409 `SUBSCRIPTION_CUSTOMER_HAS_NO_BILLING_KEY`; no subscription was created (getSubscription 404), no webhook.
- Subscription.Incomplete was not produced: PortOne refuses the request before creating a subscription. A first invoice declined by the PG could not be produced on the test channel.

### U7: FAILED invoices missing from the lists

- getSubscriptionInvoices(S1) and getSubscriptionCustomerInvoices(C1) listed only the sequence-1 invoice of createSubscription, right after the run and again 5 minutes later (totalCount 1). Every invoice created by chargeTestSubscription (sequences 2 to 4, FAILED, PAID after retry, CANCELED) and the regenerated invoice were missing.
- getSubscriptionInvoicesAll returned no invoice at all (totalCount 0), with and without `statuses: [FAILED]`, though every invoice of the run has isTest true like the listed one.
- getSubscriptionInvoice by id returned every one of them.
- Conclusion: in test mode the lists do not show invoices produced by chargeTestSubscription or regenerateSubscriptionInvoice, so U7 was not a FAILED-status filter. Whether the lists show every invoice of a live (non-test) subscription is not observed.

### U12: Invoice.Canceled, Invoice.Regenerated, Invoice.PaymentRefunded

- Invoice.Canceled: sent by cancelSubscriptionInvoice on a FAILED invoice; data keys invoiceId, subscriptionId, customerId, storeId; the invoice became CANCELED.
- Invoice.Regenerated: sent by regenerateSubscriptionInvoice on that CANCELED invoice; data keys invoiceId (the new invoice), originalInvoiceId (the canceled one; not in the guide), subscriptionId, customerId, storeId. The new invoice has the same sequence, regenerationSeq 1, and was paid at once: Invoice.Paid with the new invoiceId followed. The original stayed CANCELED.
- Invoice.PaymentRefunded: sent by cancelPayment (full amount) of the sequence-1 invoice payment, together with Transaction.Cancelled for the same paymentId; data keys invoiceId, subscriptionId, customerId, storeId. The invoice stayed PAID; `payment.refunds` gained {cancellationId, amount 1000, refundedAt, reason}. The subscription was unchanged.

### U4: end date

- updateSubscription endDate = today (2026-12-10, KST): 400 `INVALID_REQUEST`, "end_date violated the rule must be after bill_start_date".
- updateSubscription endDate = 2026-12-11: accepted; the subscription stayed ACTIVE, endDate 2026-12-11, nextBillingAt became null at once. Webhook: Subscription.Updated.
- At 2026-12-11 00:00 KST (2026-12-10T15:00:04Z) the subscription ended: Subscription.Ended (data keys subscriptionId, customerId, storeId) at 15:00:05Z; getSubscription: status ENDED, endReason END_DATE_REACHED, endedAt 15:00:04Z, nextBillingAt null.
- No invoice was created on the end date: getSubscriptionInvoices S3 still lists only the sequence-1 invoice, and no Invoice webhook arrived.
- endDate is exclusive: the subscription ends at 00:00 KST of endDate.

### Cleanup (side observation)

- cancelSubscription on the ACTIVE S1 returned status ENDED, endReason CANCELED, endedAt now, canceledAt null; the only webhook was Subscription.Ended.

## Impact on dependent requirements (for human confirmation)

- FR-176: a subscription invoice payment never sends Transaction.Paid, so FR-176 is the only path that records it; getPayment of invoice.payment.paymentId works as for a billing-key payment.
- FR-176 / FR-177: a retried invoice keeps its invoiceId and paymentId, so the Payment record created on Invoice.Paid matches the retry.
- FR-178: Invoice.PaymentRefunded comes with Transaction.Cancelled for the same paymentId, so FR-081 and FR-178 both run the cancellation sync on that Payment record.
- FR-172 / RD-56: the invoice lists cannot be relied on to find paid invoices of a test subscription; the recovery of a missed Invoice.Paid needs another source (decision needed).
- FR-180: a retry refused synchronously (409 `SUBSCRIPTION_CUSTOMER_HAS_NO_BILLING_KEY`) sends no webhook, so FR-177 never counts it and the subscription stays PAST_DUE (decision needed).
- FR-171 / U5: createSubscription without a usable billing key fails before a subscription exists; no Subscription.Incomplete arises from EL-079.
- Webhook typing: Invoice.Regenerated carries originalInvoiceId.

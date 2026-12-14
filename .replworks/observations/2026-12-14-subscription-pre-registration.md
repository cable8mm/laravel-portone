# 2026-12-14 subscription-pre-registration

- Task: T-059
- Boundary: PRODUCT_SPEC.md External Systems, "PortOne V2 subscriptions open items" U10
- Probe: `probes/2026-12-14-subscription-pre-registration/probe.php` (phases `pre`, `after`, `cleanup`) and `router.php` (served on 127.0.0.1:8001 behind the cloudflared tunnel registered as the V2 webhook URL, webhook version 2024-04-25; it also serves the registration page)
- Recorded result: `probes/2026-12-14-subscription-pre-registration/observation.json` (registrationSecret, billing keys, card numbers, BIN, approval numbers, and raw PG responses replaced by `[REDACTED]`; comparisons recorded as booleans under `derived`)
- Observed at: 2026-12-14T06:54Z to 07:04Z, https://api.portone.io, test store, KCP_V2 test channel (`PORTONE_E2E_CHANNEL_KEY`), browser SDK loaded from `https://cdn.portone.io/v2/browser-sdk.js` in the Claude desktop browser pane; the human entered the `PORTONE_E2E_CARD_*` test card in the KCP test window
- Status: U10 recorded.

## Scenario

1. `pre`: createSubscriptionProduct P (RECURRING, 1 MONTH, 1000 KRW); preRegisterSubscription S1 with a new customer C1 (id, name, email), item P x1, sendInvoiceEmail false; getSubscription S1, getSubscriptionCustomer C1, getSubscriptionInvoices S1; previewSubscriptionInvoice S1; updateSubscription S1 nextBillingDate +3 days.
2. Browser: the page calls `PortOne.requestSubscriptionRegistration` with storeId, channelKey, subscriptionId, registrationSecret (delivered in the page body, never in a URL), billingKeyMethod CARD, issueName, issueId, redirectUrl; the human registers the test card; the page posts the promise result to the router.
3. `after`: getSubscription S1, getSubscriptionCustomer C1, getSubscriptionInvoices S1, getPayment of the first invoice, getBillingKeyInfo of the customer's billing key.
4. `cleanup`: cancelSubscription S1, archiveSubscriptionProduct P.

All 6 webhooks of the run passed `WebhookVerifier::verify()` with the real webhook secret (one more, Subscription.Ended of a T-058 subscription at 06:55:57Z, is unrelated).

## Observation

### Browser SDK

- `requestSubscriptionRegistration(request)` first appears in @portone/browser-sdk 0.1.14 (2026-11-19); 0.1.13 has no subscription function. The current releases are 0.2.0 to 0.2.2.
- Request (SubscriptionRegistrationRequest): storeId, channelKey, subscriptionId, and registrationSecret are required. Optional: billingKeyMethod (CARD or PAYPAL), issueName, issueId (required by Smartro V2, NICE V2, Welcome Payments), windowType, redirectUrl (required for redirect windows, most mobile), forceRedirect, appScheme, locale, offerPeriod, productType, bypass, popup, iframe. The amount, order name, and buyer come from the subscription and are not passed.
- The SDK type documents that registrationSecret must be delivered in the page response body, not in a URL.
- Promise result on PC (KCP_V2, iframe/popup window): `{ transactionType: "SUBSCRIPTION_REGISTRATION", subscriptionId, paymentId, billingKey }`; on failure the type adds code, message, pgCode, pgMessage. No redirect happened on PC.
- The promise paymentId equals the first invoice's paymentId (`derived`).

### preRegisterSubscription and the INCOMPLETE subscription

- Response: `{ subscription, customer, registrationSecret }`. registrationSecret is a 48-character string.
- registrationSecret is returned only by preRegisterSubscription: getSubscription has no such field before or after registration.
- S1: status INCOMPLETE; no nextBillingAt, lastBilledAt, or billStartDate; items, discounts, interval, sendInvoiceEmail as sent.
- C1 is created ACTIVE without a billing key (billingKey and billingKeyMethod null).
- No webhook is sent at pre-registration: neither Customer.Created nor Subscription.Created.
- No invoice exists (getSubscriptionInvoices: empty).
- previewSubscriptionInvoice: 409 SUBSCRIPTION_STATUS_NOT_ALLOWED ("구독 등록이 끝나지 않아 청구 일시를 정할 수 없습니다").
- updateSubscription with nextBillingDate: 409 SUBSCRIPTION_STATUS_NOT_ALLOWED ("구독 등록이 끝나지 않아 다음 청구일을 지정할 수 없습니다").

### After registration

- Webhooks, all at 07:03:41Z, in this receipt order: Customer.PaymentMethodRegistered (C1), Customer.Created (C1), Subscription.Created (S1), Invoice.Paid (first invoice), Subscription.Activated (S1).
- S1: ACTIVE; billStartDate 2026-12-14 (the registration date); lastBilledAt the registration time; nextBillingAt 2027-01-14T07:03:00Z (one interval later, seconds dropped).
- C1: billingKeyMethod CARD with the registered card; getBillingKeyInfo of that key: ISSUED on the KCP_V2 test channel.
- First invoice: sequence 1, source AUTO, PAID, totalAmount 1000, paymentId equal to the promise paymentId.
- getPayment: PAID, amount 1000, the customer of the subscription, billingKey equal to the customer's billing key (`derived`).

### Cleanup

- cancelSubscription S1 sends Subscription.Ended (07:04:35Z), as recorded by T-057.

## Consequences for the specs

- EL-104 (FR-191) must return storeId, channelKey, subscriptionId, and registrationSecret. registrationSecret cannot be read again from PortOne, so returning it without a request requires storing it at EL-103 time.
- The Application needs @portone/browser-sdk 0.1.14 or later for requestSubscriptionRegistration; TECH_STACK.md states ^0.1.13.
- FLOW-009 holds: no webhook before registration; at registration Customer, Subscription, and Invoice webhooks end in ACTIVE with a PAID first invoice.
- Preview and billing-date change are refused on INCOMPLETE subscriptions with 409 SUBSCRIPTION_STATUS_NOT_ALLOWED.

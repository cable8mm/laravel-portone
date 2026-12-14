# 2026-12-11 subscription-changes

- Task: T-058
- Boundary: PRODUCT_SPEC.md External Systems, "PortOne V2 subscriptions open items" U6, U8, U9, U11
- Probe: `probes/2026-12-11-subscription-changes/probe.php` (phases `run`, `remove`, `check`, `u11`, `u11check`) and `receiver.php` (served on 127.0.0.1:8001 behind the cloudflared tunnel registered as the V2 webhook URL, webhook version 2024-04-25)
- Recorded result: `probes/2026-12-11-subscription-changes/observation.json` (billing keys, card numbers, BIN, approval numbers, and raw PG responses replaced by `[REDACTED]`; billing key comparisons recorded as booleans under `derived`)
- Observed at: 2026-12-11T03:03Z to 03:06Z and 15:24Z to 15:26Z (`check`, `u11`), https://api.portone.io, test store, KCP_V2 test channel (`PORTONE_E2E_CHANNEL_KEY`), billing keys issued server-side from the `PORTONE_E2E_CARD_*` test card
- Status: U6, U8, U9, U11 recorded (U11 without the webhooks of the moved billing). History of U11: `check` ran at 2026-12-12 00:24 KST, before the moved billing time of S3 (12:04 KST), and its cleanup cancelled S3, so `u11` repeated the move on S5; `u11check` read S5 two minutes after its due time, found it not yet billed, and cancelled it, so `u11b` repeated the move on S6, which was read after its billing.

## Scenario

1. setup: issueBillingKey K1, createSubscriptionCustomer C1; RECURRING products P1 (1 MONTH, 1000 KRW), P2 (1 MONTH, 2500 KRW), P3 (1 YEAR, 1000 KRW); discounts PERCENT 10, AMOUNT 300 KRW, PERCENT 20, PERCENT 5 archived, PERCENT 5 with redeemBy today.
2. U8: createSubscription S1 with P1 x2 and P2 x1, the PERCENT 10 discount on SUBSCRIPTION for ONCE and the AMOUNT 300 discount on PRODUCTS [P2] for CYCLES 2; three chargeTestSubscription calls; each invoice, getPayment, and getSubscriptionDiscountUsages.
3. U9: createSubscription S2 with P1 and P2; addSubscriptionDiscount refusals and acceptances; removeSubscriptionDiscount; updateSubscription and createSubscription with a MONTH and a YEAR product; updateSubscription with an archived product.
4. U11: createSubscription S3 with P1; updateSubscription nextBillingDate today, then tomorrow.
5. U6: issueBillingKey K2 and K3; createSubscriptionCustomer C2 with K2; createSubscription S4; createSubscriptionCustomer C2 again with K3; chargeTestSubscription S4.
6. `remove` phase: removeSubscriptionDiscount without appliesTo for a discount attached twice to S2.
7. `check` phase (2026-12-12 00:24 KST): the discount whose redeemBy (2026-12-11) has passed; cleanup: cancelSubscription S1 to S4, archive products and discounts.
8. `u11` phase: product P4, createSubscription S5, updateSubscription nextBillingDate 2026-12-13. `u11check` reads S5 after its moved billing time and cleans up.

All 32 webhooks of the run passed `WebhookVerifier::verify()` with the real webhook secret.

## Observation

### U8: amounts and discount usage

- Invoice items carry productId, quantity, and amount = unitPrice x quantity (P1 x2: 2000).
- Invoice discounts carry discountId, name, type, value, productIds (empty for SUBSCRIPTION), and discountAmount.
- Order of application: PRODUCTS discounts first, on the amounts of their products; then SUBSCRIPTION discounts one after another in the order they were attached (appliedAt), each on the amount left by the previous ones. Fractions are rounded half up (10% of 2375 = 238).
  - S1 first invoice: 2000 + 2500; AMOUNT 300 on P2 -> 4200; PERCENT 10 -> discountAmount 420; totalAmount 3780 (supplyAmount 3436, vatAmount 344).
  - S2 preview: 1000 + 2500; PERCENT 20 on [P1, P2] 700 and AMOUNT 300 on [P1] 300 -> 2500; PERCENT 5 125 -> 2375; PERCENT 10 238 -> 2137; PERCENT 20 427 -> totalAmount 1710.
- getPayment of every invoice payment: amount.total = amount.paid = invoice.totalAmount, amount.discount 0, amount.vat = vatAmount, amount.supply = supplyAmount.
- Usage: a discount application carries status ACTIVE or EXHAUSTED and, for ONCE and CYCLES, remainingCount. ONCE was used up by the first invoice (remainingCount 0, EXHAUSTED); CYCLES 2 by the first and second invoices; the third and fourth invoices had no discounts (4500). FOREVER applications have no remainingCount. EXHAUSTED applications stay in getSubscription discounts and getSubscriptionDiscountUsages; no webhook marks the change.
- previewSubscriptionInvoice returns the next invoice (billingAt, sequence, items, discounts, supplyAmount, vatAmount, totalAmount) with the same arithmetic.

### U9: discount and item errors

- createSubscriptionDiscount with redeemBy yesterday: 400 `INVALID_REQUEST` "redeem_by violated the rule must not be before today"; no discount exists, so addSubscriptionDiscount then returns 404 `SUBSCRIPTION_DISCOUNT_NOT_FOUND`. redeemBy today is accepted and the discount attaches the same day.
- addSubscriptionDiscount with an archived discount: 409 `SUBSCRIPTION_DISCOUNT_ARCHIVED`.
- Several SUBSCRIPTION applications on one subscription are accepted (three were attached to S2).
- Overlapping PRODUCTS applications are accepted (PERCENT 20 on [P1, P2] with AMOUNT 300 on [P1]).
- One discount attached a second time with the same appliesTo type is refused with 409 `SUBSCRIPTION_DISCOUNT_ALREADY_APPLIED` (PERCENT 10 SUBSCRIPTION again; PERCENT 20 PRODUCTS [P2] after PERCENT 20 PRODUCTS [P1, P2]). With another appliesTo type it is accepted (PERCENT 20 on SUBSCRIPTION and on PRODUCTS).
- Every accepted addSubscriptionDiscount sends Subscription.DiscountAdded (discountId, subscriptionId, customerId).
- removeSubscriptionDiscount with appliesTo removes that application only; without appliesTo it removes every application of the discount. Each call sends one Subscription.DiscountRemoved.
- updateSubscription with a MONTH and a YEAR product: 409 `SUBSCRIPTION_INTERVAL_MISMATCH`; createSubscription with them: 409 `SUBSCRIPTION_INTERVAL_MISMATCH`.
- updateSubscription with an archived product: 409 `SUBSCRIPTION_PRODUCT_ARCHIVED`.
- After redeemBy has passed (2026-12-12 KST, redeemBy 2026-12-11): getSubscriptionDiscount still returns the discount, not archived; addSubscriptionDiscount is refused with 409 `SUBSCRIPTION_DISCOUNT_REDEEM_BY_PASSED`; an application attached before keeps applying (S2 preview still deducted it).
- cancelSubscription sends Subscription.Ended per subscription (four in the same second).

### U11: nextBillingDate

- updateSubscription nextBillingDate today: 400 `INVALID_REQUEST` "next_billing_date violated the rule must be after today" (the documented rule).
- nextBillingDate tomorrow: accepted; nextBillingAt became 2026-12-12T03:04:00Z, keeping the time of day of the original billing time; Subscription.Updated was sent; previewSubscriptionInvoice showed sequence 2, billingAt 2026-12-12T03:04:00Z, totalAmount 1000 (no proration).
- S5 (created 2026-12-12 00:25 KST): nextBillingDate 2026-12-13 gave nextBillingAt 2026-12-12T15:25:00Z, the time of day of creation in KST.
- At 2026-12-12T15:27:25Z, about 2 minutes after the moved nextBillingAt (15:25:00Z), S5 was not billed: nextBillingAt and lastBilledAt were unchanged, getSubscriptionInvoices listed only the first invoice, and no Invoice webhook had arrived. `u11check` then cancelled S5, so whether and when it would have been billed is not observed.
- S6 (created 2026-12-13 00:28 KST, nextBillingDate 2026-12-14, nextBillingAt 2026-12-13T15:28:00Z) was billed: lastBilledAt 2026-12-13T15:30:01Z, about 2 minutes after the due time; the invoice is sequence 2, source AUTO, billingAt 2026-12-13T15:28:00Z (the moved time), PAID, totalAmount 1000; nextBillingAt then became 2027-01-13T15:28:00Z, one interval after the moved date.
- The scheduled invoice is listed by getSubscriptionInvoices (unlike the chargeTestSubscription invoices of T-057).
- Not observed: the webhooks of the moved billing. The session that ran the receiver ended before the due time, so the receiver and `u11watch` were not running; S6 was read on 2026-12-14 15:41 KST.

### U6: replacing the billing key of a subscription customer

- createSubscriptionCustomer with the existing id and another billing key succeeds; the response and getSubscriptionCustomer carry the new billing key; Customer.PaymentMethodRegistered is sent (no Customer.Updated, no Customer.PaymentMethodRevoked).
- The previous billing key stays ISSUED at PortOne (getBillingKeyInfo status ISSUED, deletedAt null); no BillingKey webhook.
- The next invoice of the customer's existing subscription is paid with the new billing key (invoice.payment.billingKey and getPayment billingKey equal the new key).

## Impact on dependent requirements (for human confirmation)

- External Systems: the documented limits "at most one SUBSCRIPTION application" and "PRODUCTS product ids that do not overlap" do not hold; the observed limit is one application per discount and appliesTo type.
- EL-078 discounts: one discountId can appear twice (SUBSCRIPTION and PRODUCTS); an application also has status and remainingCount.
- EL-099 / FR-187: removeSubscriptionDiscount without appliesTo removes every application of the discount.
- FR-187: "redeemBy before the current date" matches PortOne: redeemBy today is accepted, and after redeemBy PortOne refuses with 409 `SUBSCRIPTION_DISCOUNT_REDEEM_BY_PASSED`; an attached discount keeps applying.
- FR-185: the previous Billing key record stays ISSUED at PortOne after EL-083.
- FR-176: invoice.totalAmount equals the paid amount for quantities, several products, and both discount types.

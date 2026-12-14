# 2026-12-14 invoice email template

- Task: T-065 (EL-112). Probe: `probes/2026-12-14-invoice-email-template/`.
- Status: done. Template creation needs an undocumented required field; portone-php v0.12.0 (T-076) sends it.

## Observed

1. createSubscriptionInvoiceEmailTemplate (`POST /invoice-email-templates`) with the published OpenAPI body (name, senders.koKr with companyName and email, events [PAID]): 400 `INVALID_REQUEST`, "missing required field \"fromEmail\"" at the end of the body. The same happened through `SubscriptionCatalog::createInvoiceEmailTemplate` (portone-php v0.11.0).
2. A `fromEmail` inside `senders.koKr`: the same 400; the field is read at the top level.
3. A top-level `fromEmail` string: 400 "expected '{'"; the field is an object.
4. A top-level `fromEmail` `{}`: 400 "expected '\"'"; `{"type": "X"}`: 400 "illegal value of discriminator field \"type\"". The field is a union keyed by `type`.
5. The live OpenAPI (https://developers.portone.io/api/schema/v2/openapi.json, read 2026-12-14) has no `fromEmail` in any schema; CreateSubscriptionInvoiceEmailTemplateBody lists storeId, name, logoImageUrl, senders, and events, with name, senders, and events required.
6. `fromEmail` `{"type": "PORTONE"}` is accepted: 200 with `invoiceEmailTemplate` {id, name, senders, fromEmail {type PORTONE}, events, isActive false, createdAt}; the template was deleted right after. `type` values DEFAULT, CUSTOM, STORE, NO_REPLY, NOREPLY, PORTONE_DEFAULT, CUSTOM_DOMAIN, MERCHANT, SYSTEM, Default, and Custom are refused with "illegal value of discriminator field \"type\"".
7. portone-php v0.11.0 `createSubscriptionInvoiceEmailTemplate` has no `fromEmail` parameter, so the Package cannot send it.

## Not observed

- Other `type` values of `fromEmail` and their fields.
- Whether `fromEmail` is also accepted or required on update.

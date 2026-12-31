# payment-service

Part of `ecommerce-microservices`. Laravel 13, own PostgreSQL database `payment_db`.
The full contract is in `../../docs/CONTRACTS.md`. This file summarises what this service does.

It takes payment for orders once their stock is reserved. Cash on delivery is authorised straight away.
Online payments (bKash, SSLCommerz, Stripe) wait for the shopper to pay on the gateway's page.
In development that page is the **sandbox**: `/store/pay/{provider_reference}` in the storefront, where no money changes hands.

## Data (payment_db)

| Table | What it holds |
| --- | --- |
| `payable_orders` | Projection of orders from `order.placed`: `order_number` (unique), `user_id`, `email`, `amount`, `currency`, `payment_method`, `status` `AWAITING_STOCK` → `PAYABLE` or `CANCELLED` |
| `payments` | One per order: `provider`, `provider_reference` (unique, e.g. `BKASH-7KQ2MXRSPSKU`, `COD-…`), `status` `PENDING`/`AUTHORIZED`/`CAPTURED`/`FAILED`/`CANCELLED`/`REFUNDED`, `amount`, `currency`, `reason`, `paid_at`, `expires_at`, `provider_payload` |
| `webhook_events` | Gateway callbacks already applied, unique on (`provider`, `event_key`). The key is the body's `event_id`, or a SHA-256 of the raw body |
| `outbox_messages`, `processed_messages` | Shared skeleton: transactional outbox and idempotent consumer |

## Public API (through the gateway)

| Method & path | Auth | Behaviour |
| --- | --- | --- |
| `POST /api/v1/orders/{orderNumber}/payment` | Bearer, owner | "Pay now" → `{redirect_url: "/store/pay/{ref}", gateway: "sandbox", payment: PaymentSummary}`. 404 unknown or someone else's order. 409 `"We are still reserving your items. Please try again in a moment."` while `AWAITING_STOCK`; 409 when paid on delivery, already paid, cancelled, failed or expired. 503 when the sandbox is turned off |
| `GET /api/v1/payments/sandbox/{reference}` | Bearer, owner | `{data: PaymentSummary}`; 404 for someone else's payment or a cash-on-delivery one |
| `POST /api/v1/payments/sandbox/{reference}` | Bearer, owner | `{outcome: approved\|declined}` → `{order_number, status, payment}`. Approved → `CAPTURED` + `payment.captured`. Declined → `FAILED` ("The payment was declined on the test payment page.") + `payment.failed`. 409 if the payment is not `PENDING` or its window has closed |
| `POST /api/v1/payments/webhooks/{provider}` | `X-Signature` = hex HMAC-SHA256 of the raw body with `PAYMENT_WEBHOOK_SECRET` (a `sha256=` prefix is accepted) | `{provider_reference, status: captured\|failed, reason?, event_id?}` → `{received: true}`. 401 bad or missing signature, 503 when no secret is set (fails closed), 404 unknown provider or reference, 422 invalid body. Repeats are acknowledged and ignored. A late failure never undoes a capture. Money arriving after a payment closed is logged for a manual refund |

```jsonc
// PaymentSummary
{ "id": 6, "order_number": "…", "provider": "bkash", "provider_reference": "BKASH-…", "status": "PENDING",
  "amount": 899, "currency": "BDT", "reason": null, "paid_at": null, "expires_at": "2026-12-30T10:30:00Z" }
```

Also: `GET /health/live`, `GET /health/ready`.

## Events

Consumed (queue `payment-service.events`):

| Event | Effect |
| --- | --- |
| `order.placed` | Creates the projection, `AWAITING_STOCK` |
| `inventory.reserved` | Projection → `PAYABLE`. `cod` → payment `AUTHORIZED` + `payment.authorized`. Online → payment `PENDING`, `expires_at = now + PAYMENT_TTL_MINUTES` + `payment.initiated`. Throws (retried) if the projection does not exist yet. Ignored if the order was already cancelled |
| `inventory.reservation_failed` | Projection → `CANCELLED`. No payment is created |
| `order.cancelled` | Projection → `CANCELLED`. A `PENDING` payment → `CANCELLED` (no event). An `AUTHORIZED` or `CAPTURED` one → `REFUNDED` + `payment.refunded` with the order's reason |

Published (through the outbox): `payment.initiated`, `payment.authorized`, `payment.captured`, `payment.failed`, `payment.refunded`.
Payload: `{order_number, user_id, email, payment_id, provider, provider_reference, status, amount, currency, reason, paid_at}`.

## Commands

| Command | When |
| --- | --- |
| `php artisan messaging:work` | Worker container: consumes events and relays the outbox |
| `php artisan schedule:work` | Scheduler container. Runs `payments:expire-pending` every minute |
| `php artisan payments:expire-pending` | Fails online payments still `PENDING` past `expires_at` (reason "Payment window expired") and publishes `payment.failed` |
| `php artisan messaging:replay-dlq` | Re-queues dead-lettered messages after a fix |

## Environment

Shared skeleton variables are in `.env.example`. Service-specific ones:

| Variable | Default | Meaning |
| --- | --- | --- |
| `PAYMENT_TTL_MINUTES` | `30` | How long an online payment may stay `PENDING` |
| `PAYMENT_SANDBOX_ENABLED` | `true` | Serve the sandbox payment page. Turn off where real gateways are used |
| `PAYMENT_WEBHOOK_SECRET` | empty | HMAC secret for gateway webhooks. Empty refuses every webhook |

## Tests

```bash
php artisan test
```

SQLite in memory. Covers every event handler (including out-of-order delivery and redelivery), Pay now, the sandbox page, ownership, webhooks (good, bad and missing signature, repeats, late failures) and expiry.

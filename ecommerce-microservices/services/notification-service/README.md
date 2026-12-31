# notification-service

Part of `ecommerce-microservices`. Laravel 13, own PostgreSQL database `notification_db`.
The full contract is in `../../docs/CONTRACTS.md`. This file summarises what this service does.

It listens to events, writes a short, friendly message for the person concerned, stores it and e-mails it.
Customers can read their messages in the storefront (`/store/notifications`).

## How a message is sent

1. An event arrives. The handler writes the message to `notifications` in the same transaction as the idempotency record.
2. After the transaction commits, the e-mail is sent with Laravel Mail (text body plus a simple HTML copy).
3. If sending fails, the message stays stored with `failed_at` and `error`. `notifications:retry-failed` tries again every 5 minutes, up to `NOTIFICATION_MAX_ATTEMPTS` attempts.

`notifications.source_event_id` is unique, so a redelivered event can never send a second e-mail.
Amounts are always written as `BDT 1,250.50`. Dates are shown in `NOTIFICATION_TIMEZONE`.

## Data (notification_db)

| Table | What it holds |
| --- | --- |
| `notifications` | `source_event_id` (unique), `user_id` (null for staff alerts), `email`, `type` (the event type), `subject`, `body` (plain text), `data` (the event data), `channel` (`email`), `attempts`, `sent_at`, `failed_at`, `error`, `read_at`, timestamps |
| `outbox_messages`, `processed_messages` | Shared skeleton: outbox (unused, this service publishes nothing) and idempotent consumer |

## Public API (through the gateway)

| Method & path | Auth | Response |
| --- | --- | --- |
| `GET /api/v1/notifications?page=&per_page=` | Bearer | `{data: [{id, type, subject, body, data, read_at, created_at}], unread_count, meta: {total, page, per_page, last_page}}`. Your own only, newest first. `per_page` defaults to 20, at most 50 |
| `POST /api/v1/notifications/{id}/read` | Bearer, owner | `{data: Notification}`. 404 for someone else's message or a staff alert |
| `POST /api/v1/notifications/read-all` | Bearer | `{unread_count: 0}` |

Also: `GET /health/live`, `GET /health/ready`.

## Events consumed (queue `notification-service.events`)

| Event | Message | To |
| --- | --- | --- |
| `user.registered` | Welcome | the new customer |
| `order.placed` | "We received your order", with items and totals | the customer |
| `order.confirmed` | "Your order is confirmed" | the customer |
| `order.cancelled` | `FAILED`: "We could not complete your order", the reason and what to do next. `CANCELLED`: cancellation confirmation and the refund promise | the customer |
| `order.status_changed` | Packed, on its way, delivered | the customer |
| `payment.captured` | Receipt: amount, method, reference, date | the customer |
| `payment.failed` | "Your payment did not go through" and how to try again | the customer |
| `payment.refunded` | Refund confirmation. Not sent for cash on delivery, as no money was taken | the customer |
| `inventory.low_stock` | Low-stock alert | `STAFF_ALERT_EMAIL` (`user_id` null). Skipped when unset |

Events published: none.

## Commands

| Command | When |
| --- | --- |
| `php artisan messaging:work` | Worker container: consumes events |
| `php artisan schedule:work` | Scheduler container. Runs `notifications:retry-failed` every 5 minutes |
| `php artisan notifications:retry-failed [--limit=200]` | Re-sends failed e-mails, and ones stored but never tried for 2 minutes or more |
| `php artisan messaging:replay-dlq` | Re-queues dead-lettered messages after a fix |

## Environment

Shared skeleton variables are in `.env.example`. Service-specific ones:

| Variable | Default | Meaning |
| --- | --- | --- |
| `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME` | `log` | Standard Laravel mail settings. Compose uses Mailpit: `smtp`, `mailpit`, `1025` |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | | Sender |
| `SHOP_NAME` | `haat.` | Used in greetings and sign-offs |
| `STOREFRONT_URL` | `http://localhost:9080` | Base for links in e-mails |
| `STAFF_ALERT_EMAIL` | empty | Receives low-stock alerts |
| `NOTIFICATION_TIMEZONE` | `Asia/Dhaka` | Time zone for dates in e-mails |
| `NOTIFICATION_MAX_ATTEMPTS` | `10` | Sending attempts before the retry command gives up |

## Tests

```bash
php artisan test
```

SQLite in memory, `Mail::fake()`. Covers every event's message and e-mail, redelivery, mail failure and retry, the schedule, and the API (ownership, paging, read and read-all).

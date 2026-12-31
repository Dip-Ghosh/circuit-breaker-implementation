# product-service

Part of `ecommerce-microservices`. Laravel 13, own PostgreSQL database `product_db`.
It owns the catalogue (categories, products, variants, flash-sale prices) and the stock.
The full contract is in `../../docs/CONTRACTS.md`.

## Data

| Table | What it holds |
| --- | --- |
| `categories` | departments (no parent) and their categories (`parent_id`) |
| `products` | name, slug (unique), brand, description, status (`draft`/`active`/`archived`), is_featured, metadata (`icon`, `unit`, `department`), thumbnail_url |
| `product_variants` | sku (unique), title, price, compare_at_price, flash_sale_price with `flash_sale_starts_at`/`flash_sale_ends_at`, attributes, is_active |
| `stock` | one pool per variant: `on_hand`, `reserved`, `version`. Available to sell = `on_hand - reserved` |
| `stock_reservations` | one row per order line: `order_number`, `product_variant_id`, `quantity`, `status` (`reserved`/`committed`/`released`), `expires_at` |
| `outbox_messages`, `processed_messages` | transactional outbox and idempotent-consumer ledger (shared skeleton) |

A flash sale is live when `flash_sale_price` is set, cheaper than `price`, and now is inside its window (an empty bound is open).

## Public API (through the gateway)

| Method & path | Auth | Notes |
| --- | --- | --- |
| `GET /api/v1/catalog/home` | none | `{featured, flash_deals, departments}`. Cached briefly |
| `GET /api/v1/catalog/categories` | none | department tree with product counts. Cached briefly |
| `GET /api/v1/catalog/products` | none | `q, category, brand, min_price, max_price, in_stock=1, deals=1, sort, page, per_page (≤60)` → `{engine: "postgres", data, total, meta, facets}` |
| `GET /api/v1/catalog/products/{slug}` | none | `{data: ProductDetail}` |
| `GET /api/v1/catalog/products/{slug}/related` | none | same category, up to 8 |
| `GET /api/v1/catalog/products/{slug}/similar` | none | same category, ranked by shared brand, then price distance, up to 8 |
| `GET /api/v1/inventory/variants/{id}` | none | `{data: {product_variant_id, available_stock, in_stock}}` |
| `GET /api/v1/admin/catalog/products?q=&page=` | Super Admin, Catalog Manager | paginated products with variants and stock |
| `POST /api/v1/admin/catalog/products` | Super Admin, Catalog Manager | product with `variants[]` (`sku, title, price, compare_at_price?, flash_sale_price?, flash_sale_starts_at?, flash_sale_ends_at?, attributes?, is_active?, initial_stock?`) → 201 |
| `PATCH /api/v1/admin/catalog/products/{id}` | Super Admin, Catalog Manager | any product field; `variants` replaces the list (same SKU keeps its id; a left-out variant is taken off sale) |
| `PUT /api/v1/admin/inventory/variants/{id}` | Super Admin, Order/Warehouse Manager | `{on_hand}` → `{data: {product_variant_id, sku, on_hand, reserved, available_stock, version}}` |

Search: on PostgreSQL every word of `q` must match the name, brand or a SKU with `ILIKE` (SQLite uses `LIKE`), as in the monolith.
Sorts: `relevance` (featured first, then name), `price_asc`/`price_desc` (on the price the shopper pays now), `newest`, `name`.
`deals=1` keeps products with a live flash sale. `in_stock=1` keeps products with stock to sell.

## Internal API

| Method & path | Notes |
| --- | --- |
| `GET /internal/variants?ids=52,53` | header `X-Internal-Token`. Unknown ids are left out. `is_active` is false when the variant or its product is off sale |

## Events

Consumed (queue `product-service.events`):

| Event | What happens |
| --- | --- |
| `order.placed` | Reserves every line, or none. Stock rows are locked in variant-id order (`SELECT … FOR UPDATE`) and each write checks `version`. Publishes `inventory.reserved` or `inventory.reservation_failed`. An order that already has reservation rows is skipped |
| `order.confirmed` | `reserved` lines are committed: `on_hand -= qty`, `reserved -= qty`. Throws (so it is retried) when the order has no reservation yet |
| `order.cancelled` | `reserved` → released (`reserved -= qty`); `committed` → restocked (`on_hand += qty`); `released` → nothing. If the order is not known yet, "released" markers are stored so a late `order.placed` holds nothing |

Published (through the outbox):

| Event | When |
| --- | --- |
| `inventory.reserved` | all lines held; `expires_at` = now + `RESERVATION_TTL_MINUTES` |
| `inventory.reservation_failed` | a line is short, unknown or off sale. `reason` example: "Miniket Rice (5 kg) has only 1 left." |
| `inventory.low_stock` | a variant's available stock falls from above `LOW_STOCK_THRESHOLD` to or below it |

## Environment

Beyond the shared skeleton variables in `.env.example`:

| Variable | Default | Meaning |
| --- | --- | --- |
| `RESERVATION_TTL_MINUTES` | 45 | how long an order's stock is held before it is released |
| `LOW_STOCK_THRESHOLD` | 10 | available stock at or below which `inventory.low_stock` is published |
| `CATALOG_CACHE_TTL_SECONDS` | 60 | cache time for the home page and category tree |

## Commands

```bash
php artisan migrate --force
php artisan db:seed --force             # the monolith's demo catalogue; skipped when products exist
php artisan messaging:work              # outbox relay + event consumer
php artisan schedule:work               # runs inventory:release-expired every minute
php artisan inventory:release-expired   # release holds past expires_at (also run by the scheduler)
php artisan test                        # SQLite in memory
```

## Seed data

`database/seeders/data/catalog.php` is the monolith's file, unchanged: 10 departments, 34 categories (44 rows in all), 110 products and 136 variants.
Ids, SKUs, prices and flash sales match the monolith (for example Miniket Rice is product 42, variant 52, `MEGH-42-1`).
Stock uses the monolith's fixed random seed. The four warehouse shares are added up into one pool per variant, so the totals match the monolith.

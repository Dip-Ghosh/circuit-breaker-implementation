# ecommerce-platform: notes for coding agents

Laravel 13 monolith in domain layers (PHP 8.3+) with a Vue 3 storefront. PostgreSQL for transactions and analytics, MongoDB for the product catalogue. Read `README.md` and `docs/ARCHITECTURE.md` first.

## Commands

Everything runs in Docker through the one `docker-compose.yml` and the Makefile (`make help`). No PHP or Node is needed on the host.

- Backend tests: `make test` (`php artisan test` in the dev container; in-memory SQLite stands in for the PostgreSQL databases, the catalogue uses a throwaway database on the `mongodb` container, which `make test` starts)
- Style: `make lint` (check) / `make fix`
- Static analysis: `make analyse` (Larastan level 5). Do not add new baseline entries; fix new errors
- Frontend: `make test-js`, `make assets` (Node 22 in a container)
- Everything CI runs: `make ci`
- Any artisan or Composer command: `make artisan c="route:list"`, `make composer c="require foo/bar"`

## Conventions

- Code is layered, then split by area (Catalog, Cart, Identity, Inventory, Order, Payment, Analytics, Notification):
  - `app/Models`: every Eloquent model, flat (no subfolders), including the MongoDB catalogue models.
  - `app/Domain/<Area>/{Enums,Services,Exceptions}`: enums and pure business rules.
  - `app/Application/<Area>/`: use cases (services that combine domain and infrastructure).
  - `app/Infrastructure/{Persistence,Search,Messaging,Redis,Resilience,Observability}`: technical adapters.
  - `app/Http/{Controllers/<Area>,Middleware,Support}` and `app/Console/Commands`: the interface.
- Dependencies point inwards: Http/Console → Application → Domain → Models. Infrastructure never uses Application or Http; Models and Domain may only use `Infrastructure\Persistence`. `tests/Unit/ArchitectureTest.php` enforces it.
- Docker: one `docker-compose.yml` for every environment. Differences between local and production go in `.env` (templates: `.env.example`, `.env.production.example`), never in a second compose file.
- API routes go in `routes/api.php` and are served under `/api/v1`. Give every new route group a token bucket preset from `config/rate_limiter.php`.
- Expected business errors: throw `App\Domain\Shared\Exceptions\ShopException` with an HTTP status. Never catch a bare `RuntimeException` in controllers: it also catches database errors.
- Never call `env()` outside `config/*.php`: config is cached in production, so `env()` returns null at runtime.
- Catalogue models extend `App\Models\CatalogModel` (MongoDB, `catalog` connection, integer ids from `CatalogSequence`). Variants are embedded in the product document: change them through `Product::$variants` and save the product. Use `CatalogDatabase` for aggregations and raw collection access. Do not use Eloquent `array`/`json` casts on MongoDB models: they store strings.
- Analytics models use the `analytics` connection. Migrations go in `database/migrations/catalog` (MongoDB collections and indexes) and `database/migrations/analytics`.
- Feature tests that touch the databases extend `Tests\Feature\Ecommerce\EcommerceTestCase`.
- Security-sensitive defaults fail closed in production (webhook secrets, demo seeding). Keep it that way.
- User-facing text: British English, inclusive and person-first language.

# Laravel app with a circuit breaker for the Express API

This Laravel app calls the Express API (`../express-api`) through a cache-backed
circuit breaker.

## Where the code is

| File | Purpose |
|---|---|
| `app/Services/CircuitBreaker/CircuitBreaker.php` | The breaker (closed, open, half-open) |
| `app/Services/CircuitBreaker/CircuitOpenException.php` | Thrown when open and no fallback is given |
| `app/Services/ExpressClient.php` | HTTP client for Express, wrapped by the breaker |
| `app/Http/Controllers/DemoController.php` | Demo endpoints |
| `config/services.php` (`express` key) | URL, timeouts and breaker settings |
| `tests/Feature/CircuitBreakerTest.php` | Tests for the breaker |

## Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate        # creates the cache table (CACHE_STORE=database)
php artisan serve          # http://localhost:8000
```

In production use `CACHE_STORE=redis` so all servers and workers share breaker state.

## Try it

1. Start Express: `cd ../express-api && npm install && npm start`
2. Start Laravel as above.
3. Open these URLs:

```
http://localhost:8000/demo/products         # works
http://localhost:8000/demo/circuit/status   # {"state":"closed", ...}
http://localhost:8000/demo/unstable         # refresh several times: failures pile up
http://localhost:8000/demo/circuit/status   # {"state":"open", ...}
http://localhost:8000/demo/products         # 503 fallback, instantly, Express not called
```

You can also stop Express, or call `http://localhost:3000/admin/down`, then refresh
`/demo/products` five times to trip the breaker. After 30 seconds the circuit is
half-open and one request is allowed through. If it succeeds, the circuit closes.
Use `/demo/circuit/reset` to close it manually.

## Settings (`.env`)

```
EXPRESS_API_URL=http://localhost:3000
EXPRESS_TIMEOUT=3
EXPRESS_CONNECT_TIMEOUT=2
EXPRESS_CB_FAILURE_THRESHOLD=5   # failures within the window that open the circuit
EXPRESS_CB_WINDOW_SECONDS=60
EXPRESS_CB_OPEN_SECONDS=30       # how long to fail fast before the trial request
```

## Tests

```bash
php artisan test
```

## Using it in your own code

```php
$express = app(\App\Services\ExpressClient::class);

$response = $express->get('/products', fallback: fn ($e) => collect());
```

Network errors, timeouts and 5xx responses count as failures. 4xx responses do not.

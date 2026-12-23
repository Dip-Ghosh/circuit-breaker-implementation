# Express API (circuit breaker demo)

Small Express app that the Laravel project calls.

## Run

```bash
npm install
npm start          # http://localhost:3000
```

## Endpoints

| Endpoint | Behaviour |
|---|---|
| `GET /health` | Always OK, for monitoring |
| `GET /products` | Normal JSON response |
| `GET /unstable` | Fails with HTTP 500 about 70% of the time |
| `GET /slow` | Responds after 5s (Laravel times out at 3s) |
| `GET /admin/down` | Makes every endpoint (except /health) return 503 |
| `GET /admin/up` | Brings the API back |

## Test

```bash
npm test           # node:test unit tests, no server needed
npm run lint       # syntax check
```

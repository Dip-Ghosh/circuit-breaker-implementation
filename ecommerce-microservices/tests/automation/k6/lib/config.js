// Settings shared by every k6 suite. Everything comes from the environment so the same
// scripts run on the host (https://localhost:9443) and inside the compose `k6` service
// (BASE_URL=https://edge-proxy, which also passes GATEWAY_BYPASS_TOKEN and SEED_DEFAULT_PASSWORD).

export const BASE_URL = (__ENV.BASE_URL || 'https://localhost:9443').replace(/\/+$/, '');

// Synthetic-traffic token (CONTRACTS §2.1). Empty means "not configured": suites that need
// it abort in setup() with an explanation instead of producing misleading results.
export const BYPASS_TOKEN = __ENV.GATEWAY_BYPASS_TOKEN || '';

export const SEED_PASSWORD = __ENV.SEED_DEFAULT_PASSWORD || 'Haat@2026!';
export const ADMIN_EMAIL = __ENV.ADMIN_EMAIL || 'admin@example.com';
export const ADMIN_PASSWORD = __ENV.ADMIN_PASSWORD || SEED_PASSWORD;

// The development edge uses a self-signed certificate. Only skip verification for local
// targets; a staging or production URL must present a valid certificate.
// K6_INSECURE_SKIP_TLS_VERIFY (set by docker compose) still overrides this.
export const INSECURE_TLS = /^https:\/\/(localhost|127\.0\.0\.1|edge-proxy)(:\d+)?$/.test(BASE_URL);

export function envInt(name, fallback) {
  const raw = __ENV[name];
  if (raw === undefined || raw === '') {
    return fallback;
  }
  const value = Number.parseInt(raw, 10);
  if (!Number.isFinite(value)) {
    throw new Error(`${name} must be an integer, got "${raw}"`);
  }
  return value;
}

// Compact trend columns for the end-of-test summary.
export const SUMMARY_TREND_STATS = ['avg', 'min', 'med', 'p(90)', 'p(95)', 'p(99)', 'max', 'count'];

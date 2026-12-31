import exec from 'k6/execution';
import { BASE_URL, BYPASS_TOKEN } from './config.js';

let requestCounter = 0;

// One correlation id per request, matching the gateway's accepted pattern
// ^[A-Za-z0-9._:-]{8,128}$, so a failing request can be found in the logs (Kibana: correlation_id).
export function correlationId(prefix) {
  requestCounter += 1;
  let vu = 0;
  let iteration = 0;
  try {
    vu = exec.vu.idInTest;
    iteration = exec.vu.iterationInScenario;
  } catch (_) {
    // setup() and teardown() run outside any VU.
  }
  const random = Math.floor(Math.random() * 0xffffffff).toString(36);
  return `${prefix}-${vu}-${iteration}-${requestCounter}-${random}`.slice(0, 128);
}

export function uuidv4() {
  return crypto.randomUUID();
}

export function url(path) {
  return `${BASE_URL}${path}`;
}

/**
 * Request headers in one place.
 * @param {{token?: string, bypass?: boolean, idempotencyKey?: string, prefix?: string, extra?: object}} opts
 */
export function headers(opts = {}) {
  const h = {
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'X-Correlation-ID': correlationId(opts.prefix || 'k6'),
  };
  if (opts.token) {
    h.Authorization = `Bearer ${opts.token}`;
  }
  if (opts.bypass && BYPASS_TOKEN) {
    h['X-Gateway-Bypass'] = BYPASS_TOKEN;
  }
  if (opts.idempotencyKey) {
    h['Idempotency-Key'] = opts.idempotencyKey;
  }
  return Object.assign(h, opts.extra || {});
}

// k6 canonicalises response header names (RateLimit-Limit arrives as Ratelimit-Limit),
// so look them up case-insensitively.
export function header(res, name) {
  if (!res || !res.headers) {
    return undefined;
  }
  const wanted = name.toLowerCase();
  for (const key of Object.keys(res.headers)) {
    if (key.toLowerCase() === wanted) {
      return res.headers[key];
    }
  }
  return undefined;
}

export function json(res) {
  if (!res || res.body === null || res.body === undefined || res.body === '') {
    return null;
  }
  try {
    return res.json();
  } catch (_) {
    return null;
  }
}

export function errorCode(res) {
  const body = json(res);
  return body && typeof body.code === 'string' ? body.code : null;
}

export function retryAfterSeconds(res, fallback, cap) {
  const raw = header(res, 'Retry-After');
  const parsed = raw === undefined ? NaN : Number.parseInt(raw, 10);
  const seconds = Number.isFinite(parsed) && parsed >= 0 ? parsed : fallback;
  return cap === undefined ? seconds : Math.min(seconds, cap);
}

// Short description of a response for logs: status, error code, correlation id and a body excerpt.
export function describe(res) {
  if (!res) {
    return 'no response';
  }
  const body = typeof res.body === 'string' ? res.body.slice(0, 300) : '';
  return `HTTP ${res.status} code=${errorCode(res) || '-'} correlation_id=${header(res, 'X-Correlation-ID') || '-'} ${res.error ? `error=${res.error} ` : ''}body=${body}`;
}

export function isoNow(offsetMs = 0) {
  return new Date(Date.now() + offsetMs).toISOString();
}

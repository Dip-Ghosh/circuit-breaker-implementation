'use strict';

const express = require('express');
const crypto = require('crypto');
const { EventEmitter } = require('events');
const {
  InMemoryTokenBucketStore,
  createTokenBucketLimiter,
} = require('./rateLimiter');

const app = express();
const PORT = process.env.PORT || 3000;
const BASE_URL = process.env.BASE_URL || `http://localhost:${PORT}`;
const MAX_URL_LENGTH = 2048;
const CODE_LENGTH = 7;

app.use(express.json({ limit: '16kb' }));

// Runtime switch so you can "kill" the API without stopping the process.
let forceDown = false;

app.use((req, res, next) => {
  if (forceDown && !req.path.startsWith('/admin') && req.path !== '/health') {
    return res.status(503).json({ error: 'Service forced down' });
  }
  next();
});

// ---------------------------------------------------------------------------
// 1. Base62 Encoding + Token-Range ID Allocator (with reversible scrambling)
// ---------------------------------------------------------------------------
const BASE62_ALPHABET = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
const BASE = BigInt(BASE62_ALPHABET.length); // 62
const MAX_SPACE = BASE ** BigInt(CODE_LENGTH); // 62^7 ≈ 3.52T

// Simple reversible modular affine permutation (production can use a 42-bit Feistel cipher)
const PRIME_MULT = 1580030173n;
const SCRAMBLE_OFFSET = 918273645123n;

function encodeBase62(num, minLength = CODE_LENGTH) {
  let value = num % MAX_SPACE;
  let result = '';
  do {
    result = BASE62_ALPHABET[Number(value % BASE)] + result;
    value /= BASE;
  } while (value > 0n);
  return result.padStart(minLength, '0');
}

class TokenRangeAllocator {
  constructor(blockSize = 100000n) {
    this.blockSize = blockSize;
    this.nextBlockStart = 1000000n;
    this.current = 0n;
    this.end = 0n;
  }

  /**
   * Simulates fetching a non-overlapping ID block from ZooKeeper / etcd / Redis INCRBY.
   * Only runs once per `blockSize` writes — zero network hops per generated URL.
   */
  _allocateNewBlock() {
    const start = this.nextBlockStart;
    this.nextBlockStart += this.blockSize;
    this.current = start;
    this.end = start + this.blockSize;
  }

  nextCode() {
    if (this.current >= this.end) {
      this._allocateNewBlock();
    }
    const rawId = this.current++;
    const scrambled = (rawId * PRIME_MULT + SCRAMBLE_OFFSET) % MAX_SPACE;
    return encodeBase62(scrambled, CODE_LENGTH);
  }
}

const idAllocator = new TokenRangeAllocator(100000n);

// ---------------------------------------------------------------------------
// 2. L1 In-Process LRU Cache (with TTL + Negative Caching)
// ---------------------------------------------------------------------------
const NOT_FOUND_SENTINEL = Symbol('NOT_FOUND');

class LRUCache {
  constructor(maxEntries = 10000) {
    this.maxEntries = maxEntries;
    this.store = new Map();
  }

  get(key) {
    const entry = this.store.get(key);
    if (!entry) return undefined;
    if (Date.now() > entry.expiresAt) {
      this.store.delete(key);
      return undefined;
    }
    // Refresh recency
    this.store.delete(key);
    this.store.set(key, entry);
    return entry.value;
  }

  set(key, value, ttlMs = 60_000) {
    if (this.store.has(key)) {
      this.store.delete(key);
    } else if (this.store.size >= this.maxEntries) {
      const oldestKey = this.store.keys().next().value;
      this.store.delete(oldestKey);
    }
    this.store.set(key, { value, expiresAt: Date.now() + ttlMs });
  }

  delete(key) {
    this.store.delete(key);
  }
}

const l1Cache = new LRUCache(10000);

// Single-flight map: prevents cache stampedes when a hot key expires concurrently
const inFlightLookups = new Map();

async function fetchUrlWithCoalescing(shortCode) {
  const cached = l1Cache.get(shortCode);
  if (cached === NOT_FOUND_SENTINEL) return null;
  if (cached !== undefined) return cached;

  if (inFlightLookups.has(shortCode)) {
    return inFlightLookups.get(shortCode);
  }

  const lookupPromise = (async () => {
    try {
      // Replace with DB read (PostgreSQL / DynamoDB / Cassandra) + Redis L2 check
      const record = urlStore.get(shortCode) || null;
      if (!record) {
        // Negative cache for 5 minutes to block random 404 floods
        l1Cache.set(shortCode, NOT_FOUND_SENTINEL, 5 * 60_000);
        return null;
      }
      // Cache valid record for 60 seconds (cap by link expiry if sooner)
      let ttlMs = 60_000;
      if (record.expiresAt) {
        const remaining = new Date(record.expiresAt).getTime() - Date.now();
        if (remaining <= 0) {
          l1Cache.delete(shortCode);
          return record; // Caller handles 410 Gone
        }
        ttlMs = Math.min(ttlMs, remaining);
      }
      l1Cache.set(shortCode, record, ttlMs);
      return record;
    } finally {
      inFlightLookups.delete(shortCode);
    }
  })();

  inFlightLookups.set(shortCode, lookupPromise);
  return lookupPromise;
}

// ---------------------------------------------------------------------------
// 3. In-Memory Storage Seam (Replace with PostgreSQL / DynamoDB in production)
// ---------------------------------------------------------------------------
const urlStore = new Map();

// ---------------------------------------------------------------------------
// 4. Async Fire-and-Forget Analytics Pipeline (Kafka/RabbitMQ -> ClickHouse seam)
// ---------------------------------------------------------------------------
const analyticsBus = new EventEmitter();
const analyticsStore = new Map(); // shortCode -> { totalClicks, referrers, recentEvents }

analyticsBus.on('click', (event) => {
  // Runs asynchronously off the redirect critical path
  setImmediate(() => {
    let stats = analyticsStore.get(event.shortCode);
    if (!stats) {
      stats = { totalClicks: 0, referrers: {}, recentEvents: [] };
      analyticsStore.set(event.shortCode, stats);
    }
    stats.totalClicks += 1;
    const ref = event.referrer || 'direct';
    stats.referrers[ref] = (stats.referrers[ref] || 0) + 1;
    stats.recentEvents.push({
      clickedAt: event.clickedAt,
      referrer: ref,
      ipHash: event.ipHash,
    });
    if (stats.recentEvents.length > 50) {
      stats.recentEvents.shift();
    }
  });
});

function hashIp(ip) {
  return crypto.createHash('sha256').update(String(ip)).digest('hex').slice(0, 12);
}

// ---------------------------------------------------------------------------
// 5. Token Bucket Rate Limiter Middleware (swap store for RedisTokenBucketStore in multi-node)
// ---------------------------------------------------------------------------
const rateLimitStore = new InMemoryTokenBucketStore();

const createUrlLimiter = createTokenBucketLimiter({
  bucket: 'url_create',
  capacity: 30,
  refillPerSecond: 0.5, // 30 requests/min sustained, burst up to 30
  store: rateLimitStore,
});

const redirectLimiter = createTokenBucketLimiter({
  bucket: 'url_redirect',
  capacity: 300,
  refillPerSecond: 5, // 300 requests/min sustained, burst up to 300
  store: rateLimitStore,
});

const demoRateLimiter = createTokenBucketLimiter({
  bucket: 'demo',
  capacity: 5,
  refillPerSecond: 0.5, // Refills 1 token every 2 seconds
  store: rateLimitStore,
});

// ---------------------------------------------------------------------------
// 6. Input Validation Helpers
// ---------------------------------------------------------------------------
const CUSTOM_ALIAS_REGEX = /^[a-zA-Z0-9_-]{3,32}$/;
const RESERVED_ALIASES = new Set([
  'api',
  'health',
  'admin',
  'docs',
  'demo',
  'products',
  'unstable',
  'slow',
]);

function validateLongUrl(rawUrl) {
  if (typeof rawUrl !== 'string' || rawUrl.trim().length === 0) {
    return { valid: false, error: 'long_url is required.' };
  }
  if (rawUrl.length > MAX_URL_LENGTH) {
    return { valid: false, error: `long_url must be <= ${MAX_URL_LENGTH} characters.` };
  }
  let parsed;
  try {
    parsed = new URL(rawUrl);
  } catch {
    return { valid: false, error: 'long_url is not a valid URL.' };
  }
  // Allowlist http/https only to block javascript:, data:, file: XSS/open-redirect payloads
  if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
    return { valid: false, error: 'Only http:// and https:// URLs are allowed.' };
  }
  return { valid: true, url: parsed.toString() };
}

// ---------------------------------------------------------------------------
// 7. Health & Circuit Breaker Demo Routes
// ---------------------------------------------------------------------------

// Always healthy (use for monitoring)
app.get('/health', (_req, res) => {
  res.json({
    status: 'ok',
    forceDown,
    time: new Date().toISOString(),
    cachedEntries: l1Cache.store.size,
    totalUrls: urlStore.size,
  });
});

// Normal endpoint
app.get('/products', (_req, res) => {
  res.json({
    data: [
      { id: 1, name: 'Keyboard', price: 49.99 },
      { id: 2, name: 'Mouse', price: 19.99 },
      { id: 3, name: 'Monitor', price: 189.0 },
    ],
  });
});

// Fails with HTTP 500 about 70% of the time
app.get('/unstable', (_req, res) => {
  if (Math.random() < 0.7) {
    return res.status(500).json({ error: 'Random failure' });
  }
  res.json({ data: 'lucky success' });
});

// Responds after 5 seconds, longer than Laravel's 3s timeout
app.get('/slow', (_req, res) => {
  setTimeout(() => res.json({ data: 'slow but done' }), 5000);
});

// Failure simulation controls
app.get('/admin/down', (_req, res) => {
  forceDown = true;
  res.json({ forceDown });
});

app.get('/admin/up', (_req, res) => {
  forceDown = false;
  res.json({ forceDown });
});

// Token bucket rate limiter demo endpoint (burst 5, refills 1 token every 2s)
app.get('/demo/rate-limit', demoRateLimiter, (_req, res) => {
  res.json({
    ok: true,
    message: 'Request allowed by token bucket rate limiter.',
    store: 'memory',
  });
});

// ---------------------------------------------------------------------------
// 8. URL Shortener Routes
// ---------------------------------------------------------------------------

// Create short URL
app.post('/api/v1/urls', createUrlLimiter, (req, res) => {
  const { long_url, custom_alias, expires_at } = req.body || {};

  const urlCheck = validateLongUrl(long_url);
  if (!urlCheck.valid) {
    return res.status(400).json({ error: urlCheck.error });
  }

  let expiresAtIso = null;
  if (expires_at !== undefined && expires_at !== null) {
    const parsedDate = new Date(expires_at);
    if (Number.isNaN(parsedDate.getTime()) || parsedDate.getTime() <= Date.now()) {
      return res.status(400).json({ error: 'expires_at must be a valid future ISO timestamp.' });
    }
    expiresAtIso = parsedDate.toISOString();
  }

  let shortCode;
  let isCustom = false;

  if (custom_alias !== undefined && custom_alias !== null) {
    if (!CUSTOM_ALIAS_REGEX.test(custom_alias) || RESERVED_ALIASES.has(custom_alias.toLowerCase())) {
      return res.status(400).json({
        error: 'custom_alias must be 3-32 chars (letters, numbers, _, -) and not reserved.',
      });
    }
    // Atomic check-and-insert equivalent to UNIQUE PK constraint in SQL / attribute_not_exists in DynamoDB
    if (urlStore.has(custom_alias)) {
      return res.status(409).json({ error: 'custom_alias is already taken.' });
    }
    shortCode = custom_alias;
    isCustom = true;
  } else {
    shortCode = idAllocator.nextCode();
  }

  const record = {
    shortCode,
    longUrl: urlCheck.url,
    isCustom,
    isBlocked: false,
    createdAt: new Date().toISOString(),
    expiresAt: expiresAtIso,
  };

  urlStore.set(shortCode, record);
  // Warm L1 cache immediately (also clears any prior negative-cache entry)
  l1Cache.set(shortCode, record, 60_000);

  return res.status(201).json({
    short_code: shortCode,
    short_url: `${BASE_URL}/${shortCode}`,
    long_url: record.longUrl,
    expires_at: record.expiresAt,
  });
});

// Get click analytics for a short URL
app.get('/api/v1/urls/:shortCode/analytics', (req, res) => {
  const { shortCode } = req.params;
  if (!urlStore.has(shortCode)) {
    return res.status(404).json({ error: 'Short URL not found.' });
  }
  const stats = analyticsStore.get(shortCode) || {
    totalClicks: 0,
    referrers: {},
    recentEvents: [],
  };
  return res.status(200).json({
    short_code: shortCode,
    total_clicks: stats.totalClicks,
    referrers: stats.referrers,
    recent_events: stats.recentEvents,
  });
});

// Delete short URL
app.delete('/api/v1/urls/:shortCode', (req, res) => {
  const { shortCode } = req.params;
  if (!urlStore.has(shortCode)) {
    return res.status(404).json({ error: 'Short URL not found.' });
  }
  urlStore.delete(shortCode);
  l1Cache.delete(shortCode);
  return res.status(204).send();
});

// Redirect (HTTP 302 so analytics capture every click) — keep LAST so it doesn't shadow other routes
app.get('/:shortCode', redirectLimiter, async (req, res) => {
  const { shortCode } = req.params;
  const record = await fetchUrlWithCoalescing(shortCode);

  if (!record) {
    return res.status(404).json({ error: 'Short URL not found.' });
  }

  if (record.isBlocked) {
    return res.status(403).json({ error: 'This link has been disabled.' });
  }

  // Lazy expiration check
  if (record.expiresAt && new Date(record.expiresAt).getTime() <= Date.now()) {
    urlStore.delete(shortCode);
    l1Cache.delete(shortCode);
    return res.status(410).json({ error: 'This short URL has expired.' });
  }

  // Async fire-and-forget analytics event (never blocks redirect response)
  analyticsBus.emit('click', {
    shortCode,
    clickedAt: new Date().toISOString(),
    referrer: req.get('referer') || 'direct',
    ipHash: hashIp(req.ip),
  });

  // HTTP 302 Found (temporary) prevents browser permanent caching so analytics stay accurate
  return res.redirect(302, record.longUrl);
});

// Only listen when run directly (`node src/server.js`), so tests can import the app.
if (require.main === module) {
  app.listen(PORT, () => {
    console.log(`Express API listening on ${BASE_URL}`);
  });
}

module.exports = { app };

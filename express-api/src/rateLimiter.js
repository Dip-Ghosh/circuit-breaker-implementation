'use strict';

/**
 * Distributed Token Bucket rate limiter for Express.js.
 *
 * - Uses Redis Lua script (atomic, shared clock via Redis TIME) when a Redis
 *   client is passed via RedisTokenBucketStore.
 * - Falls back to InMemoryTokenBucketStore with identical burst/refill math
 *   for single-node local development.
 */
const TOKEN_BUCKET_LUA = `
local key = KEYS[1]
local capacity = tonumber(ARGV[1])
local refill_rate = tonumber(ARGV[2])
local cost = tonumber(ARGV[3])

local time = redis.call('TIME')
local now = tonumber(time[1]) + (tonumber(time[2]) / 1000000)

local bucket = redis.call('HMGET', key, 'tokens', 'last_refill')
local tokens = tonumber(bucket[1])
local last_refill = tonumber(bucket[2])

if tokens == nil or last_refill == nil then
    tokens = capacity
    last_refill = now
else
    local elapsed = math.max(0, now - last_refill)
    tokens = math.min(capacity, tokens + (elapsed * refill_rate))
    last_refill = now
end

local allowed = 0
local retry_after_ms = 0

if tokens >= cost then
    allowed = 1
    tokens = tokens - cost
else
    local deficit = cost - tokens
    retry_after_ms = math.ceil((deficit / refill_rate) * 1000)
end

local reset_after_ms = math.ceil(((capacity - tokens) / refill_rate) * 1000)
local ttl = math.max(1, math.ceil((capacity / refill_rate) + 1))

redis.call('HSET', key, 'tokens', tostring(tokens), 'last_refill', tostring(last_refill))
redis.call('EXPIRE', key, ttl)

return { allowed, math.floor(tokens), retry_after_ms, reset_after_ms }
`;

class InMemoryTokenBucketStore {
  constructor() {
    this.buckets = new Map();
  }

  async consume(key, capacity, refillPerSecond, cost = 1) {
    const now = Date.now() / 1000;
    const entry = this.buckets.get(key);

    let tokens;
    let lastRefill;

    if (!entry || now > entry.expiresAt) {
      tokens = capacity;
      lastRefill = now;
    } else {
      const elapsed = Math.max(0, now - entry.lastRefill);
      tokens = Math.min(capacity, entry.tokens + elapsed * refillPerSecond);
      lastRefill = now;
    }

    let allowed = false;
    let retryAfterSeconds = 0;

    if (tokens >= cost) {
      allowed = true;
      tokens -= cost;
    } else {
      retryAfterSeconds = Math.ceil((cost - tokens) / refillPerSecond);
    }

    const resetAfterSeconds = Math.ceil((capacity - tokens) / refillPerSecond);
    const ttlSeconds = Math.max(1, Math.ceil(capacity / refillPerSecond + 1));

    this.buckets.set(key, {
      tokens,
      lastRefill,
      expiresAt: now + ttlSeconds,
    });

    return {
      allowed,
      limit: capacity,
      remaining: Math.floor(tokens),
      retryAfterSeconds,
      resetAfterSeconds,
    };
  }

  async reset(key) {
    this.buckets.delete(key);
  }
}

class RedisTokenBucketStore {
  /**
   * Compatible with node-redis v4 (`client.eval(script, { keys, arguments })`)
   * and ioredis (`client.eval(script, 1, key, capacity, refillRate, cost)`).
   */
  constructor(client, { keyPrefix = 'rate_limit:tb:' } = {}) {
    this.client = client;
    this.keyPrefix = keyPrefix;
  }

  async consume(key, capacity, refillPerSecond, cost = 1) {
    const prefixedKey = `${this.keyPrefix}${key}`;
    const args = [String(capacity), String(refillPerSecond), String(cost)];

    let raw;
    if (typeof this.client.isOpen === 'boolean') {
      // node-redis v4 style
      raw = await this.client.eval(TOKEN_BUCKET_LUA, {
        keys: [prefixedKey],
        arguments: args,
      });
    } else {
      // ioredis style
      raw = await this.client.eval(TOKEN_BUCKET_LUA, 1, prefixedKey, ...args);
    }

    return {
      allowed: Number(raw[0]) === 1,
      limit: capacity,
      remaining: Number(raw[1]),
      retryAfterSeconds: Math.ceil(Number(raw[2]) / 1000),
      resetAfterSeconds: Math.ceil(Number(raw[3]) / 1000),
    };
  }

  async reset(key) {
    await this.client.del(`${this.keyPrefix}${key}`);
  }
}

function createTokenBucketLimiter({
  bucket = 'default',
  capacity = 60,
  refillPerSecond = 1,
  cost = 1,
  store = new InMemoryTokenBucketStore(),
  keyGenerator = (req) => req.ip || 'unknown',
  failOpen = true,
} = {}) {
  return async (req, res, next) => {
    const key = `${bucket}:${keyGenerator(req)}`;

    let result;
    try {
      result = await store.consume(key, capacity, refillPerSecond, cost);
    } catch (err) {
      if (!failOpen) {
        return next(err);
      }
      console.warn(`[rate-limiter] Redis error on "${key}"; failing open:`, err.message);
      result = {
        allowed: true,
        limit: capacity,
        remaining: Math.max(0, capacity - cost),
        retryAfterSeconds: 0,
        resetAfterSeconds: 0,
      };
    }

    res.set('X-RateLimit-Limit', String(result.limit));
    res.set('X-RateLimit-Remaining', String(result.remaining));
    res.set('X-RateLimit-Reset', String(result.resetAfterSeconds));

    if (!result.allowed) {
      const retryAfter = Math.max(1, result.retryAfterSeconds);
      res.set('Retry-After', String(retryAfter));
      return res.status(429).json({
        error: 'Too many requests. Rate limit exceeded.',
        bucket,
        retry_after: retryAfter,
      });
    }

    return next();
  };
}

module.exports = {
  TOKEN_BUCKET_LUA,
  InMemoryTokenBucketStore,
  RedisTokenBucketStore,
  createTokenBucketLimiter,
};

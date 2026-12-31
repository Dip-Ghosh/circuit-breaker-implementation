import { z } from 'zod';

/**
 * Every setting comes from the environment (names as in docker-compose.yml), is validated once at start-up,
 * and nothing else reads process.env. A bad value stops the process with a list of every problem instead of
 * failing later on the first request that needs it.
 */

const TRUE_VALUES = new Set(['true', '1', 'yes', 'on']);
const FALSE_VALUES = new Set(['false', '0', 'no', 'off']);

/** Empty strings count as "not set", so `FOO=` in an env file falls back to the default. */
const optionalString = z
  .string()
  .optional()
  .transform((value) => (value === undefined || value.trim() === '' ? undefined : value.trim()));

const flag = (fallback: boolean) =>
  optionalString.refine((v) => v === undefined || TRUE_VALUES.has(v.toLowerCase()) || FALSE_VALUES.has(v.toLowerCase()), {
    message: 'must be true or false',
  }).transform((v) => (v === undefined ? fallback : TRUE_VALUES.has(v.toLowerCase())));

const integer = (fallback: number, min: number, max: number) =>
  optionalString
    .refine((v) => v === undefined || /^-?\d+$/.test(v), { message: 'must be a whole number' })
    .transform((v) => (v === undefined ? fallback : Number.parseInt(v, 10)))
    .pipe(z.number().int().min(min).max(max));

const required = (what: string) => optionalString.refine((v) => v !== undefined, { message: `is required (${what})` }).transform((v) => v as string);

const envSchema = z.object({
  NODE_ENV: optionalString.transform((v) => v ?? 'development').pipe(z.enum(['production', 'development', 'test'])),
  SERVICE_NAME: optionalString.transform((v) => v ?? 'auth-service'),
  PORT: integer(3001, 1, 65535),
  LOG_LEVEL: optionalString
    .transform((v) => v ?? 'info')
    .pipe(z.enum(['fatal', 'error', 'warn', 'info', 'debug', 'trace', 'silent'])),
  TRUST_PROXY: optionalString.transform((v) => v ?? 'loopback, linklocal, uniquelocal'),
  SHUTDOWN_TIMEOUT_MS: integer(8000, 1000, 120_000),

  DATABASE_URL: required('postgres://user:password@host:5432/auth_db'),
  DB_POOL_MAX: integer(20, 2, 200),
  RUN_MIGRATIONS: flag(true),
  REDIS_URL: required('redis://:password@host:6379/0'),
  RABBITMQ_URL: optionalString,

  JWT_PRIVATE_KEY_PATH: required('path to the RS256 private key PEM'),
  JWT_PUBLIC_KEY_PATH: optionalString,
  JWT_ISSUER: optionalString.transform((v) => v ?? 'auth-service'),
  JWT_AUDIENCE: optionalString.transform((v) => v ?? 'ecommerce'),
  JWT_ACCESS_TTL_SECONDS: integer(900, 60, 3600),
  JWT_CLOCK_SKEW_SECONDS: integer(5, 0, 60),
  AUTH_BLOCKLIST_FAIL_MODE: optionalString.transform((v) => v ?? 'open').pipe(z.enum(['open', 'closed'])),

  REFRESH_TTL_DAYS: integer(7, 1, 90),
  REFRESH_REUSE_GRACE_SECONDS: integer(10, 0, 60),
  REFRESH_GRACE_ENCRYPTION_KEY: required('64 hex characters, e.g. openssl rand -hex 32').refine(
    (v) => /^[0-9a-fA-F]{64}$/.test(v),
    { message: 'must be exactly 64 hex characters (32 bytes for AES-256-GCM)' },
  ),
  COOKIE_SECURE: flag(true),

  LOGIN_MAX_ATTEMPTS: integer(5, 1, 100),
  LOGIN_LOCKOUT_MINUTES: integer(15, 1, 24 * 60),
  LOGIN_IP_FAILURE_THRESHOLD: integer(20, 2, 100_000),
  LOGIN_IP_FAILURE_WINDOW_SECONDS: integer(600, 10, 86_400),
  LOGIN_IP_BAN_SECONDS: integer(1800, 10, 30 * 86_400),

  INTERNAL_SERVICE_TOKEN: required('shared secret for /internal/*').refine((v) => v.length >= 16, {
    message: 'must be at least 16 characters',
  }),

  OUTBOX_RELAY_ENABLED: flag(true),
  OUTBOX_POLL_INTERVAL_MS: integer(500, 50, 60_000),
  OUTBOX_BATCH_SIZE: integer(100, 1, 1000),
  OUTBOX_MAX_BACKOFF_MS: integer(30_000, 1000, 600_000),

  SEED_ON_BOOT: flag(false),
  SEED_CUSTOMERS: integer(1000, 0, 1_000_000),
  SEED_DEFAULT_PASSWORD: optionalString,
});

export type TrustProxy = boolean | number | string;

export interface AppConfig {
  nodeEnv: 'production' | 'development' | 'test';
  serviceName: string;
  port: number;
  logLevel: string;
  trustProxy: TrustProxy;
  shutdownTimeoutMs: number;
  db: { url: string; poolMax: number; runMigrations: boolean };
  redisUrl: string;
  rabbitmq: { url: string | undefined; exchange: string };
  jwt: {
    privateKeyPath: string;
    publicKeyPath: string | undefined;
    issuer: string;
    audience: string;
    accessTtlSeconds: number;
    clockSkewSeconds: number;
    blocklistFailMode: 'open' | 'closed';
  };
  refresh: {
    ttlDays: number;
    graceSeconds: number;
    graceKey: Buffer;
    cookieName: 'refresh_token';
    cookiePath: '/api/v1/auth';
    cookieSecure: boolean;
  };
  login: {
    maxAttempts: number;
    lockoutMinutes: number;
    ipFailureThreshold: number;
    ipFailureWindowSeconds: number;
    ipBanSeconds: number;
  };
  internalToken: string;
  outbox: { relayEnabled: boolean; pollIntervalMs: number; batchSize: number; maxBackoffMs: number };
  seed: { onBoot: boolean; customers: number; defaultPassword: string | undefined };
}

export class ConfigError extends Error {
  constructor(readonly problems: string[]) {
    super(`Invalid configuration:\n  - ${problems.join('\n  - ')}`);
    this.name = 'ConfigError';
  }
}

/**
 * Express "trust proxy": `true`/`false`, a hop count, or a comma-separated list of names/CIDRs
 * (`loopback, linklocal, uniquelocal`). It decides which X-Forwarded-For hops are believed, so req.ip is the
 * customer behind edge-proxy → api-gateway, not the gateway itself (which would make one IP ban block everyone).
 */
export function parseTrustProxy(value: string): TrustProxy {
  const v = value.trim();
  if (v === 'true' || v === 'false') return v === 'true';
  if (/^\d+$/.test(v)) return Number.parseInt(v, 10);
  return v
    .split(',')
    .map((part) => part.trim())
    .filter(Boolean)
    .join(', ');
}

export function loadConfig(env: NodeJS.ProcessEnv = process.env): AppConfig {
  const parsed = envSchema.safeParse(env);
  if (!parsed.success) {
    throw new ConfigError(parsed.error.issues.map((issue) => `${issue.path.join('.')} ${issue.message}`));
  }
  const e = parsed.data;
  if (e.OUTBOX_RELAY_ENABLED && e.RABBITMQ_URL === undefined) {
    throw new ConfigError(['RABBITMQ_URL is required while OUTBOX_RELAY_ENABLED is true']);
  }

  return {
    nodeEnv: e.NODE_ENV,
    serviceName: e.SERVICE_NAME,
    port: e.PORT,
    logLevel: e.LOG_LEVEL,
    trustProxy: parseTrustProxy(e.TRUST_PROXY),
    shutdownTimeoutMs: e.SHUTDOWN_TIMEOUT_MS,
    db: { url: e.DATABASE_URL, poolMax: e.DB_POOL_MAX, runMigrations: e.RUN_MIGRATIONS },
    redisUrl: e.REDIS_URL,
    rabbitmq: { url: e.RABBITMQ_URL, exchange: 'ecommerce.events' },
    jwt: {
      privateKeyPath: e.JWT_PRIVATE_KEY_PATH,
      publicKeyPath: e.JWT_PUBLIC_KEY_PATH,
      issuer: e.JWT_ISSUER,
      audience: e.JWT_AUDIENCE,
      accessTtlSeconds: e.JWT_ACCESS_TTL_SECONDS,
      clockSkewSeconds: e.JWT_CLOCK_SKEW_SECONDS,
      blocklistFailMode: e.AUTH_BLOCKLIST_FAIL_MODE,
    },
    refresh: {
      ttlDays: e.REFRESH_TTL_DAYS,
      graceSeconds: e.REFRESH_REUSE_GRACE_SECONDS,
      graceKey: Buffer.from(e.REFRESH_GRACE_ENCRYPTION_KEY, 'hex'),
      cookieName: 'refresh_token',
      cookiePath: '/api/v1/auth',
      cookieSecure: e.COOKIE_SECURE,
    },
    login: {
      maxAttempts: e.LOGIN_MAX_ATTEMPTS,
      lockoutMinutes: e.LOGIN_LOCKOUT_MINUTES,
      ipFailureThreshold: e.LOGIN_IP_FAILURE_THRESHOLD,
      ipFailureWindowSeconds: e.LOGIN_IP_FAILURE_WINDOW_SECONDS,
      ipBanSeconds: e.LOGIN_IP_BAN_SECONDS,
    },
    internalToken: e.INTERNAL_SERVICE_TOKEN,
    outbox: {
      relayEnabled: e.OUTBOX_RELAY_ENABLED,
      pollIntervalMs: e.OUTBOX_POLL_INTERVAL_MS,
      batchSize: e.OUTBOX_BATCH_SIZE,
      maxBackoffMs: e.OUTBOX_MAX_BACKOFF_MS,
    },
    seed: { onBoot: e.SEED_ON_BOOT, customers: e.SEED_CUSTOMERS, defaultPassword: e.SEED_DEFAULT_PASSWORD },
  };
}

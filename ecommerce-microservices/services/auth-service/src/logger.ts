import { pino, type Logger } from 'pino';
import { currentContext } from './context.js';

export type { Logger };

/** Secrets must never reach the logs, whatever object they are nested in. */
export const REDACT_PATHS = [
  'password',
  '*.password',
  'password_hash',
  '*.password_hash',
  'access_token',
  '*.access_token',
  'refresh_token',
  '*.refresh_token',
  'token',
  '*.token',
  'authorization',
  '*.authorization',
  'cookie',
  '*.cookie',
  'req.headers.authorization',
  'req.headers.cookie',
  'req.headers["x-internal-token"]',
  'res.headers["set-cookie"]',
];

export function createLogger(options: { level: string; service: string }): Logger {
  return pino({
    level: options.level,
    base: { service: options.service },
    timestamp: pino.stdTimeFunctions.isoTime,
    formatters: { level: (label) => ({ level: label }) },
    // Every line carries the correlation id of the request it belongs to (null for background work).
    mixin: () => ({ correlation_id: currentContext()?.correlationId ?? null }),
    redact: { paths: REDACT_PATHS, censor: '[redacted]' },
  });
}

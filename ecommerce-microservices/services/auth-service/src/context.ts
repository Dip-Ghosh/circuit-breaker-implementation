import { AsyncLocalStorage } from 'node:async_hooks';
import { randomUUID } from 'node:crypto';

/**
 * Per-request context carried across awaits, so the logger, the outbox and anything else deep in the call
 * stack can read the correlation id without threading it through every function signature.
 */
export interface RequestContext {
  correlationId: string;
}

const storage = new AsyncLocalStorage<RequestContext>();

export function runWithContext<T>(context: RequestContext, fn: () => T): T {
  return storage.run(context, fn);
}

export function currentContext(): RequestContext | undefined {
  return storage.getStore();
}

/** The request's correlation id, or a fresh one for work that did not start from a request (seeding, jobs). */
export function correlationIdOrNew(): string {
  return storage.getStore()?.correlationId ?? randomUUID();
}

export const CORRELATION_ID_PATTERN = /^[A-Za-z0-9._:-]{8,128}$/;

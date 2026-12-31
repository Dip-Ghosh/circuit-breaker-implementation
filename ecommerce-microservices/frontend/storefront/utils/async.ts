// Small async building blocks shared by the API client, the realtime client and the stores.

/**
 * Wraps an async function so that concurrent callers share one in-flight call. Used for the token
 * refresh: three requests that all get 401 at once must trigger exactly one POST /auth/refresh,
 * because every refresh rotates the token family.
 */
export function singleFlight<T>(fn: () => Promise<T>): () => Promise<T> {
  let inFlight: Promise<T> | null = null
  return () => {
    if (!inFlight) {
      inFlight = (async () => {
        try {
          return await fn()
        } finally {
          inFlight = null
        }
      })()
    }
    return inFlight
  }
}

/**
 * Runs tasks one after another. Cart mutations go through this so that two quick quantity
 * changes cannot be applied by the server in the opposite order to the one the customer made.
 */
export function createSerialQueue(): <T>(task: () => Promise<T>) => Promise<T> {
  let tail: Promise<unknown> = Promise.resolve()
  return <T>(task: () => Promise<T>): Promise<T> => {
    const run = tail.then(task, task)
    tail = run.catch(() => undefined)
    return run
  }
}

export interface BackoffOptions {
  baseMs: number
  maxMs: number
  random?: () => number
}

/** Exponential back-off with full jitter: a random delay in [0, min(max, base · 2^attempt)). */
export function backoffDelay(attempt: number, { baseMs, maxMs, random = Math.random }: BackoffOptions): number {
  const ceiling = Math.min(maxMs, baseMs * 2 ** Math.max(0, attempt))
  return Math.floor(random() * ceiling)
}

/** Retry-After as delta-seconds or an HTTP date, in milliseconds from now. Null when absent or invalid. */
export function parseRetryAfter(value: string | null | undefined, nowMs: number): number | null {
  if (!value) return null
  const trimmed = value.trim()
  if (/^\d+$/.test(trimmed)) return Number(trimmed) * 1000
  const at = Date.parse(trimmed)
  if (!Number.isFinite(at)) return null
  return Math.max(0, at - nowMs)
}

export class AbortedError extends Error {
  constructor() {
    super('Aborted')
    this.name = 'AbortError'
  }
}

/** setTimeout as a promise that rejects early when the signal aborts. */
export function sleep(ms: number, signal?: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    if (signal?.aborted) {
      reject(new AbortedError())
      return
    }
    const timer = setTimeout(() => {
      signal?.removeEventListener('abort', onAbort)
      resolve()
    }, Math.max(0, ms))
    const onAbort = () => {
      clearTimeout(timer)
      reject(new AbortedError())
    }
    signal?.addEventListener('abort', onAbort, { once: true })
  })
}

/** Uniform random delay in [min, max] for polling loops, so thousands of phones do not poll in step. */
export function jitteredInterval(minMs: number, maxMs: number, random: () => number = Math.random): number {
  return Math.round(minMs + random() * Math.max(0, maxMs - minMs))
}

/** JSON with object keys sorted, so equal payloads always produce equal strings. */
export function stableStringify(value: unknown): string {
  return JSON.stringify(value, (_key, v: unknown) => {
    if (v && typeof v === 'object' && !Array.isArray(v)) {
      return Object.keys(v as Record<string, unknown>)
        .sort()
        .reduce<Record<string, unknown>>((acc, k) => {
          acc[k] = (v as Record<string, unknown>)[k]
          return acc
        }, {})
    }
    return v
  })
}

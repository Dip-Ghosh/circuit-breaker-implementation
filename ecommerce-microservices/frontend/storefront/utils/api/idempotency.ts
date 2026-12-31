import { stableStringify } from '~/utils/async'
import { uuid } from '~/utils/ids'
import { ApiError } from './errors'

// One Idempotency-Key per *attempt* at an action (placing this order, paying for that order).
//
// The key is written to sessionStorage before the request leaves, so it survives a reload or a
// crashed tab. It is reused while the outcome is unknown (network error, timeout, 5xx, 409
// IDEMPOTENCY_IN_PROGRESS, 429) and forgotten only after a definitive answer: a 2xx, or a 4xx
// business error such as INSUFFICIENT_STOCK or PRICE_CHANGED. Forgetting it earlier is how double
// orders happen: the first request may have succeeded with its response lost on the way back.
//
// If the customer changes the details after an unanswered attempt, re-sending with the same key
// would be refused (422 IDEMPOTENCY_KEY_REUSED), and a new key could place a second order. So the
// earlier attempt is settled first by replaying it exactly (same key, same body); only if it
// definitely failed do we send the new details under a new key.

export interface KeyValueStorage {
  getItem(key: string): string | null
  setItem(key: string, value: string): void
  removeItem(key: string): void
}

export interface PendingAttempt<TBody> {
  key: string
  fingerprint: string
  body: TBody
  createdAt: number
}

export interface SubmitOutcome<TResult> {
  result: TResult
  /** True when the result belongs to an earlier, unanswered attempt with different details. */
  fromEarlierAttempt: boolean
}

export interface IdempotentActionOptions {
  newKey?: () => string
  now?: () => number
  /** Older pending attempts are dropped: the server forgets keys after a day. */
  maxAgeMs?: number
}

const PREFIX = 'haat:idem:'

export function isDefinitiveFailure(error: unknown): boolean {
  return error instanceof ApiError && error.isDefinitive
}

export class IdempotentAction<TBody, TResult> {
  private inFlight: Promise<SubmitOutcome<TResult>> | null = null
  private readonly newKey: () => string
  private readonly now: () => number
  private readonly maxAgeMs: number

  constructor(
    private readonly scope: string,
    private readonly storage: KeyValueStorage,
    private readonly send: (body: TBody, idempotencyKey: string) => Promise<TResult>,
    options: IdempotentActionOptions = {},
  ) {
    this.newKey = options.newKey ?? uuid
    this.now = options.now ?? (() => Date.now())
    this.maxAgeMs = options.maxAgeMs ?? 12 * 60 * 60 * 1000
  }

  get busy(): boolean {
    return this.inFlight !== null
  }

  /** The unanswered attempt, if any (its key will be reused). */
  pending(): PendingAttempt<TBody> | null {
    const raw = this.safeGet()
    if (!raw) return null
    try {
      const parsed = JSON.parse(raw) as PendingAttempt<TBody>
      if (typeof parsed.key !== 'string' || typeof parsed.fingerprint !== 'string') return null
      if (this.now() - parsed.createdAt > this.maxAgeMs) {
        this.forget()
        return null
      }
      return parsed
    } catch {
      this.forget()
      return null
    }
  }

  /** A second call while the first is running joins it: a double click sends one request. */
  submit(body: TBody): Promise<SubmitOutcome<TResult>> {
    if (!this.inFlight) {
      this.inFlight = this.run(body).finally(() => {
        this.inFlight = null
      })
    }
    return this.inFlight
  }

  forget(): void {
    try {
      this.storage.removeItem(PREFIX + this.scope)
    } catch {
      // Storage can be unavailable (private mode quotas); nothing to clean up then.
    }
  }

  private async run(body: TBody): Promise<SubmitOutcome<TResult>> {
    const fingerprint = stableStringify(body)
    const earlier = this.pending()

    if (earlier && earlier.fingerprint !== fingerprint) {
      try {
        return { result: await this.attempt(earlier), fromEarlierAttempt: true }
      } catch (error) {
        // Still no answer for the earlier attempt: sending new details now could place a second order.
        if (!isDefinitiveFailure(error)) throw error
      }
    }

    const current: PendingAttempt<TBody> =
      earlier && earlier.fingerprint === fingerprint
        ? earlier
        : { key: this.newKey(), fingerprint, body, createdAt: this.now() }
    this.save(current)
    return { result: await this.attempt(current), fromEarlierAttempt: false }
  }

  private async attempt(attempt: PendingAttempt<TBody>): Promise<TResult> {
    try {
      const result = await this.send(attempt.body, attempt.key)
      this.forget()
      return result
    } catch (error) {
      if (isDefinitiveFailure(error)) this.forget()
      throw error
    }
  }

  private save(attempt: PendingAttempt<TBody>): void {
    try {
      this.storage.setItem(PREFIX + this.scope, JSON.stringify(attempt))
    } catch {
      // Without storage the key still lives for this page view, which covers automatic retries.
    }
  }

  private safeGet(): string | null {
    try {
      return this.storage.getItem(PREFIX + this.scope)
    } catch {
      return null
    }
  }
}

/** sessionStorage when available (per tab, survives reloads), otherwise an in-memory stand-in. */
export function browserSessionStorage(): KeyValueStorage {
  try {
    if (typeof window !== 'undefined' && window.sessionStorage) {
      const probe = '__haat_probe__'
      window.sessionStorage.setItem(probe, '1')
      window.sessionStorage.removeItem(probe)
      return window.sessionStorage
    }
  } catch {
    // Storage disabled: fall through.
  }
  return memoryStorage()
}

export function memoryStorage(): KeyValueStorage {
  const map = new Map<string, string>()
  return {
    getItem: (k) => map.get(k) ?? null,
    setItem: (k, v) => void map.set(k, v),
    removeItem: (k) => void map.delete(k),
  }
}

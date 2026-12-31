import { backoffDelay, parseRetryAfter, sleep } from '~/utils/async'
import type { ServerClock } from '~/utils/clock'
import { newCorrelationId } from '~/utils/ids'
import { ApiError, errorFromResponse, transportError } from './errors'

// A small HTTP client over fetch, shared by the server (SSR) and the browser.
//
//  - one correlation id per customer action, reused by every retry of that action (CONTRACTS §2.1)
//  - retries only what is safe to repeat: GET/HEAD/PUT/DELETE, read-only POSTs (GraphQL queries),
//    and POSTs that carry an Idempotency-Key; exponential back-off with full jitter, honouring
//    Retry-After on 429, 503 and the "not yet" conflicts (IDEMPOTENCY_IN_PROGRESS, PAYMENT_NOT_READY)
//  - a 401 on a signed-in request triggers one shared token refresh, then the request is retried once
//  - every response's Date header feeds the server clock used by countdowns

export type HttpMethod = 'GET' | 'HEAD' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'
export type QueryValue = string | number | boolean | null | undefined | ReadonlyArray<string | number>

export interface RequestOptions {
  method?: HttpMethod
  query?: Record<string, QueryValue>
  body?: unknown
  headers?: Record<string, string>
  /** 'auto' sends the access token when there is one; 'none' never (sign-in, register, refresh). */
  auth?: 'auto' | 'none'
  idempotencyKey?: string
  /** Marks a POST without side effects (a GraphQL query) as safe to retry. */
  idempotent?: boolean
  /** Maximum retries after the first attempt, for retryable requests. */
  retries?: number
  timeoutMs?: number
  correlationId?: string
  signal?: AbortSignal
  keepalive?: boolean
}

export interface ApiResponse<T> {
  data: T
  status: number
  headers: Headers
  /** Idempotency-Replayed: the body is a stored replay of an earlier request with the same key. */
  replayed: boolean
  correlationId: string
}

export type SessionEndReason = 'signed_out' | 'revoked' | 'reused' | 'expired' | 'invalid'

export interface SessionBridge {
  getToken(): string | null
  /** True when the token expires within the next few seconds: refresh before sending. */
  isExpiring(): boolean
  /**
   * Single-flight refresh. Resolves the new token, or null when the session is over (it has then
   * already been ended). Rejects on transient failures (network), leaving the session as it was.
   */
  refresh(): Promise<string | null>
  end(reason: SessionEndReason): void
}

export interface ApiClientDeps {
  baseUrl: string
  fetch: typeof globalThis.fetch
  session?: SessionBridge
  /** Extra headers per request: on the server, the shopper's X-Forwarded-For and allow-listed cookies. */
  forwardHeaders?: (path: string) => Record<string, string>
  /** Correlation id to use when the caller gives none (on the server: the page request's id). */
  defaultCorrelationId?: () => string | undefined
  clock?: ServerClock
  random?: () => number
  now?: () => number
  wait?: (ms: number, signal?: AbortSignal) => Promise<void>
  retries?: number
  timeoutMs?: number
  baseDelayMs?: number
  maxDelayMs?: number
  /** Longest Retry-After worth waiting for inside a request; longer waits are reported to the caller. */
  maxRetryAfterMs?: number
  onError?: (error: ApiError, path: string, method: HttpMethod) => void
  /** Extra fetch options; the browser passes { credentials: 'include', cache: 'no-store' }. */
  requestInit?: Pick<RequestInit, 'credentials' | 'cache' | 'mode'>
}

export interface GraphqlResult<T> {
  data: T
  /** extensions.degraded: owners that did not answer in time (e.g. ["inventory"]). */
  degraded: string[]
}

interface RawResponse {
  status: number
  headers: Headers
  body: unknown
}

const IDEMPOTENT_METHODS = new Set<HttpMethod>(['GET', 'HEAD', 'PUT', 'DELETE'])

export class ApiClient {
  private readonly deps: Required<
    Pick<ApiClientDeps, 'random' | 'now' | 'wait' | 'retries' | 'timeoutMs' | 'baseDelayMs' | 'maxDelayMs' | 'maxRetryAfterMs'>
  > &
    ApiClientDeps

  constructor(deps: ApiClientDeps) {
    this.deps = {
      random: Math.random,
      now: () => Date.now(),
      wait: sleep,
      retries: 2,
      timeoutMs: 12_000,
      baseDelayMs: 300,
      maxDelayMs: 5_000,
      maxRetryAfterMs: 10_000,
      ...deps,
    }
  }

  get<T>(path: string, options: Omit<RequestOptions, 'method' | 'body'> = {}): Promise<T> {
    return this.request<T>(path, { ...options, method: 'GET' }).then((r) => r.data)
  }

  post<T>(path: string, body?: unknown, options: Omit<RequestOptions, 'method' | 'body'> = {}): Promise<T> {
    return this.request<T>(path, { ...options, method: 'POST', body }).then((r) => r.data)
  }

  patch<T>(path: string, body?: unknown, options: Omit<RequestOptions, 'method' | 'body'> = {}): Promise<T> {
    return this.request<T>(path, { ...options, method: 'PATCH', body }).then((r) => r.data)
  }

  delete<T>(path: string, options: Omit<RequestOptions, 'method' | 'body'> = {}): Promise<T> {
    return this.request<T>(path, { ...options, method: 'DELETE' }).then((r) => r.data)
  }

  /** POST /graphql. Partial data with errors is returned; errors without data throw. */
  async graphql<T>(
    query: string,
    variables: Record<string, unknown> = {},
    options: Omit<RequestOptions, 'method' | 'body' | 'idempotent'> = {},
  ): Promise<GraphqlResult<T>> {
    const operationName = /(?:query|mutation)\s+(\w+)/.exec(query)?.[1]
    const res = await this.request<{
      data?: T | null
      errors?: { message: string; extensions?: { code?: string } }[]
      extensions?: { degraded?: string[] }
    }>('/graphql', { ...options, method: 'POST', body: { query, variables, operationName }, idempotent: true })
    const payload = res.data ?? {}
    if (payload.data == null) {
      const first = payload.errors?.[0]
      throw new ApiError({
        kind: 'http',
        status: res.status,
        code: first?.extensions?.code ?? 'UNKNOWN',
        serverMessage: first?.message,
        correlationId: res.correlationId,
      })
    }
    return { data: payload.data, degraded: Array.isArray(payload.extensions?.degraded) ? payload.extensions.degraded : [] }
  }

  async request<T>(path: string, options: RequestOptions = {}): Promise<ApiResponse<T>> {
    const method = options.method ?? 'GET'
    const correlationId = options.correlationId ?? this.deps.defaultCorrelationId?.() ?? newCorrelationId()
    const retryable = IDEMPOTENT_METHODS.has(method) || options.idempotent === true || Boolean(options.idempotencyKey)
    const maxRetries = retryable ? (options.retries ?? this.deps.retries) : 0
    const session = options.auth === 'none' ? undefined : this.deps.session

    let retriesUsed = 0
    let refreshedForThisRequest = false

    for (;;) {
      const token = await this.tokenFor(session)
      let error: ApiError
      try {
        const raw = await this.send(path, method, options, token, correlationId)
        if (raw.status < 400) {
          return {
            data: raw.body as T,
            status: raw.status,
            headers: raw.headers,
            replayed: raw.headers.get('idempotency-replayed') === 'true',
            correlationId,
          }
        }
        error = errorFromResponse(
          raw.status,
          raw.body,
          correlationId,
          parseRetryAfter(raw.headers.get('retry-after'), this.deps.now()),
        )
      } catch (thrown) {
        if (!(thrown instanceof ApiError)) throw thrown
        error = thrown
      }

      if (error.kind === 'aborted') throw error

      if (error.status === 401 && token && session) {
        if (error.code === 'TOKEN_REVOKED') {
          // Logged out elsewhere, banned or sessions revoked: a refresh cannot help.
          session.end('revoked')
          this.report(error, path, method)
          throw error
        }
        if (!refreshedForThisRequest) {
          refreshedForThisRequest = true
          const current = session.getToken()
          // Another request may already have refreshed while this one was in flight.
          const fresh = current && current !== token ? current : await session.refresh()
          if (fresh) continue
        }
      }

      if (retriesUsed < maxRetries && error.isTransient) {
        const delay = this.retryDelay(error, retriesUsed)
        if (delay !== null) {
          retriesUsed += 1
          await this.deps.wait(delay, options.signal)
          continue
        }
      }

      this.report(error, path, method)
      throw error
    }
  }

  private async tokenFor(session: SessionBridge | undefined): Promise<string | null> {
    if (!session) return null
    if (session.getToken() && session.isExpiring()) {
      try {
        await session.refresh()
      } catch {
        // Transient refresh failure: try with the token we have; a 401 will be handled below.
      }
    }
    return session.getToken()
  }

  private retryDelay(error: ApiError, attempt: number): number | null {
    if (error.retryAfterMs !== null) {
      // A long Retry-After (rate limited for a minute) is better reported than waited out silently.
      if (error.retryAfterMs > this.deps.maxRetryAfterMs) return null
      return error.retryAfterMs + Math.floor(this.deps.random() * 250)
    }
    return backoffDelay(attempt, { baseMs: this.deps.baseDelayMs, maxMs: this.deps.maxDelayMs, random: this.deps.random })
  }

  private async send(
    path: string,
    method: HttpMethod,
    options: RequestOptions,
    token: string | null,
    correlationId: string,
  ): Promise<RawResponse> {
    const headers: Record<string, string> = {
      accept: 'application/json',
      ...this.deps.forwardHeaders?.(path),
      ...options.headers,
      'x-correlation-id': correlationId,
    }
    if (options.body !== undefined) headers['content-type'] = 'application/json'
    if (token) headers.authorization = `Bearer ${token}`
    if (options.idempotencyKey) headers['idempotency-key'] = options.idempotencyKey

    const controller = new AbortController()
    let timedOut = false
    const timer = setTimeout(() => {
      timedOut = true
      controller.abort()
    }, options.timeoutMs ?? this.deps.timeoutMs)
    const onCallerAbort = () => controller.abort()
    if (options.signal?.aborted) controller.abort()
    options.signal?.addEventListener('abort', onCallerAbort, { once: true })

    const sentAt = this.deps.now()
    try {
      const response = await this.deps.fetch(buildUrl(this.deps.baseUrl, path, options.query), {
        method,
        headers,
        body: options.body === undefined ? undefined : JSON.stringify(options.body),
        signal: controller.signal,
        keepalive: options.keepalive,
        ...this.deps.requestInit,
      })
      const receivedAt = this.deps.now()
      this.deps.clock?.observe({
        dateHeader: response.headers.get('date'),
        sentAt,
        receivedAt,
        ageSeconds: Number(response.headers.get('age') ?? 0) || 0,
      })
      const text = response.status === 204 || method === 'HEAD' ? '' : await response.text()
      return { status: response.status, headers: response.headers, body: parseBody(text, response.headers.get('content-type')) }
    } catch (thrown) {
      if (options.signal?.aborted) throw transportError('aborted', correlationId)
      if (timedOut) throw transportError('timeout', correlationId)
      if (thrown instanceof ApiError) throw thrown
      throw transportError('network', correlationId)
    } finally {
      clearTimeout(timer)
      options.signal?.removeEventListener('abort', onCallerAbort)
    }
  }

  private report(error: ApiError, path: string, method: HttpMethod): void {
    this.deps.onError?.(error, path, method)
  }
}

function parseBody(text: string, contentType: string | null): unknown {
  if (!text) return null
  if (contentType && !/json/i.test(contentType)) return null
  try {
    return JSON.parse(text) as unknown
  } catch {
    return null
  }
}

export function buildUrl(baseUrl: string, path: string, query?: Record<string, QueryValue>): string {
  const base = baseUrl.endsWith('/') ? baseUrl.slice(0, -1) : baseUrl
  let url = `${base}${path.startsWith('/') ? path : `/${path}`}`
  if (query) {
    const params = new URLSearchParams()
    for (const [key, value] of Object.entries(query)) {
      if (value === undefined || value === null || value === '') continue
      if (Array.isArray(value)) {
        if (value.length) params.set(key, value.join(','))
      } else {
        params.set(key, String(value))
      }
    }
    const qs = params.toString()
    if (qs) url += (url.includes('?') ? '&' : '?') + qs
  }
  return url
}

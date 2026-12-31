import type { ApiErrorBody } from '~/types/api'

// Error shape and codes: CONTRACTS §2.2. The storefront shows its own wording for most codes,
// written for customers in plain British English, and keeps the server's wording only where it
// carries specifics the customer needs ("Only 3 left in stock.").

export type ApiErrorKind = 'http' | 'network' | 'timeout' | 'aborted'

const MESSAGES: Record<string, string> = {
  VALIDATION_FAILED: 'Please check the highlighted details and try again.',
  UNAUTHENTICATED: 'Please sign in to continue.',
  TOKEN_REVOKED: 'You have been signed out. Please sign in again.',
  INVALID_CREDENTIALS: 'That e-mail address and password do not match our records. Please try again.',
  REFRESH_TOKEN_INVALID: 'Your session has ended. Please sign in again.',
  REFRESH_TOKEN_EXPIRED: 'Your session has expired. Please sign in again.',
  REFRESH_TOKEN_REUSED:
    'For your security we signed you out on all your devices, because your session was used from somewhere else. Please sign in again.',
  FORBIDDEN: 'Sorry, this is not available to your account.',
  ACCOUNT_SUSPENDED: 'This account is suspended. Please contact our customer care team for help.',
  IP_BLOCKED: 'We have paused requests from your network for a short while to keep the shop safe. Please try again later.',
  GEO_BLOCKED: 'Sorry, haat. is not available in your region yet.',
  NOT_FOUND: 'We could not find what you were looking for.',
  CONFLICT: 'This can no longer be changed.',
  INSUFFICIENT_STOCK: 'Some items do not have enough stock left.',
  SOLD_OUT: 'This deal has sold out.',
  SALE_NOT_ACTIVE: 'This deal is not live right now.',
  PURCHASE_LIMIT_EXCEEDED: 'You have already reserved the most this deal allows per customer.',
  RESERVATION_INVALID: 'Your hold on this deal has ended, so the item has gone back on sale.',
  PRICE_CHANGED: 'Some prices changed while you were checking out.',
  PAYMENT_NOT_READY: 'We are still setting your items aside. Your payment will be ready in a moment.',
  ALREADY_PAID: 'This order has already been paid. Thank you!',
  IDEMPOTENCY_KEY_REQUIRED: 'Something went wrong on our side. Please try again.',
  IDEMPOTENCY_KEY_REUSED: 'Your details changed while we were still working on your last attempt. Please try again.',
  IDEMPOTENCY_IN_PROGRESS: 'We are still working on your last request. Please wait a moment.',
  ACCOUNT_LOCKED: 'Too many unsuccessful sign-in attempts. Please wait 15 minutes and try again.',
  PAYLOAD_TOO_LARGE: 'That is too much to send in one go. Please try something smaller.',
  RATE_LIMITED: 'You are going a little fast for us. Please wait a moment and try again.',
  INVALID_SIGNATURE: 'Something went wrong on our side. Please try again.',
  SERVICE_UNAVAILABLE: 'This part of the shop is very busy right now. Please try again in a moment.',
  UPSTREAM_TIMEOUT: 'The shop took too long to answer. Please try again.',
  NETWORK: 'We could not reach haat. Please check your internet connection and try again.',
  TIMEOUT: 'This is taking longer than usual. Please check your connection and try again.',
  ABORTED: 'The request was cancelled.',
  UNKNOWN: 'Something went wrong. Please try again.',
}

// Codes whose server message is specific to this request and written for the customer.
const PREFER_SERVER_MESSAGE = new Set([
  'VALIDATION_FAILED',
  'INSUFFICIENT_STOCK',
  'PURCHASE_LIMIT_EXCEEDED',
  'CONFLICT',
  'RESERVATION_INVALID',
])

// Conflicts that mean "not yet", not "no": the same request may succeed when retried.
const TRANSIENT_CODES = new Set(['IDEMPOTENCY_IN_PROGRESS', 'PAYMENT_NOT_READY'])

const RETRYABLE_STATUS = new Set([408, 425, 429, 500, 502, 503, 504])

function looksCustomerFacing(message: string): boolean {
  // Never show stack traces, SQL or framework internals that leak through a misbehaving upstream.
  return message.length > 0 && message.length <= 240 && !/(exception|sqlstate|stack|trace|\\[A-Z]|undefined|null pointer)/i.test(message)
}

function codeForStatus(status: number): string {
  if (status === 401) return 'UNAUTHENTICATED'
  if (status === 403) return 'FORBIDDEN'
  if (status === 404) return 'NOT_FOUND'
  if (status === 409) return 'CONFLICT'
  if (status === 413) return 'PAYLOAD_TOO_LARGE'
  if (status === 422) return 'VALIDATION_FAILED'
  if (status === 429) return 'RATE_LIMITED'
  if (status === 504) return 'UPSTREAM_TIMEOUT'
  if (status >= 500) return 'SERVICE_UNAVAILABLE'
  return 'UNKNOWN'
}

function waitPhrase(ms: number): string {
  const seconds = Math.ceil(ms / 1000)
  if (seconds < 60) return `${seconds} second${seconds === 1 ? '' : 's'}`
  const minutes = Math.ceil(seconds / 60)
  return `${minutes} minute${minutes === 1 ? '' : 's'}`
}

export interface ApiErrorInit {
  kind: ApiErrorKind
  status: number
  code: string
  serverMessage?: string
  fieldErrors?: Record<string, string[]>
  details?: Record<string, unknown>
  correlationId?: string
  retryAfterMs?: number | null
}

export class ApiError extends Error {
  readonly kind: ApiErrorKind
  readonly status: number
  readonly code: string
  readonly serverMessage: string | undefined
  readonly fieldErrors: Record<string, string[]>
  readonly details: Record<string, unknown>
  readonly correlationId: string | undefined
  readonly retryAfterMs: number | null

  constructor(init: ApiErrorInit) {
    super(friendlyMessage(init))
    this.name = 'ApiError'
    this.kind = init.kind
    this.status = init.status
    this.code = init.code
    this.serverMessage = init.serverMessage
    this.fieldErrors = init.fieldErrors ?? {}
    this.details = init.details ?? {}
    this.correlationId = init.correlationId
    this.retryAfterMs = init.retryAfterMs ?? null
  }

  /** First message for a field, e.g. fieldError('shipping_address.phone'). */
  fieldError(field: string): string | undefined {
    return this.fieldErrors[field]?.[0]
  }

  /** Worth trying the same request again (network trouble, overload, "not yet" conflicts). */
  get isTransient(): boolean {
    if (this.kind === 'network' || this.kind === 'timeout') return true
    if (this.kind !== 'http') return false
    return RETRYABLE_STATUS.has(this.status) || TRANSIENT_CODES.has(this.code)
  }

  /**
   * The server gave a final business answer (a 4xx other than "not yet"), so the request certainly
   * was or was not carried out. Only then may an idempotency key be forgotten.
   */
  get isDefinitive(): boolean {
    return this.kind === 'http' && this.status >= 400 && this.status < 500 && !this.isTransient
  }
}

export function friendlyMessage(init: ApiErrorInit): string {
  const { code, serverMessage, fieldErrors, retryAfterMs } = init
  if (PREFER_SERVER_MESSAGE.has(code)) {
    const firstField = fieldErrors ? Object.values(fieldErrors)[0]?.[0] : undefined
    const specific = code === 'VALIDATION_FAILED' ? (firstField ?? serverMessage) : serverMessage
    if (specific && looksCustomerFacing(specific)) return specific
  }
  if (code === 'RATE_LIMITED' && retryAfterMs) {
    return `You are going a little fast for us. Please wait ${waitPhrase(retryAfterMs)} and try again.`
  }
  if (code === 'IP_BLOCKED' && retryAfterMs) {
    return `We have paused requests from your network to keep the shop safe. Please try again in ${waitPhrase(retryAfterMs)}.`
  }
  const mapped = MESSAGES[code]
  if (mapped) return mapped
  if (serverMessage && looksCustomerFacing(serverMessage)) return serverMessage
  return MESSAGES.UNKNOWN!
}

/** Builds an ApiError from an HTTP error response (any body, including HTML from a proxy). */
export function errorFromResponse(
  status: number,
  body: unknown,
  correlationId: string | undefined,
  retryAfterMs: number | null,
): ApiError {
  const parsed = (body && typeof body === 'object' ? body : {}) as ApiErrorBody
  const code = typeof parsed.code === 'string' && parsed.code ? parsed.code : codeForStatus(status)
  return new ApiError({
    kind: 'http',
    status,
    code,
    serverMessage: typeof parsed.message === 'string' ? parsed.message : undefined,
    fieldErrors: parsed.errors && typeof parsed.errors === 'object' ? parsed.errors : undefined,
    details: parsed.details && typeof parsed.details === 'object' ? parsed.details : undefined,
    correlationId: parsed.correlation_id ?? correlationId,
    retryAfterMs,
  })
}

export function transportError(kind: Exclude<ApiErrorKind, 'http'>, correlationId: string | undefined): ApiError {
  const code = kind === 'timeout' ? 'TIMEOUT' : kind === 'aborted' ? 'ABORTED' : 'NETWORK'
  return new ApiError({ kind, status: 0, code, correlationId })
}

/** A message for anything thrown, for toasts and inline errors. */
export function messageOf(error: unknown, fallback = MESSAGES.UNKNOWN!): string {
  if (error instanceof ApiError) return error.message
  return fallback
}

export function isApiError(error: unknown, code?: string): error is ApiError {
  return error instanceof ApiError && (code === undefined || error.code === code)
}

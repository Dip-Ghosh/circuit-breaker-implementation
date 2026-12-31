// Countdowns must follow the shop's clock, not the device's: phones in Bangladesh are often minutes
// out, and a flash deal that "ends in 00:00" while it is still live (or the reverse) loses trust.
//
// Every API response carries an HTTP Date header. It has one-second resolution and was produced at
// some moment between when we sent the request and when we received the answer. Each response
// therefore bounds the offset (server time minus device time) to an interval:
//
//   offset ∈ [Date − receivedAt, Date + 1000 − sentAt]
//
// Intersecting the intervals of successive responses narrows the estimate quickly, and the midpoint
// is used. If a new interval does not overlap the current one, the device clock was changed (or the
// server's was stepped): start again from the new sample.

export interface ClockObservation {
  dateHeader: string | null | undefined
  /** Device time (ms) when the request was sent. */
  sentAt: number
  /** Device time (ms) when the response headers arrived. */
  receivedAt: number
  /** Age header in seconds: a cached response says nothing about the server clock now. */
  ageSeconds?: number
}

const MAX_USEFUL_RTT_MS = 10_000

export class ServerClock {
  private lo = 0
  private hi = 0
  private samples = 0

  constructor(private readonly deviceNow: () => number = () => Date.now()) {}

  observe({ dateHeader, sentAt, receivedAt, ageSeconds = 0 }: ClockObservation): void {
    if (!dateHeader) return
    const serverMs = Date.parse(dateHeader)
    if (!Number.isFinite(serverMs)) return
    if (ageSeconds > 0) return
    if (receivedAt < sentAt || receivedAt - sentAt > MAX_USEFUL_RTT_MS) return

    const lo = serverMs - receivedAt
    const hi = serverMs + 1000 - sentAt
    if (this.samples === 0 || lo > this.hi || hi < this.lo) {
      this.lo = lo
      this.hi = hi
      this.samples = 1
      return
    }
    this.lo = Math.max(this.lo, lo)
    this.hi = Math.min(this.hi, hi)
    this.samples += 1
  }

  /** Estimated server time minus device time, in milliseconds (0 until the first response). */
  get offsetMs(): number {
    return this.samples === 0 ? 0 : Math.round((this.lo + this.hi) / 2)
  }

  /** Half-width of the uncertainty of the estimate, for diagnostics. */
  get uncertaintyMs(): number {
    return this.samples === 0 ? Number.POSITIVE_INFINITY : Math.round((this.hi - this.lo) / 2)
  }

  get synced(): boolean {
    return this.samples > 0
  }

  now(): number {
    return this.deviceNow() + this.offsetMs
  }

  reset(): void {
    this.samples = 0
    this.lo = 0
    this.hi = 0
  }
}

/** The storefront's one clock. On the server it simply follows the (NTP-synced) host clock. */
export const serverClock = new ServerClock()

export function serverNow(): number {
  return serverClock.now()
}

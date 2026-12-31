import { sleep } from 'k6';

// Synchronised start: setup() returns an instant a few seconds in the future and every VU
// sleeps until then, so the requests leave the load generator together instead of being
// spread over the VU start-up ramp.
export function startInstant(delayMs) {
  return Date.now() + delayMs;
}

export function sleepUntil(epochMs) {
  const wait = epochMs - Date.now();
  if (wait > 0) {
    sleep(wait / 1000);
  }
}

/**
 * Calls fn until it reports done or the timeout passes. fn returns {done: boolean, ...}.
 * The last result is returned either way so callers can report what they saw.
 */
export function pollUntil(fn, timeoutMs, intervalMs = 1000) {
  const deadline = Date.now() + timeoutMs;
  for (;;) {
    const result = fn();
    if (result.done || Date.now() >= deadline) {
      return result;
    }
    sleep(intervalMs / 1000);
  }
}

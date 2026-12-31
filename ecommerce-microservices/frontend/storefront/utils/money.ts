// Money arrives as integers in minor units (poisha for BDT, cents for USD). Formatting is done with
// integer arithmetic only, so ৳1,29,900.00 never turns into ৳1,29,899.99, and the output is identical
// on the server and in every browser (no dependence on the ICU data a runtime happens to ship).

const SYMBOLS: Record<string, string> = { BDT: '৳', USD: '$', EUR: '€', GBP: '£' }

// Bangladesh groups digits in the South Asian way: 1,29,900 (lakh) rather than 129,900.
const SOUTH_ASIAN_GROUPING = new Set(['BDT', 'INR', 'NPR', 'PKR', 'LKR'])

const MINUS = '\u2212'

export interface MoneyFormatOptions {
  /** Drop ".00" for whole amounts (compact cards and chips). Default false: always two decimals. */
  trimZeroMinor?: boolean
  /** Prefix positive amounts with a plus sign (price changes). */
  signed?: boolean
}

function toSafeMinor(amountMinor: number): number {
  if (!Number.isFinite(amountMinor)) return 0
  // A fractional value means an upstream bug; rounding keeps the page usable instead of throwing.
  return Number.isInteger(amountMinor) ? amountMinor : Math.round(amountMinor)
}

export function groupDigits(digits: string, southAsian: boolean): string {
  if (digits.length <= 3) return digits
  const lastThree = digits.slice(-3)
  const rest = digits.slice(0, -3)
  const size = southAsian ? 2 : 3
  const groups: string[] = []
  for (let end = rest.length; end > 0; end -= size) {
    groups.unshift(rest.slice(Math.max(0, end - size), end))
  }
  return `${groups.join(',')},${lastThree}`
}

/** ৳1,29,900.00 for 12_990_000 poisha; $1,299.00 for 129_900 cents. */
export function formatMoney(amountMinor: number, currency = 'BDT', options: MoneyFormatOptions = {}): string {
  const minor = toSafeMinor(amountMinor)
  const code = currency.toUpperCase()
  const negative = minor < 0
  const abs = Math.abs(minor)
  const major = Math.floor(abs / 100)
  const fraction = abs % 100
  const grouped = groupDigits(String(major), SOUTH_ASIAN_GROUPING.has(code))
  const decimals = options.trimZeroMinor && fraction === 0 ? '' : `.${String(fraction).padStart(2, '0')}`
  const symbol = SYMBOLS[code] ?? `${code} `
  const sign = negative ? MINUS : options.signed && minor > 0 ? '+' : ''
  return `${sign}${symbol}${grouped}${decimals}`
}

/** "390.00": a plain decimal string for machine-readable places (JSON-LD offers, data attributes). */
export function toMajorString(amountMinor: number): string {
  const minor = toSafeMinor(amountMinor)
  const abs = Math.abs(minor)
  const value = `${Math.floor(abs / 100)}.${String(abs % 100).padStart(2, '0')}`
  return minor < 0 ? `-${value}` : value
}

/**
 * Parses what a customer types into a price box ("1,250", "৳ 99.5") into minor units without ever
 * going through a float. Returns null for anything that is not a plain non-negative amount.
 */
export function parseMajorToMinor(input: string): number | null {
  const cleaned = input.replace(/[৳$,\s]/g, '')
  const match = /^(\d{1,12})(?:\.(\d{0,2}))?$/.exec(cleaned)
  if (!match) return null
  const whole = Number(match[1])
  const fraction = Number((match[2] ?? '').padEnd(2, '0') || '0')
  return whole * 100 + fraction
}

/** Whole-percentage saving, floored so we never overstate a discount. */
export function discountPercent(priceMinor: number, compareAtMinor: number | null | undefined): number {
  if (!compareAtMinor || compareAtMinor <= priceMinor || compareAtMinor <= 0) return 0
  return Math.floor(((compareAtMinor - priceMinor) * 100) / compareAtMinor)
}

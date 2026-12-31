// Shapes of the public API as written in docs/CONTRACTS.md §8 and contracts/graphql/schema.graphql.
// Money is always an integer in minor units (poisha for BDT) with an ISO 4217 currency code.

export type Role = 'admin' | 'ops_manager' | 'catalog_manager' | 'finance_analyst' | 'support_agent' | 'customer'

// ---------------------------------------------------------------------------- errors (§2.2)
export interface ApiErrorBody {
  message?: string
  code?: string
  errors?: Record<string, string[]>
  details?: Record<string, unknown>
  correlation_id?: string
}

export interface Paginated<T> {
  data: T[]
  meta: { page: number; per_page: number; total: number; last_page: number }
}

// ---------------------------------------------------------------------------- auth (§8.1)
export interface User {
  id: number
  name: string
  email: string
  phone: string | null
  roles: Role[]
  is_banned: boolean
  created_at: string
}

export interface AuthResponse {
  user: User
  access_token: string
  token_type: 'Bearer'
  expires_in: number
}

export interface Address {
  id: number
  label: string | null
  recipient_name: string
  phone: string
  line1: string
  line2: string | null
  area: string
  city: string
  postal_code: string | null
  country: string
  is_default: boolean
}

export type AddressInput = Omit<Address, 'id' | 'is_default' | 'label'> & { label?: string | null; is_default?: boolean }

export interface SessionInfo {
  family_id: string
  created_at: string
  last_used_at: string | null
  user_agent: string | null
  ip: string | null
  current: boolean
}

// ---------------------------------------------------------------------------- catalogue (§8.2)
export interface ProductSummary {
  id: string
  slug: string
  name: string
  brand: string | null
  category: { slug: string; name: string }
  image_url: string | null
  icon: string | null
  unit_label: string | null
  default_sku: string
  price: { currency: string; amount_minor: number; compare_at_minor: number | null; usd_minor: number | null }
  in_stock: boolean
  on_flash_sale: boolean
  rating: { average: number; count: number } | null
  badges: string[]
}

export interface FacetValue {
  value: string
  count: number
}

export interface SearchResponse {
  data: ProductSummary[]
  meta: Paginated<unknown>['meta']
  facets: {
    brands: FacetValue[]
    categories: { slug: string; name: string; count: number }[]
    price_ranges: { key: string; from_minor: number | null; to_minor: number | null; count: number }[]
    units: FacetValue[]
  }
  engine: 'elasticsearch' | 'mongodb'
  degraded: boolean
  did_you_mean: string | null
  took_ms: number
}

export interface Suggestion {
  text: string
  type: 'product' | 'brand' | 'category'
  slug: string | null
}

export interface CategoryTree {
  slug: string
  name: string
  path?: string[]
  icon?: string | null
  product_count?: number
  children?: CategoryTree[]
}

// ---------------------------------------------------------------------------- cart and orders (§8.3)
export interface CartFlashHold {
  sale_id: number
  reservation_id: string
  expires_at: string
}

export interface CartItem {
  sku: string
  product_id: string
  product_name: string
  product_slug: string
  variant_title: string | null
  image_url: string | null
  icon: string | null
  quantity: number
  unit_price_minor: number
  compare_at_minor: number | null
  line_subtotal_minor: number
  discount_minor: number
  tax_minor: number
  line_total_minor: number
  stock_verified: boolean
  available: number | null
  flash: CartFlashHold | null
}

export interface CartPricing {
  subtotal_minor: number
  discount_minor: number
  tax_minor: number
  shipping_minor: number
  total_minor: number
  coupon: { code: string; type: string; value: number } | null
  coupon_error: string | null
}

export interface Cart {
  id: number | null
  currency: string
  item_count: number
  free_shipping_threshold_minor: number
  items: CartItem[]
  pricing: CartPricing
  warnings: string[]
}

export type PaymentMethod = 'cod' | 'bkash' | 'sslcommerz' | 'stripe'

export type OrderStatus =
  | 'PENDING'
  | 'CONFIRMED'
  | 'PACKED'
  | 'SHIPPED'
  | 'OUT_FOR_DELIVERY'
  | 'DELIVERED'
  | 'CANCELLED'
  | 'FAILED'

export type PaymentStatus = 'PENDING' | 'AUTHORIZED' | 'CAPTURED' | 'FAILED' | 'REFUNDED'

export interface ShippingAddress {
  recipient_name: string
  phone: string
  line1: string
  line2: string | null
  area: string
  city: string
  postal_code: string | null
  country: string
}

export interface DeliverySlot {
  date: string
  window: string
}

export interface TimelineEntry {
  status: string
  at: string
  note: string | null
}

export interface OrderItem {
  sku: string
  product_name: string
  variant_title: string | null
  quantity: number
  unit_price_minor: number
  line_total_minor: number
  flash_sale_id: number | null
}

export interface Order {
  order_number: string
  user_id: number
  status: OrderStatus
  stock_status: 'RESERVED' | 'UNCONFIRMED' | string
  payment_status: PaymentStatus | null
  payment_method: PaymentMethod
  currency: string
  subtotal_minor: number
  discount_minor: number
  tax_minor: number
  shipping_minor: number
  total_minor: number
  refunded_minor: number
  coupon_code: string | null
  shipping_address: ShippingAddress
  delivery_slot: DeliverySlot | null
  notes: string | null
  cancel_reason: string | null
  items: OrderItem[]
  timeline: TimelineEntry[]
  created_at: string
  updated_at: string
}

export interface OrderTracking {
  order_number: string
  status: OrderStatus
  stock_status: string
  payment_status: PaymentStatus | null
  timeline: TimelineEntry[]
}

export interface CheckoutRequest {
  payment_method: PaymentMethod
  shipping_address: ShippingAddress
  delivery_slot?: DeliverySlot | null
  coupon_code?: string | null
  notes?: string | null
  expected_total_minor?: number
}

export interface CheckoutResponse {
  order: Order
  next_action: { type: 'pay'; payment_method: PaymentMethod }
}

// ---------------------------------------------------------------------------- inventory (§8.4)
export interface StockLevelRest {
  sku: string
  available: number
  in_stock: boolean
  low_stock: boolean
  updated_at?: string
}

export type FlashSaleStatusRest = 'SCHEDULED' | 'LIVE' | 'PAUSED' | 'SOLD_OUT' | 'ENDED'

export interface FlashSaleRest {
  id: number
  sku: string
  title: string
  status: FlashSaleStatusRest
  sale_price_minor: number
  regular_price_minor: number | null
  currency: string
  allocated: number
  remaining: number
  per_user_limit: number
  starts_at: string
  ends_at: string
}

export interface FlashSaleAdmin extends FlashSaleRest {
  held: number
  sold: number
  redis_remaining: number | null
  pg_remaining: number | null
  oversold: boolean
  consistent: boolean
}

export interface FlashReservation {
  id: string
  sale_id: number
  sku: string
  quantity: number
  unit_price_minor: number
  currency: string
  status: 'HELD' | 'RELEASED' | 'EXPIRED' | 'CONVERTED' | string
  expires_at: string
}

// ---------------------------------------------------------------------------- payments (§8.5)
export interface Payment {
  payment_ref: string
  order_number: string
  provider: PaymentMethod
  status: 'PENDING' | 'AUTHORIZED' | 'CAPTURED' | 'FAILED' | 'REFUNDED' | 'CANCELLED' | string
  amount_minor: number
  currency: string
  provider_reference: string | null
  paid_at: string | null
  expires_at: string | null
  refunded_minor: number
}

export interface PaymentIntentResponse {
  data: Payment
  next_action: { type: 'redirect'; url: string }
}

// ---------------------------------------------------------------------------- notifications (§8.6)
export interface NotificationItem {
  id: string
  type: string
  title: string
  body: string
  data: Record<string, unknown> | null
  read_at: string | null
  created_at: string
}

export interface NotificationPage {
  data: NotificationItem[]
  unread_count: number
  next_page_state: string | null
}

export type ActivityType =
  | 'page_view'
  | 'product_view'
  | 'search'
  | 'add_to_cart_click'
  | 'flash_sale_view'
  | 'flash_reserve_click'
  | 'checkout_started'

export interface ActivityEvent {
  type: ActivityType
  at: string
  path: string
  sku: string | null
  query: string | null
  sale_id: number | null
  props: Record<string, string | number | boolean | null>
}

// ---------------------------------------------------------------------------- realtime (§8.7, §10)
export interface RealtimeEnvelope<T = Record<string, unknown>> {
  event_id?: string
  cursor?: string | null
  type: string
  at?: string
  data: T
}

export interface FlashSnapshot {
  sale_id: number
  sku: string
  remaining: number
  allocated: number
  status: FlashSaleStatusRest
  updated_at: string
}

// ---------------------------------------------------------------------------- GraphQL aggregator
export interface GqlMoney {
  amountMinor: number
  currency: string
  formatted: string
}

export type GqlStockStatus = 'IN_STOCK' | 'LOW_STOCK' | 'OUT_OF_STOCK' | 'UNKNOWN'

export interface GqlStockLevel {
  sku: string
  available: number
  inStock: boolean
  lowStock: boolean
}

export interface GqlFlashSale {
  id: string
  sku: string
  title: string
  status: FlashSaleStatusRest
  salePrice: GqlMoney
  allocated: number
  remaining: number
  perUserLimit: number
  startsAt: string
  endsAt: string
  product?: GqlProductCard | null
}

export interface GqlVariant {
  sku: string
  title: string
  unit: string
  unitValue: number
  attributes: Record<string, unknown> | null
  price: GqlMoney
  compareAtPrice: GqlMoney | null
  effectivePrice: GqlMoney
  discountPercent: number | null
  isActive: boolean
  stock: GqlStockLevel | null
  stockStatus: GqlStockStatus
  flashSale: GqlFlashSale | null
}

export interface GqlCategoryRef {
  slug: string
  name: string
  path?: string[]
  icon?: string | null
}

export interface GqlProductCard {
  id: string
  slug: string
  name: string
  brand: string | null
  icon: string | null
  images: { url: string; alt: string }[]
  badges: string[]
  rating: { average: number; count: number } | null
  category: GqlCategoryRef
  priceFrom: GqlMoney
  inStock: boolean | null
  defaultVariant: {
    sku: string
    title: string
    price: GqlMoney
    compareAtPrice: GqlMoney | null
  }
  flashSale: { id: string; status: FlashSaleStatusRest } | null
}

export interface GqlProductDetail extends Omit<GqlProductCard, 'defaultVariant'> {
  description: string | null
  attributes: Record<string, unknown> | null
  breadcrumbs: GqlCategoryRef[]
  variants: GqlVariant[]
  defaultVariant: { sku: string }
  related: GqlProductCard[]
}

export interface GqlCategory {
  slug: string
  name: string
  path: string[]
  icon: string | null
  productCount: number
  children: GqlCategory[]
}

export interface GqlHomeFeed {
  flashSales: GqlFlashSale[]
  featured: GqlProductCard[]
  departments: { category: GqlCategory; products: GqlProductCard[] }[]
}

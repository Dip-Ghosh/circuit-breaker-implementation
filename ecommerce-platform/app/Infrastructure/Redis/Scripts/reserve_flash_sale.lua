-- Atomic Flash-Sale Stock Reservation Script (Redis Lua)
-- Guarantees zero overselling under tens of thousands of concurrent requests.
--
-- KEYS[1] = flash stock counter key       (e.g., "flash:stock:{variant_id}")
-- KEYS[2] = anti-hoarding hold key        (e.g., "stock:hold:{reservation_key}")
-- ARGV[1] = requested quantity            (positive integer)
-- ARGV[2] = hold TTL in seconds           (e.g., 900 = 15 minutes)
-- ARGV[3] = reservation metadata (JSON)
--
-- Return values:
--   { 1, remaining_stock }  -> success, stock atomically decremented and hold created
--   { 0, current_stock }    -> insufficient stock
--   { -1, 0 }               -> flash stock key not initialized
--   { -2, current_stock }   -> duplicate reservation_key (idempotent guard)

local existing_hold = redis.call('GET', KEYS[2])
if existing_hold then
    local current = tonumber(redis.call('GET', KEYS[1]) or '0')
    return { -2, current }
end

local stock_raw = redis.call('GET', KEYS[1])
if not stock_raw then
    return { -1, 0 }
end

local stock = tonumber(stock_raw)
local qty = tonumber(ARGV[1])
local ttl = tonumber(ARGV[2])

if qty <= 0 or stock < qty then
    return { 0, stock }
end

local remaining = redis.call('DECRBY', KEYS[1], qty)
redis.call('SETEX', KEYS[2], ttl, ARGV[3])

return { 1, remaining }

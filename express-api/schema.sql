-- Production SQL schema (PostgreSQL / MySQL)
-- Shard / partition on `short_code` using consistent hashing for single-hop redirects.

CREATE TABLE urls (
    short_code   VARCHAR(16) PRIMARY KEY,
    long_url     TEXT NOT NULL,
    user_id      BIGINT NULL,
    is_custom    BOOLEAN NOT NULL DEFAULT FALSE,
    is_blocked   BOOLEAN NOT NULL DEFAULT FALSE,
    created_at   TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    expires_at   TIMESTAMPTZ NULL
);

CREATE INDEX idx_urls_expires_at ON urls (expires_at) WHERE expires_at IS NOT NULL;
CREATE INDEX idx_urls_user_id ON urls (user_id) WHERE user_id IS NOT NULL;

-- Separate OLAP / ClickHouse schema for async click analytics (never update `urls` on read!)
-- CREATE TABLE click_events (
--     short_code  String,
--     clicked_at  DateTime64(3),
--     referrer    String,
--     user_agent  String,
--     ip_hash     String
-- ) ENGINE = MergeTree()
-- ORDER BY (short_code, clicked_at);

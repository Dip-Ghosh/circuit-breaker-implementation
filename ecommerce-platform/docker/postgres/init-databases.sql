-- Create the PostgreSQL databases of the modular monolith. Runs automatically
-- on the first start of the postgres container.
--   core_db       transactions: users, carts, stock, orders, payments
--   analytics_dw  star-schema data warehouse for reporting
-- The product catalogue lives in MongoDB (catalog_db), not here.

SELECT 'CREATE DATABASE core_db'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'core_db')\gexec

SELECT 'CREATE DATABASE analytics_dw'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'analytics_dw')\gexec

\c core_db
CREATE EXTENSION IF NOT EXISTS "uuid-ossp";
CREATE EXTENSION IF NOT EXISTS "pgcrypto";

\c analytics_dw
CREATE EXTENSION IF NOT EXISTS "uuid-ossp";

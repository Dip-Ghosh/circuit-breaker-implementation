-- Create isolated PostgreSQL 15 databases (with pgvector in catalog_db) for the Modular Monolith E-Commerce platform.
-- Runs automatically on first PostgreSQL container startup.

SELECT 'CREATE DATABASE core_db'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'core_db')\gexec

SELECT 'CREATE DATABASE catalog_db'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'catalog_db')\gexec

SELECT 'CREATE DATABASE analytics_dw'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'analytics_dw')\gexec

-- Extensions in core_db
\c core_db
CREATE EXTENSION IF NOT EXISTS "uuid-ossp";
CREATE EXTENSION IF NOT EXISTS "pgcrypto";

-- Extensions in catalog_db (includes pgvector for AI semantic search & Similar Products)
\c catalog_db
CREATE EXTENSION IF NOT EXISTS "uuid-ossp";
CREATE EXTENSION IF NOT EXISTS "pg_trgm";
CREATE EXTENSION IF NOT EXISTS "vector";

-- Extensions in analytics_dw
\c analytics_dw
CREATE EXTENSION IF NOT EXISTS "uuid-ossp";

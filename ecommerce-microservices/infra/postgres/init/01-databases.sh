#!/bin/sh
# Runs once, on the first start of an empty data volume.
# One role and one database per bounded context. Each role owns only its own database,
# and PUBLIC loses CONNECT, so no service can read another service's tables.
set -eu

create() { # create ROLE DATABASE PASSWORD
  psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname postgres \
       -v role="$1" -v db="$2" -v pw="$3" <<'SQL'
SELECT format('CREATE ROLE %I LOGIN PASSWORD %L', :'role', :'pw') \gexec
SELECT format('CREATE DATABASE %I OWNER %I', :'db', :'role') \gexec
SELECT format('REVOKE ALL ON DATABASE %I FROM PUBLIC', :'db') \gexec
SQL
  psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$2" \
       -c "REVOKE ALL ON SCHEMA public FROM PUBLIC" -c "ALTER SCHEMA public OWNER TO \"$1\""
}

create auth      auth_db      "$AUTH_DB_PASSWORD"
create inventory inventory_db "$INVENTORY_DB_PASSWORD"
create payment   payment_db   "$PAYMENT_DB_PASSWORD"
create airflow   airflow_db   "$AIRFLOW_DB_PASSWORD"
create analytics analytics_db "$ANALYTICS_DB_PASSWORD"

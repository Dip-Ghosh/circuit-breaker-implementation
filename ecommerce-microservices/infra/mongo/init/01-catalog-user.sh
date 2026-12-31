#!/bin/bash
# Runs once on an empty volume: the catalog-service account, limited to the catalog database.
set -euo pipefail
mongosh --quiet --host 127.0.0.1 --port 27017 \
  -u "$MONGO_INITDB_ROOT_USERNAME" -p "$MONGO_INITDB_ROOT_PASSWORD" --authenticationDatabase admin \
  catalog --eval "db.createUser({user: 'catalog', pwd: process.env.CATALOG_DB_PASSWORD, roles: [{role: 'readWrite', db: 'catalog'}]})"

#!/usr/bin/env sh
# Idempotent setup for local Elasticsearch + Kibana observability:
#   1. Applies the single-node index template for logs-laravel-* (0 replicas -> green health)
#   2. Ensures existing .ds-logs-laravel-* indices have 0 replicas
#   3. Creates Kibana data views for Laravel JSON logs (default) and ecommerce_products
#   4. Imports Kibana saved search + overview dashboard
set -eu

ES_URL="${ES_URL:-http://127.0.0.1:${FORWARD_ES_PORT:-9200}}"
KIBANA_URL="${KIBANA_URL:-http://127.0.0.1:${FORWARD_KIBANA_PORT:-5601}}"
SCRIPT_DIR="$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)"

echo "Applying Elasticsearch index template logs-laravel-local..."
curl -fsS -X PUT "${ES_URL}/_index_template/logs-laravel-local" \
  -H "Content-Type: application/json" \
  --data-binary "@${SCRIPT_DIR}/elasticsearch/logs-laravel-template.json" >/dev/null

echo "Ensuring existing logs-laravel-* backing indices use 0 replicas..."
for idx in $(curl -fsS "${ES_URL}/_cat/indices/.ds-logs-laravel-*?h=index" 2>/dev/null || true); do
  curl -fsS -X PUT "${ES_URL}/${idx}/_settings" \
    -H "Content-Type: application/json" \
    -d '{"index":{"number_of_replicas":0}}' >/dev/null
done

echo "Creating Kibana data views..."
curl -fsS -X POST "${KIBANA_URL}/api/data_views/data_view" \
  -H "kbn-xsrf: true" \
  -H "Content-Type: application/json" \
  -d '{
    "data_view": {
      "id": "logs-laravel",
      "title": "logs-laravel-*",
      "name": "Laravel JSON Logs",
      "timeFieldName": "@timestamp"
    },
    "override": true
  }' >/dev/null

curl -fsS -X POST "${KIBANA_URL}/api/data_views/data_view" \
  -H "kbn-xsrf: true" \
  -H "Content-Type: application/json" \
  -d '{
    "data_view": {
      "id": "ecommerce-products",
      "title": "ecommerce_products",
      "name": "Ecommerce Product Catalog",
      "timeFieldName": "updated_at"
    },
    "override": true
  }' >/dev/null

echo "Setting Laravel JSON Logs as default Kibana data view..."
curl -fsS -X POST "${KIBANA_URL}/api/data_views/default" \
  -H "kbn-xsrf: true" \
  -H "Content-Type: application/json" \
  -d '{"data_view_id": "logs-laravel", "force": true}' >/dev/null

echo "Importing Kibana saved searches and dashboard..."
curl -fsS -X POST "${KIBANA_URL}/api/saved_objects/_import?overwrite=true" \
  -H "kbn-xsrf: true" \
  --form "file=@${SCRIPT_DIR}/kibana/saved-objects.ndjson" >/dev/null

echo "Done."

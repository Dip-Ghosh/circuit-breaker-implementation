#!/usr/bin/env bash
# Self-signed TLS certificate for the edge proxy (localhost, 127.0.0.1, edge-proxy).
# Production terminates TLS with a real certificate (cert-manager / a managed load balancer).
set -euo pipefail
cd "$(dirname "$0")/../infra/certs"
if [[ -f tls.crt && -f tls.key && "${1:-}" != "--force" ]]; then
  echo "infra/certs/tls.crt exists (use --force to replace it)"; exit 0
fi
openssl req -x509 -newkey rsa:2048 -sha256 -days 825 -nodes \
  -keyout tls.key -out tls.crt -subj "/CN=localhost/O=haat. development" \
  -addext "subjectAltName=DNS:localhost,DNS:edge-proxy,IP:127.0.0.1" 2>/dev/null
chmod 644 tls.crt tls.key   # read by the nginx worker inside the container
echo "Wrote infra/certs/tls.crt and tls.key"

#!/usr/bin/env bash
# Creates the RS256 key pair auth-service signs access tokens with.
# Only auth-service mounts the private key; every other service gets the public key.
set -euo pipefail
cd "$(dirname "$0")/../infra/keys"
if [[ -f jwt-private.pem && "${1:-}" != "--force" ]]; then
  echo "infra/keys/jwt-private.pem exists (use --force to replace it)"; exit 0
fi
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out jwt-private.pem 2>/dev/null
openssl rsa -in jwt-private.pem -pubout -out jwt-public.pem 2>/dev/null
chmod 644 jwt-private.pem jwt-public.pem   # readable by the non-root container users
echo "Wrote infra/keys/jwt-private.pem and jwt-public.pem"

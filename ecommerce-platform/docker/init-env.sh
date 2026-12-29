#!/bin/sh
# Prepare .env for the Docker stacks without PHP on the host.
#
#   - copies .env.example to .env if .env does not exist
#   - fills APP_KEY and JWT_SECRET when they are empty
#
# Existing values are never overwritten. Safe to run any number of times.
set -eu

cd "$(dirname "$0")/.."

if [ ! -f .env ]; then
    cp .env.example .env
    echo "Created .env from .env.example"
fi

random() { head -c "$1" /dev/urandom | base64 | tr -d '\n'; }

# Replace "KEY=" (empty) with "KEY=value". Uses | as the sed delimiter, so the
# value must not contain it (base64 never does).
fill() {
    if grep -qE "^$1=[[:space:]]*$" .env; then
        sed -i.bak "s|^$1=.*|$1=$2|" .env && rm -f .env.bak
        echo "Generated $1"
    elif ! grep -qE "^$1=" .env; then
        printf '\n%s=%s\n' "$1" "$2" >> .env
        echo "Added $1"
    fi
}

fill APP_KEY "base64:$(random 32)"
fill JWT_SECRET "$(random 64 | tr -d '/+=' | cut -c1-64)"

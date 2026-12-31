#!/bin/sh
# Test-only runner for the existing loopback HTTP, TLS and SOCKS fixtures.
set -eu
cd "$(dirname "$0")"
PHP=${1:-${PHP_BINARY:-php}}
PYTHON=${PYTHON:-python3}

"$PHP" regression/cookie-scope.php
for script in regression/connection-pool.py regression/http11-framing.py \
    regression/proxy-negotiation.py regression/redirect-security.py regression/request-timeouts.py
do
    printf '\n--- %s ---\n' "$script"
    "$PYTHON" "$script" "$PHP"
done

#!/usr/bin/env bash
# Starts the Compose stack inside a codespace. Safe to run again.
set -euo pipefail

cd "$(dirname "$0")/.."

for name in APP_SECRET JWT_PASSPHRASE; do
    if [[ -z "${!name:-}" ]]; then
        echo "ERROR: add the $name Codespaces secret, then restart the codespace." >&2
        exit 1
    fi
done

: "${CODESPACE_NAME:?this script only runs inside GitHub Codespaces}"
port="${HTTP_PORT:-8090}"
origin="https://${CODESPACE_NAME}-${port}.${GITHUB_CODESPACES_PORT_FORWARDING_DOMAIN:-app.github.dev}"

export AUTH_COOKIE_SECURE=true
# Relative, so the browser stays on the forwarded host; server code uses API_SERVER_URL.
export NEXT_PUBLIC_API_URL=/v1
export CENTRIFUGO_ALLOWED_ORIGINS="$origin http://localhost:$port"

if [[ -n "${COPILOT_GITHUB_TOKEN:-}" && -n "${ASSISTANT_INTERNAL_SECRET:-}" ]]; then
    export COMPOSE_PROFILES=assistant ASSISTANT_ENABLED=1
fi

# The port forwarder may send a different Origin than Host, which the frontend rejects.
# Only the codespace's own two origins are rewritten; all others pass through unchanged.
printf '"%s" "http://$host";\n' "$origin" "http://localhost:$port" > docker/nginx/own-origins/codespaces.map

for _ in $(seq 60); do
    docker info > /dev/null 2>&1 && break
    sleep 2
done

compose() { docker compose -f docker/docker-compose.yml "$@"; }

# A leftover FORWARD DROP policy in the legacy tables blocks traffic on Compose (br-*) networks.
allow_forward() {
    sudo -n iptables-legacy -C FORWARD "$@" 2> /dev/null || sudo -n iptables-legacy -I FORWARD "$@"
}
if command -v iptables-legacy > /dev/null \
    && sudo -n iptables-legacy -S FORWARD 2> /dev/null | grep -qx -- '-P FORWARD DROP'; then
    allow_forward -i br+ -j ACCEPT
    allow_forward -o br+ -m conntrack --ctstate RELATED,ESTABLISHED -j ACCEPT
fi

compose build
compose up -d
compose restart nginx

compose exec -T -u root backend sh -ec '
    php bin/console lexik:jwt:generate-keypair --skip-if-exists
    chmod 755 config/jwt
    chgrp www-data config/jwt/private.pem
    chmod 640 config/jwt/private.pem
    chmod 644 config/jwt/public.pem
    mkdir -p var/cache var/log
    chown -R www-data:www-data var/cache var/log
'

echo "Hotel app: $origin"

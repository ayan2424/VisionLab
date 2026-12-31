#!/usr/bin/env bash
# Run on the release host only, after validating the selected release and taking a DB backup.
set -euo pipefail
cd "$(dirname "$0")/.."
: "${VISIONLAB_PUBLIC_URL:?Set the HTTPS portal URL}"
[[ "$VISIONLAB_PUBLIC_URL" == https://* ]] || exit 1
export VISIONLAB_IMAGE VISIONLAB_WEB_IMAGE
bash scripts/check-release.sh
compose=(docker compose -f docker-compose.prod.yml)
for tls in server.crt server.key; do test -s "docker/nginx/ssl/$tls"; done
"${compose[@]}" pull
"${compose[@]}" run --rm --no-deps visionlab-app php artisan --version
"${compose[@]}" run --rm visionlab-app php artisan migrate --force
"${compose[@]}" up -d --wait
for service in visionlab-app visionlab-queue visionlab-reverb visionlab-scheduler visionlab-nginx; do
    expected=$VISIONLAB_IMAGE
    if [[ "$service" == visionlab-nginx ]]; then expected=$VISIONLAB_WEB_IMAGE; fi
    test "$(docker inspect --format '{{.Config.Image}}' "$("${compose[@]}" ps -q "$service")")" = "$expected"
done
curl --retry 6 --retry-all-errors --max-time 10 --fail --silent --show-error "$VISIONLAB_PUBLIC_URL/healthz"
curl --max-time 10 --fail --silent --show-error "$VISIONLAB_PUBLIC_URL/build/manifest.json" |
    cmp - <("${compose[@]}" exec -T visionlab-app cat public/build/manifest.json)

#!/usr/bin/env bash
set -euo pipefail
for component in backend web; do
    reference=${VISIONLAB_IMAGE:?Supply the backend image digest}
    if [[ "$component" == web ]]; then reference=${VISIONLAB_WEB_IMAGE:?Supply the web image digest}; fi
    [[ "$reference" =~ ^ghcr\.io/ayan2424/visionlab/$component@sha256:[0-9a-f]{64}$ ]] || { echo "Invalid $component reference" >&2; exit 1; }
    docker buildx imagetools inspect "$reference" >/dev/null
done
docker compose -f docker-compose.prod.yml config --quiet

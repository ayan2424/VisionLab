#!/usr/bin/env bash
set -euo pipefail
: "${VISIONLAB_CONTAINER_IMAGE:?Set a tested, natively built workspace image}"
docker info >/dev/null
docker network inspect visionlab-workspace-net >/dev/null
docker image inspect "$VISIONLAB_CONTAINER_IMAGE" >/dev/null
docker image inspect alpine >/dev/null
docker volume inspect visionlab-extensions >/dev/null
echo 'Workspace Docker prerequisites available. Editor readiness requires a real session.'

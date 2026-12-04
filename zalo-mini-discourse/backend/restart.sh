#!/usr/bin/env bash
set -euo pipefail

cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."

docker compose --env-file env.docker config --quiet
docker compose --env-file env.docker up -d --build --wait --wait-timeout 120
docker compose --env-file env.docker ps

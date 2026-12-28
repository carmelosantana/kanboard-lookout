#!/bin/bash
# Starts the throwaway stack and seeds it, or takes it away: up.sh [down]
# HARNESS is the suite's checkout. HARBOR, FOREMAN, FOOTFALL, PORCH, PACKET and MCPSERVER default to the plugins in it.
set -euo pipefail
cd "$(dirname "$0")"
export LOOKOUT="$(cd ../.. && pwd)"
export HARNESS="${HARNESS:-$(dirname "$LOOKOUT")}"
export HARBOR="${HARBOR:-$HARNESS/Harbor}" FOREMAN="${FOREMAN:-$HARNESS/Foreman}" FOOTFALL="${FOOTFALL:-$HARNESS/Footfall}" PORCH="${PORCH:-$HARNESS/Porch}" PACKET="${PACKET:-$HARNESS/Packet}" MCPSERVER="${MCPSERVER:-$HARNESS/McpServer}"
docker compose -f stack.yml down -v --remove-orphans 2>/dev/null
[ "${1:-}" = down ] && exit
docker compose -f stack.yml up -d --quiet-pull 2>/dev/null
until [ "$(curl -s -o /dev/null -w '%{http_code}' http://localhost:18122/login)" = 200 ]; do sleep .5; done
docker exec -u nginx kb-e2e-lookout php85 /var/www/app/plugins/Lookout/Test/e2e/seed.php

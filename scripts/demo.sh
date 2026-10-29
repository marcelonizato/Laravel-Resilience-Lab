#!/usr/bin/env bash
# Print the local demo entry points. This script does not place an order.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

port="${APP_PORT:-8080}"
if [[ -f .env ]]; then
    env_port="$(grep -E '^APP_PORT=' .env | head -n 1 | cut -d= -f2- | tr -d '"' | tr -d "'")"
    if [[ -n "${env_port}" ]]; then
        port="${env_port}"
    fi
fi

echo "Resilient Orders demo"
echo "Application: http://127.0.0.1:${port}"
echo "Orders: http://127.0.0.1:${port}/orders"
echo "Failure lab (administrator only): http://127.0.0.1:${port}/lab"
echo "Observability (administrator only): http://127.0.0.1:${port}/observability"
echo "Demo user: demo@example.com / password"
echo "Horizon administrator: admin@example.com / password"
echo "These passwords are public demo credentials."
echo "Walkthrough: docs/demo-script.md"
echo "Start the stack with bash scripts/start.sh if the pages do not load."

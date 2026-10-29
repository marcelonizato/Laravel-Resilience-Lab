#!/usr/bin/env bash
# Start this project's Sail containers. Existing volumes are kept.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

if [[ ! -x vendor/bin/sail ]]; then
    echo "Sail is not installed. Run bash scripts/setup.sh first."
    exit 1
fi

# shellcheck source=scripts/refuse-foreign-compose-project.sh
source "${ROOT}/scripts/refuse-foreign-compose-project.sh"
refuse_foreign_compose_project "${ROOT}"

echo "Starting Laravel Resilience Lab. This does not delete data."
./vendor/bin/sail up -d --wait

app_port="$(grep -E '^APP_PORT=' .env | head -n 1 | cut -d= -f2- | tr -d '"' | tr -d "'")"
echo "Application URL: http://127.0.0.1:${app_port:-8080}"
echo "Demo user: demo@example.com / password"
echo "Horizon administrator: admin@example.com / password"

#!/usr/bin/env bash
# Delete this project's Docker volumes.
# Refuses to run unless CLEANUP_CONFIRM=delete-lab-data is set.
# Does not prune unrelated Docker data.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

if [[ "${CLEANUP_CONFIRM:-}" != "delete-lab-data" ]]; then
    echo "This deletes the PostgreSQL, Redis, and simulator volumes for Laravel Resilience Lab."
    echo "Orders, users, and the simulator ledger in those volumes will be removed."
    echo "Run it only when you intend to discard local data:"
    echo "  CLEANUP_CONFIRM=delete-lab-data bash scripts/cleanup.sh"
    exit 1
fi

if [[ ! -x vendor/bin/sail ]]; then
    echo "Sail is not installed. No volumes were removed."
    exit 1
fi

# shellcheck source=scripts/refuse-foreign-compose-project.sh
source "${ROOT}/scripts/refuse-foreign-compose-project.sh"
refuse_foreign_compose_project "${ROOT}"

echo "Removing Laravel Resilience Lab containers and volumes."
./vendor/bin/sail down -v --remove-orphans

echo "Project volumes removed. Other Docker projects were not pruned."
echo "Run bash scripts/setup.sh to create a new database and seed the demo users."

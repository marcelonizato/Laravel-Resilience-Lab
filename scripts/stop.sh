#!/usr/bin/env bash
# Stop this project's containers. Volumes are kept.
# This script does not stop unrelated Docker projects.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

if [[ ! -x vendor/bin/sail ]]; then
    echo "Sail is not installed. Nothing was stopped."
    exit 1
fi

# shellcheck source=scripts/refuse-foreign-compose-project.sh
source "${ROOT}/scripts/refuse-foreign-compose-project.sh"
refuse_foreign_compose_project "${ROOT}"

echo "Stopping Laravel Resilience Lab. Database and Redis volumes are kept."
./vendor/bin/sail down

echo "Stopped. Data volumes were not removed."

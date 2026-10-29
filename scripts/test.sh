#!/usr/bin/env bash
# Formatting, static analysis, frontend checks, and PHPUnit.
# Requires a running Sail environment from scripts/setup.sh or scripts/start.sh.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

if [[ ! -x vendor/bin/sail ]]; then
    echo "Sail is not installed. Run bash scripts/setup.sh first."
    exit 1
fi

echo "Checking PHP formatting."
./vendor/bin/sail composer exec pint -- --test

echo "Running static analysis."
./vendor/bin/sail composer exec phpstan -- analyse --memory-limit=1G --no-progress

echo "Checking Vue and TypeScript."
./vendor/bin/sail npm run types:check

echo "Building frontend assets."
./vendor/bin/sail npm run build

echo "Running the test suite."
./vendor/bin/sail artisan test --compact

echo "Checks finished."

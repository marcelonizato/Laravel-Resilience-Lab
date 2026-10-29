#!/usr/bin/env bash
# Repeatable local setup for Laravel Resilience Lab.
# The host needs Docker Engine, Docker Compose v2, and a shell.
# PHP, Composer, Node, PostgreSQL, and Redis are not required on the host.
# This script never deletes volumes or an existing .env file.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

COMPOSER_IMAGE="laravelsail/php84-composer@sha256:a2716e93e577c80bca7551126056446c1e06cb141af652ee6932537158108400"

echo "Laravel Resilience Lab setup"
echo "Existing database volumes and .env files are kept. This is not a reset."

if ! command -v docker >/dev/null 2>&1; then
    echo "Docker is required on the host."
    exit 1
fi

if ! docker compose version >/dev/null 2>&1; then
    echo "Docker Compose v2 is required. Install the docker compose plugin."
    exit 1
fi

if [[ ! -f .env ]]; then
    cp .env.example .env
    echo "Created .env from .env.example."
else
    echo "Existing .env preserved."
fi

run_composer_image() {
    docker run --rm \
        --user "$(id -u):$(id -g)" \
        -e COMPOSER_HOME=/tmp/composer \
        -v "${ROOT}:/var/www/html" \
        -w /var/www/html \
        "${COMPOSER_IMAGE}" \
        "$@"
}

if [[ ! -x vendor/bin/sail ]]; then
    echo "Installing PHP dependencies. Sail is not required to exist before this step."
    run_composer_image composer install --no-interaction --prefer-dist --no-scripts
    run_composer_image composer dump-autoload --no-interaction
fi

# shellcheck source=scripts/refuse-foreign-compose-project.sh
source "${ROOT}/scripts/refuse-foreign-compose-project.sh"
refuse_foreign_compose_project "${ROOT}"

echo "Starting the Sail environment. Host ports are published on the loopback interface."
./vendor/bin/sail up -d --build --wait

app_key="$(grep -E '^APP_KEY=' .env | head -n 1 | cut -d= -f2- | tr -d '"' | tr -d "'")"
if [[ -z "${app_key}" ]]; then
    echo "Generating an application key."
    ./vendor/bin/sail artisan key:generate --no-interaction --force
else
    echo "Existing application key preserved."
fi

echo "Applying pending migrations and idempotent seed data. No tables are dropped."
./vendor/bin/sail artisan migrate --no-interaction --force --seed

echo "Generating Wayfinder route modules."
./vendor/bin/sail artisan wayfinder:generate --with-form --no-interaction

if [[ -f package-lock.json ]]; then
    echo "Installing frontend dependencies from package-lock.json."
    ./vendor/bin/sail npm ci
else
    echo "package-lock.json was not found. Installing frontend dependencies and writing a lockfile."
    ./vendor/bin/sail npm install
fi

echo "Building frontend assets."
./vendor/bin/sail npm run build

app_port="$(grep -E '^APP_PORT=' .env | head -n 1 | cut -d= -f2- | tr -d '"' | tr -d "'")"
simulator_port="$(grep -E '^PROVIDER_SIMULATOR_PORT=' .env | head -n 1 | cut -d= -f2- | tr -d '"' | tr -d "'")"

echo "Setup finished."
echo "Application URL: http://127.0.0.1:${app_port:-8080}"
echo "Provider simulator: http://127.0.0.1:${simulator_port:-8090}"
echo "Demo user: demo@example.com / password"
echo "Horizon administrator: admin@example.com / password"
echo "These passwords and the simulator token are local demo credentials, not production secrets."

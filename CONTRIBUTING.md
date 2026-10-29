# Contributing

Resilient Orders is a teaching project. Changes should keep the failure behavior observable and the documentation in English.

## Setup

The host needs Docker Engine, Docker Compose v2, Git, and a shell. PHP, Composer, Node, PostgreSQL, and Redis are not required on the host.

```bash
bash scripts/setup.sh
```

The script keeps an existing `.env` and existing Docker volumes. It generates `APP_KEY` only when that value is empty.

Day-to-day commands:

```bash
bash scripts/start.sh
bash scripts/test.sh
bash scripts/stop.sh
```

`scripts/cleanup.sh` deletes this project's volumes. It asks for an explicit confirmation and is not part of normal shutdown.

## Checks

Run these before a pull request:

```bash
./vendor/bin/sail composer exec pint -- --test
./vendor/bin/sail composer exec phpstan -- analyse --memory-limit=1G --no-progress
./vendor/bin/sail npm run types:check
./vendor/bin/sail npm run build
./vendor/bin/sail artisan test --compact
```

`bash scripts/test.sh` runs the same sequence. GitHub Actions runs formatting, static analysis, the frontend build, and PHPUnit against PostgreSQL 18.6 and Redis 8.10.3. A separate job runs the live simulator timeout test. Do not delete a test because it is slow. The live test is allowed to skip only when the simulator host is unreachable, and the simulator job is what makes that host reachable.

## English-only project text

Write English for interface copy, validation, logs, Artisan help, fixtures, test names, and documentation. The Laravel locale and fallback locale stay `en`. The document language stays `en`.

Do not add a translated README or a language switcher for this release. Proper names such as Marcelo Nizato stay as written.

Use USD cents and UTC. Do not require a national identifier, postal-code format, or local payment scheme.

## Scope of a change

Prefer a small change that keeps one pattern's documented behavior true. Update `docs/patterns/`, `docs/scenarios/`, or `docs/decisions/` when the behavior they describe changes. Record commands you actually ran in `docs/implementation-status.md` when you close a phase. Do not mark a check as passed unless you ran it.

Do not add a `LICENSE` file unless the author chooses one. Do not commit `.env` or real secrets. The demo passwords and simulator token in `.env.example` are public local values.

## Pull requests

Explain which pattern or scenario changed and how you verified it. Screenshots belong in the pull request only when they were captured from a running app. Do not add a badge for a check that is not in `.github/workflows/`.

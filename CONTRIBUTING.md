# Contributing to SAPTO

Thank you for your interest in contributing. This document covers the workflow and conventions used in this project.

## Prerequisites

- Docker & Docker Compose
- Node.js (for frontend assets)
- Access to a Feeder/PDDikti mirror database for meaningful local testing

## Development Setup

```bash
git clone <repo-url>
cd sapto
cp .env.example .env
docker compose up -d --build
docker compose exec app php artisan migrate --seed --force
npm install && npm run dev
```

The app will be available at `http://localhost:8020`.

## Branch Conventions

| Branch | Purpose |
|---|---|
| `main` | Production — never commit directly |
| `dev-prod` / `DEV` | Shared development branch |
| `dev-<your-name>` | Your personal branch |
| `archive/*` | Inactive branches — do not use |

All changes must go through a **pull request** targeting `main`. Direct pushes to `main` are not allowed.

## Workflow

1. Branch off from `main` or `dev-prod` into your personal branch (`dev-<your-name>`).
2. Make your changes. Keep commits focused and descriptive.
3. Run the test suite before opening a PR:
   ```bash
   docker compose exec app php artisan test
   ```
4. Open a pull request to `main` with a clear description of what changed and why.
5. Request a review from at least one other contributor.

## Migration Guidelines

Schema changes must be backward-compatible (additive). Because the codebase is mounted directly into the container, a migration and the code that depends on it may be deployed at slightly different times. Write migrations so that the old code continues to work until the new code is live.

**Always migrate before deploying code that depends on the new schema**, not after.

## Code Style

- PHP: follow [PSR-12](https://www.php-fig.org/psr/psr-12/).
- Blade: keep logic out of templates; use view composers or dedicated view models.
- Frontend: Tailwind utility classes only. Run `npm run build` before committing to verify no missing classes.
- Avoid introducing new `container_name:` entries in `docker-compose.yml` — it breaks compose namespacing across multiple projects on the same host.

## Testing

Tests run on SQLite in-memory and must never touch the MySQL database. The isolation guards in `tests/TestCase.php` and `tests/Feature/DatabaseIsolationGuardTest.php` must not be removed or bypassed. See [README — Testing](README.md#testing) for background.

## Reporting Issues

Open an issue with:
- A clear title describing the problem
- Steps to reproduce
- Expected vs. actual behavior
- Relevant logs from `storage/logs/laravel.log` if applicable

For security vulnerabilities, see [SECURITY.md](SECURITY.md) instead.

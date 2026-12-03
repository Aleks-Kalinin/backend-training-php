# Backend Training (PHP / Laravel)

A PHP recreation of the file-conversion application. The requirements live in [`specs-php/`](specs-php/):
start with [`00-platform-stack`](specs-php/00-platform-stack/spec.md), then implement the numbered features in order.

## Stack

| Piece | Local development |
|---|---|
| PHP 8.5 + Composer | [Laravel Herd](https://herd.laravel.com) (native, on Windows) |
| Laravel 13 | this repository |
| PostgreSQL 18 | Docker (`compose.yaml`), exposed on host port **5433** |
| Redis 8 | Docker (`compose.yaml`), optional — the shared RBAC policy cache in deployed environments |
| Sessions, cache, queues | `database` drivers (PostgreSQL); Redis is not required locally |
| Mail | `log` driver — emails are written to `storage/logs/laravel.log` |

## First-time setup

```bash
composer install
cp .env.example .env          # Windows PowerShell: Copy-Item .env.example .env
php artisan key:generate
docker compose up -d          # start PostgreSQL (and Redis, if you want it)
php artisan migrate           # create the tables
php artisan db:seed           # baseline RBAC roles and permissions (spec 02)
```

Nothing can reach `/api/v1/admin/rbac/*` until some user holds the `rbac.admin` permission — policy
lives in the database, so a fresh install would otherwise be locked out of its own authorization
system. After seeding, give an account the `admin` role:

```bash
php artisan rbac:assign-role you@example.com admin
php artisan rbac:assign-role you@example.com admin --revoke   # and back again
```

## Everyday commands

```bash
docker compose up -d                  # start the database
php artisan serve                     # run the app at http://127.0.0.1:8000
php artisan test                      # run the test suite
php artisan route:list                # show all routes
php artisan migrate                   # apply new migrations
php artisan migrate:fresh             # drop everything and re-migrate (local only!)
php artisan tinker                    # interactive PHP shell with the app loaded
php artisan queue:work                # process queued jobs (needed once you queue mail)
php artisan make:<thing> --help       # generators: model, controller, request, policy, migration, test...
vendor/bin/pint                       # format code (Laravel's code style)
```

Instead of `php artisan serve` you can link the folder in Herd (`herd link backend-training`) and use
`http://backend-training.test`.

Try it: `curl http://127.0.0.1:8000/api/v1/ping` → `{"message":"pong","time":"..."}`.

## Where things go

```
app/Http/Controllers/Api/V1/   controllers for /api/v1 endpoints (see PingController)
app/Http/Requests/             Form Requests — validation (php artisan make:request)
app/Models/                    Eloquent models
app/Services/Rbac/             the access check, the policy cache and policy management (spec 02-rbac)
app/Policies/                  per-model authorization rules, on top of the RBAC permissions
app/Jobs/, app/Mail/           queued work and emails
bootstrap/app.php              routing, middleware and exception handling configuration
config/                        configuration, driven by .env
database/migrations/           schema changes
database/factories/, seeders/  test and demo data
routes/api.php                 API routes — automatically prefixed with /api/v1
routes/web.php                 browser routes (e.g. magic-link callbacks)
tests/Feature/                 HTTP-level tests (see tests/Feature/Api/V1/PingTest.php)
```

## Notes

* **Tests** use an in-memory SQLite database (see `phpunit.xml`), so they run without Docker. If you hit
  PostgreSQL-specific behaviour, point the tests at a separate PostgreSQL database instead.
* **`routes/api.php` is session-aware.** Cookie and `StartSession` middleware are prepended to the API
  group in `bootstrap/app.php`, because spec 02 requires an authenticated session on the RBAC management
  routes. CSRF (`PreventRequestForgery`, aliased as `csrf`) is attached per route group rather than
  globally, so the public registration endpoints of spec 01 keep their contract. Logging in itself arrives
  with `03-authentication`; until then `actingAs()` is how tests obtain an identity.
* **Authorization is database-driven** (`02-rbac`). Guard a route with `permission:<key>` or
  `permission:<key>,<action>`, or ask in code with `$user->can('users.read', ['read'])` — every permission
  row is automatically a Gate ability. The policy is cached in the shared cache store and invalidated by a
  version counter on every mutation, so changes take effect without a restart. Set `RBAC_CACHE_STORE=redis`
  in a multi-instance deployment; an unreadable policy denies rather than allows.
* **Windows limitations:** the `pcntl` extension does not exist on Windows, so `queue:work --timeout` cannot
  kill stuck jobs, and Imagick with SVG support is hard to install. This only matters for the conversion
  features (09, 10); by then consider running PHP in WSL2 or Docker.

## Suggested first exercises

1. Read the users migration and `App\Models\User`, then switch users to UUID primary keys (platform spec §5).
2. Make API errors (validation, 404, 401...) return one consistent JSON shape (`withExceptions` in `bootstrap/app.php`).
3. Implement [`01-registration`](specs-php/01-registration/spec.md): route → Form Request → controller → test.

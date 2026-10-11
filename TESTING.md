# Testing Belbur Aqua

## Prerequisites and safety

CI uses PHP 8.4 (including `bcmath`, `mbstring`, `pdo_pgsql` and `pgsql`), Node 24, PostgreSQL 17, and the exact locked Playwright version **1.58.2**. Use Composer 2 and `npm ci`; do not run `composer setup` or `composer dev` for tests. Setup does not require `.env.example`, generate a deployment key, run application seeders, or start Vite/queue workers.

**Only the dedicated `belbur_aqua_test` PostgreSQL database is allowed. It must contain no real/customer data.** PHP's `RefreshDatabase` tests can drop and rebuild its tables. Browser fixtures and browser form submissions also write to this database. Use a test-only PostgreSQL role/server, not production credentials. The database name is intentionally not configurable: existing PostgreSQL worker tests guard this exact name.

`phpunit.xml` now uses `tests/Browser/bootstrap.php` to reject a non-testing environment, a different database/driver, a nonempty or unspecified `DB_URL`, missing connection settings, and cached Laravel configuration **before Laravel boots**. PostgreSQL credentials in the XML are defaults, not forced overrides; existing exported `DB_HOST`, `DB_PORT`, `DB_USERNAME` and `DB_PASSWORD` take precedence, including for worker PHPUnit tests. The existing worker's explicit database guard remains unchanged.

The browser runner defaults to the same test database and `postgres` role, but honors exported connection credentials. It rejects unsafe overrides rather than silently switching databases. It does **not** derive a role from the current macOS/Linux username or import credentials from `.env`. The PHP setup additionally validates Laravel's effective connection before providers boot and checks `current_database()` before any migration, fixture mutation, or cleanup. Browser sessions live in the test database, use a dedicated cookie, and use an explicitly test-only application key; cache/mail are in-memory and queues synchronous.

Do not run PHPUnit/Pest and Playwright concurrently against this shared schema. Do not run two browser invocations concurrently: they also share the private fixture manifest and authentication state. CI runs them sequentially, and Playwright uses one worker with no automatic test retries. PostgreSQL lock/concurrency behavior is covered by the PHP integration tests; simultaneous browser retry requests are not a substitute for those tests.

## Choose a test database

For an isolated local PostgreSQL container (optional; Docker must already be installed):

```sh
docker run --name belbur-aqua-test-postgres \
  -e POSTGRES_DB=belbur_aqua_test \
  -e POSTGRES_USER=postgres \
  -e POSTGRES_PASSWORD=postgres \
  -p 127.0.0.1:55432:5432 \
  -d postgres:17
```

Wait until it is ready:

```sh
docker exec belbur-aqua-test-postgres pg_isready -U postgres -d belbur_aqua_test
```

In a dedicated test shell, use these settings **for that container**:

```sh
export APP_ENV=testing
export APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='
export APP_DEBUG=false
export DB_CONNECTION=pgsql
export DB_HOST=127.0.0.1
export DB_PORT=55432
export DB_DATABASE=belbur_aqua_test
export DB_USERNAME=postgres
export DB_PASSWORD=postgres
export DB_URL=''
export CACHE_STORE=array
export MAIL_MAILER=array
export QUEUE_CONNECTION=sync
export SESSION_DRIVER=array
export LOG_CHANNEL=stderr
```

For an existing local test database, keep your existing exported host, port, role and password instead of the container values. Set the safety variables (`APP_ENV=testing`, `DB_CONNECTION=pgsql`, `DB_DATABASE=belbur_aqua_test`, `DB_URL=''`) explicitly. Do not source a production `.env`. Use a role that owns the test schema and can run migrations; PostgreSQL workers also inspect their own connections in `pg_stat_activity`.

The public all-zero key and container password above are **test-only**, not secrets and never suitable for deployment. You do not need to create or overwrite the application's `.env`.

## Install and prepare

Run from the repository root, in the test shell above:

```sh
composer install --no-interaction --prefer-dist --no-progress --no-scripts
npm ci --no-audit --no-fund
npm exec -- playwright install chromium
php tests/Browser/setup.php migrate
```

On Linux, `npm exec -- playwright install --with-deps chromium` also installs Chromium's system dependencies (may require sudo). Dependency installation needs Composer/package distribution hosts and `registry.npmjs.org`; Chromium downloads use `cdn.playwright.dev` and may redirect to Google's storage or Playwright's Microsoft CDN. Network approvals may be needed in a sandbox.

`setup.php migrate` performs local Laravel package discovery and applies pending migrations, both after safety checks. No Composer development/update scripts are invoked. It does not create a database, run seeders, truncate data, or call `migrate:fresh`. Apply migrations before PHP tests: the existing-schema PostgreSQL worker tests need the tables before `RefreshDatabase` feature tests begin.

## Run PHP checks and tests

```sh
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=512M
vendor/bin/pest --configuration=phpunit.xml
```

For a focused run, append a path or `--filter` to the Pest command. Connection settings may also be passed as inline environment overrides; do not change the XML's portable defaults to match one developer's role. No PHP tests are discovered under `tests/Browser`: the XML's suites remain `tests/Unit` and `tests/Feature`.

## Run real browser tests (after PHP tests finish)

```sh
npm run build
npm run test:browser
```

The existing Vite font plugin downloads Instrument Sans during builds, so builds need Bunny font CSS/font hosts (`fonts.bunny.net` and any redirected download host). This is an existing build requirement, not a browser-test dependency. Browser tests use the resulting manifest/assets, never a Vite development server.

Playwright owns `php artisan serve` on **127.0.0.1:8765**, waits up to 60 seconds for the session-free `/up` health route, and shuts it down when the bounded run ends (five-minute global timeout). `BROWSER_PORT` can select another unprivileged local port. Existing servers are never reused, and a stale `public/hot` or missing build manifest causes startup to fail instead of using another developer's assets. No remote/production base URL is supported. Stop your dev server before testing. If configuration is cached, clear it only in a safe development checkout; if `public/hot` is stale, stop Vite and remove that file yourself.

After the managed server's preflight, global setup invokes **one** `php tests/Browser/setup.php fixtures` process to commit all fixtures in one transaction and capture a JSON manifest. It creates a unique `BROWSER-…` admin, verified email, customers, connection states, opening/credit balances, and a service fee; it does not update existing accounts. An authentication project signs in through the real login form and passes the resulting storage state to the Chromium project. No authentication bypass route is added.

The private version-2 manifest records the admin ID, **every** seeded customer/connection/fee/adjustment ID and expected identifying attributes (including all directory filler rows), the exact payment reference, and captured browser session cookies. Each invocation gets a unique marker; searches/assertions are scoped to it. Never manually invoke `fixtures` expecting public output: its JSON contains the generated test password.

Global teardown invokes the guarded `setup.php cleanup` command with that manifest on stdin and the current invocation's run marker. It validates the manifest and its FK ownership graph before bootstrapping Laravel, checks the effective test database again, locks/verifies every seeded row and the admin's identity/password, then deletes in one transaction: the owned fee's payments recorded by this admin with the exact manifest reference, authenticated admin sessions and specifically captured anonymous browser sessions, fees, adjustments, connections, customers, and finally the admin. All parent deletions use explicit manifest IDs. No prefix-only deletion, unrelated guest-session deletion, seeding, truncation, or migration is performed by teardown; an unexpected dependent row/ownership mismatch causes rollback and fails the run rather than deleting unowned data.

The auth state and credential manifest are removed in teardown even if database cleanup fails; screenshots/traces/reports are left intact. Cleanup failure leaves the database rows intact and is reported as a teardown error. A manifest visibly replaced by another run is neither consumed nor removed. Setup refuses to discard an existing manifest from an earlier/interrupted invocation—resolve that run before starting another. Automatic teardown cannot be guaranteed after abruptly killing the runner; do not rely on a later run to sweep older fixtures.

Covered browser regressions:

- Actual native customer **Manage →** scrolling and viewport position on a fresh load and after `wire:navigate` away/back; six selections per case, including repeated selection and close/reopen. Native scrolling is observed, not mocked; listener loss or duplicate calls fail the test.
- Repeated connection, balance, customer-status and sort updates against known fixture rows.
- Real login, guest protection, customer directory/account drill-down/back, readings/corrections, payments, service fees, disconnection/reconnection, tariffs, data health and overview navigation. Navigation assertions require the same browser document and a `livewire:navigated` event, not a full reload.
- Service-fee payment double-click, followed by two browser `fetch` retries of the **unchanged signed Livewire request/CSRF token/locked operation key**. Success is required for each retry, and a fresh page load must show exactly one KES 40.00 payment and a KES 60.00 balance. This test requires the service-fee component's locked `operationKey` contract and idempotent service implementation; its absence is a failure, not a silent skip.
- Unhandled browser exceptions and application HTTP 5xx responses fail the main browser tests.

Useful commands:

```sh
# Pure ownership/cookie safety checks: no Laravel bootstrap or database access.
php tests/Browser/cleanup-safety.php

# Discovery only: no database access, fixtures, browser launch or web server.
npm run test:browser -- --list

# Focused suite; real auth and fixture setup still run.
npm run test:browser -- customers.spec.js

# Inspect the local HTML report without starting a report server.
# Open storage/framework/testing/browser/report/index.html in your browser.
```

All generated output is under the already-ignored `storage/framework/testing/browser/`:

- `fixtures.json` and `.auth/admin.json`: private ownership IDs/test credentials/session state (mode 0600); **not uploaded** by CI and removed after the run.
- `test-results/`: screenshots and Playwright traces retained on failure, plus browser-error attachments when applicable.
- `report/`: HTML report (automatic opening disabled).

CI uploads only `test-results/` and `report/` on failure, with seven-day retention. Traces/reports may include test login/session information; treat them as sensitive, even though fixtures contain no real data. No external browser-testing or database service is used; GitHub Actions runner minutes and artifact storage follow the repository's normal quotas/billing.

## CI and validation scheduling

`.github/workflows/tests.yml` provisions PostgreSQL 17 with credentials matching the job's exported environment, installs locked dependencies without Composer setup scripts, migrates the guarded schema, builds assets, runs PHP formatting/types/tests, and **then** runs Chromium. Do not parallelize PHP and browser steps or shard this fixture set.


When several agents are working in this checkout, the parent/coordinator must schedule database tests, builds and browser runs. Dependency installation, syntax checks, negative safety-guard checks and Playwright `--list` can be done independently. Full CI/browser execution is not established by those static checks; run the commands above only after the shared database/assets are available and other schema-changing tests have finished.

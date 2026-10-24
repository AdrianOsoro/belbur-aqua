# Testing Belbur Aqua

## Prerequisites and safety

CI uses PHP 8.4 (including `bcmath`, `mbstring`, `pdo_pgsql` and `pgsql`), Node 24, PostgreSQL 17, and the exact locked Playwright version **1.58.2**. Use Composer 2 and `npm ci`; do not run `composer setup` or `composer dev` for tests. Setup does not require `.env.example`, generate a deployment key, run application seeders, or start Vite/queue workers.

**Ordinary tests allow only the dedicated `belbur_aqua_test` PostgreSQL database. It must contain no real/customer data.** The new isolated local-import suites are the sole exception: after verifying a runner-owned cluster/data directory and ephemeral port, they create a brand-new database named `belbur_aqua_dev` inside that disposable cluster. They never connect to the website database; see the local-import section below. PHP's `RefreshDatabase` tests can drop and rebuild its tables. Browser fixtures and browser form submissions also write to this database. Use a test-only PostgreSQL role/server, not production credentials. The database name is intentionally not configurable: existing PostgreSQL worker tests guard this exact name.

`phpunit.xml` now uses `tests/Browser/bootstrap.php` to reject a non-testing environment, a different database/driver, a nonempty or unspecified `DB_URL`, missing connection settings, and cached Laravel configuration **before Laravel boots**. PostgreSQL credentials in the XML are defaults, not forced overrides; existing exported `DB_HOST`, `DB_PORT`, `DB_USERNAME` and `DB_PASSWORD` take precedence, including for worker PHPUnit tests. The existing worker's explicit database guard remains unchanged.

The browser runner defaults to the same test database and `postgres` role, but honors exported connection credentials. It rejects unsafe overrides rather than silently switching databases. It does **not** derive a role from the current macOS/Linux username or import credentials from `.env`. The PHP setup additionally validates Laravel's effective connection before providers boot and checks `current_database()` before any migration, fixture mutation, or cleanup. Browser sessions live in the test database, use a dedicated cookie, and use an explicitly test-only application key; cache/mail are in-memory and queues synchronous.

Do not run PHPUnit/Pest and Playwright concurrently against this shared schema. Do not run two browser invocations concurrently: they also share the private fixture manifest and authentication state. CI runs them sequentially, and Playwright uses one worker with no automatic test retries. PostgreSQL lock/concurrency behavior is covered by the PHP integration tests; simultaneous browser retry requests are not a substitute for those tests.

## Standard local Herd command: persistent test database

`php artisan test` uses the connection defaults in `phpunit.xml`: PostgreSQL at `127.0.0.1:5432`, database `belbur_aqua_test`, and login `postgres`. This database is separate from the website database and is **disposable test data only**, even while the website itself contains fake development customers.

On this development machine, the local `postgres` login is a **non-superuser test-only role** with no role/database-creation, replication or row-security-bypass privileges. It owns the test database and its public schema objects; it is not the website's database owner. The existing PostgreSQL server listens on localhost and uses local trust authentication. No application `.env`, application records, authentication rules or PostgreSQL service configuration need to change.

```sh
# Uses the persistent dedicated test database; no special shell exports needed
# when the local connection matches phpunit.xml.
php artisan test
```

For a **new localhost-only development installation using trust authentication**, a PostgreSQL administrator can create the missing login/database with:

```sql
CREATE ROLE postgres WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD NULL;
CREATE DATABASE belbur_aqua_test OWNER postgres;
```

Only run those creation statements when the role/database do not already exist. Do not alter an existing `postgres` role or use these passwordless settings on a production/shared server. For password-authenticated test servers, use test-only credentials through the exported variables described below. Existing test-schema objects must also be owned by the intended test role; any ownership repair must target **only** `belbur_aqua_test`, never cluster-wide ownership reassignment.

Before the first standard run, and whenever schema migrations change, prepare the dedicated test schema explicitly:

```sh
APP_ENV=testing APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=' \
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 \
DB_DATABASE=belbur_aqua_test DB_USERNAME=postgres DB_PASSWORD='' DB_URL='' \
CACHE_STORE=array MAIL_MAILER=array SESSION_DRIVER=array QUEUE_CONNECTION=sync \
php tests/Browser/setup.php migrate
```

PHPUnit sets a **512 MiB per-process memory limit** in `phpunit.xml`, matching the disposable runner. This gives the full Laravel/Livewire test suite a consistent budget instead of the CLI's default 128 MiB. It applies only to test processes; it does not change Herd, website/production PHP settings, or customer data. A memory exhaustion reported in a compiled Blade file identifies where an allocation failed, not necessarily the source of excessive memory use; do not edit generated views to address it.

Do not run this standard workflow concurrently with browser tests against the same test database. The disposable workflow below remains available when a persistent test database is not wanted.

## Quick local run with Herd: disposable PostgreSQL

For local PHP tests, you do not need to create a `postgres` role on Herd's database server or change the application's `.env`:

```sh
# Run all PHP suites against a new, disposable PostgreSQL instance.
composer test:isolated

# Run selected tests, forwarding ordinary Pest filters/groups as needed.
composer test:isolated -- tests/Feature/Settings/ProfileUpdateTest.php tests/Unit/AuthenticationRateLimitingTest.php
composer test:isolated -- --timeout 600 tests/Feature/Settings --filter=password
```

Prerequisites: installed Composer dependencies, built frontend assets (`npm run build`), Python 3.9+, and native PostgreSQL server/client tools (`initdb`, `postgres`, `psql`, `createdb`). The runner supports macOS/Linux as a non-root user. It discovers PostgreSQL tools on `PATH`, then through `pg_config --bindir`; `PG_BINDIR` can explicitly select an installed PostgreSQL bin directory. PostgreSQL does **not** need to be running beforehand, and no service or system role is installed or changed.

The runner copies the current source, installed PHP dependencies and built assets into a private directory under the ignored `storage/framework/testing`. Allow space for that copy. It does not copy environment files, existing application storage, bootstrap caches, or `public/storage`. A new empty, private `.env` is created only in that disposable checkout; existing credentials are never imported. It uses its own PHP configuration, test-only credentials/key, memory-backed cache/mail/sessions, an ephemeral loopback port and a private PostgreSQL socket. The server's data-directory identity is checked before database creation, guarded migrations and tests. The normal Herd database connection and application files are left untouched.

After normal migrations create the new schema, the isolated `Tests\TestCase` hook verifies the owned PostgreSQL data directory, marks that schema prepared for `RefreshDatabase`, and installs a pre-execution guard rejecting TRUNCATE and DROP TABLE/SCHEMA/DATABASE. Feature fixtures still use transactions; the runner no longer wipes the prepared schema a second time. This no-reset behavior applies only to the verified isolated checkout, not ordinary persistent-database tests. The audit-truncation test verifies both the installed PostgreSQL trigger and the no-reset SQL guard in this mode.

The current runner starts with `Isolated runner: piped-stdio-v2 (failure logs enabled).` Child stdout/stderr are piped through the parent to avoid inheriting terminal-specific stream behavior. A temporary JUnit report verifies actual test execution. Failure exit statuses are preserved, with issue-event diagnostics printed before cleanup. Early setup/migration failures also print bounded, credential-redacted tails from that run's private PHP/PostgreSQL/Laravel logs before deleting its directory; original application logs and environment files are never inspected. Adding `--fail-on-warning` enables a strict policy and can produce a nonzero exit even when assertions pass; existing PHP warnings are not suppressed. Caches, logs and benchmark artifacts stay in the disposable checkout. The **300-second total timeout** covers preparation, startup, migrations and tests; `--timeout` can increase it. On completion, failure, timeout, Ctrl-C or SIGTERM, the runner stops owned processes and removes its private directory only after confirming a clean PostgreSQL shutdown, with an additional bounded shutdown grace period. If shutdown cannot be confirmed, it retains the directory and reports its path rather than deleting potentially live data. SIGKILL or a host crash cannot guarantee cleanup; do not delete a leftover cluster directory while its PostgreSQL processes are still running.

The runner accepts selections under `tests/Unit` and `tests/Feature`, not browser/parallel runs or alternate PHPUnit configuration/bootstrap paths. It refuses a stale `public/hot` rather than deleting it; stop Vite before using this command. See `python3 -B tests/Support/isolated_postgres.py --help` for supported options. If a required PHP extension cannot be loaded without user/Herd ini hooks, it fails with an actionable error rather than importing those hooks.

`composer test:isolated` runs migrations and Pest, **not** formatting, PHPStan or browser tests. The ordinary `composer test`, `php artisan test`, direct Pest and browser commands use a separately configured test database, such as the persistent local setup above; CI's existing PostgreSQL setup is unchanged.

## PostgreSQL function replay and CI schema refresh

CI first runs the guarded `migrate` setup and then ordinary Pest. The first `RefreshDatabase` test calls Laravel's `migrate:fresh`: its PostgreSQL table rebuild does **not** remove standalone helper functions or invoke migration `down()` methods. Function definitions in replayed migrations must therefore use `CREATE OR REPLACE FUNCTION` with stable signatures, rather than unconditional `CREATE FUNCTION`. Dropping helpers with `CASCADE` or skipping failing tests is not the fix.

`tests/Unit/CustomerIdentityMigrationReplayTest.php` replays all 12 A.2b validator/proof functions twice, checks that their OIDs/definitions and trigger safeguards remain intact, and verifies that customer/audit data is unchanged. It reproduces surviving-function collisions without wiping tables, so it runs even in the no-reset isolated suite:

```sh
composer test:isolated -- tests/Unit/CustomerIdentityMigrationReplayTest.php --compact --fail-on-skipped
```

After the replay fix, both full paths were verified in newly owned disposable clusters: ordinary CI-style schema refresh (**1,956 passed, 38 expected skips**) and no-reset isolated execution (**1,992 passed, 2 expected registration skips**). In the ordinary path the customer-table OID changed and the validator-function OID stayed the same, establishing that the previously failing lifecycle actually ran. Its 36 local-only tests intentionally skip there and execute in the separate owned-cluster suite/CI step. Local verification used PostgreSQL 18.6; the hosted PostgreSQL 17 job still needs its normal push/rerun to establish the remote result. Never reproduce CI by resetting the website's `belbur_aqua_dev` database.

## CI gates, container networking and result reporting

Before the full PHP suite, `.github/workflows/tests.yml` now runs an explicit fail-fast preflight: migration replay, non-loopback authorization rejection, read-only COPY/database-identity checks and a real `RefreshDatabase` service test. The preflight uses `--stop-on-error --stop-on-failure --fail-on-skipped --fail-on-warning`; it must not pass by omitting cases. It verifies both definitions left behind by a table refresh and the subsequent normal migration replay.

A client endpoint is not the server's own address: GitHub connects to published `127.0.0.1:5432`, while its PostgreSQL container can report `172.18.0.2`. That is valid for read-only COPY tests, but **not** authorization for local customer imports. The fingerprint integration test verifies the actual test database, current/session role, valid server endpoint, read-only transaction and identical COPY contents instead of incorrectly equating both endpoints. Runtime local-import and backup target checks remain unchanged and strict.

`CustomerIdentityLocalEvidenceTest.php` requires the actual backend to be numeric loopback. On a Docker bridge it skips before creating fixtures; CI explicitly includes the entire class in **Run isolated local import and approval safeguards**, where `--fail-on-skipped` makes omitted coverage a failure. `CustomerIdentityEnvironmentBoundaryTest.php` separately runs in the shared-service suite/preflight and proves that Docker/private/remote addresses cannot authorize local import. Do not relax production/local constraints just to make container fixtures pass.

Verification claims must distinguish ordinary hosted PostgreSQL 17 CI, local PostgreSQL 18.6, prepared-schema reuse, normal table refresh and translated-endpoint checks. A locally green suite is not a green GitHub run. Inspect the actual `tests` workflow for the exact pushed commit before calling hosted CI verified. Keep the explicit preflight and isolated suites enabled; changing helpers or migration infrastructure requires replay and database-environment coverage, not just a single business test.

Repository policy: use pull requests and require the `ci` status check before merge wherever the repository plan supports private branch protection; avoid direct pushes to `main`. On 20 October 2026 GitHub returned HTTP 403 with its private-repository Pro-plan requirement when protection/ruleset metadata was queried. No protection or visibility settings were changed. Do not make customer/application sources public to work around that limitation. Until technical enforcement is available, a manual no-merge-on-red policy is a process rule, not a hard guarantee.

## Stage A.2a identity executor tests

The identity executor is disabled by default and hard-gated to CLI/testing/actual `belbur_aqua_test`. Only synthetic fixtures opt in within their test process. Neither production `.env` changes nor real workbooks are needed.

```sh
composer test:isolated -- --timeout 300 \
  tests/Unit/CustomerIdentityExecutionIntegrationTest.php \
  tests/Unit/CustomerIdentityExecutionWorkspaceTest.php \
  tests/Unit/CustomerIdentityExecutionPostgresTest.php --compact --fail-on-skipped
```

The PostgreSQL executor race class is deliberately excluded from default `phpunit.xml` discovery. Its committed append-only audit fixtures must remain intact, so it runs by explicit file selection in its **own disposable cluster**, also as a separate CI step. Explicit selection still runs all five races; missing worker support must not become a skipped pass. Do not run this class on an existing/shared database, disable audit triggers, or delete audit rows for cleanup. The new integration/UI classes use DatabaseTransactions only; no reset is needed. See `CUSTOMER-IDENTITY-EXECUTION.md` for detailed coverage and the implementation boundary.

## Local identity import tests

A.2b supports local authorization, but real imports remain disabled pending explicit owner confirmation and administrator approval. Tests need neither real workbook data nor website credentials. Run the normal regression suite with `composer test:isolated -- --timeout 1200 --compact`.

```sh
# Synthetic local-path, approval and UI coverage; safe new owned dev-named database.
composer test:isolated -- --timeout 300 \
  tests/Unit/CustomerIdentityLocalImportTest.php \
  tests/Unit/CustomerIdentityPilotWorkspaceTest.php \
  tests/Unit/CustomerIdentityLocalEvidenceTest.php \
  tests/Feature/CustomerIdentityRehearsalTest.php --compact --fail-on-skipped --fail-on-warning

# Committed local process-loss/native-writer races: its OWN fresh cluster.
composer test:isolated -- --timeout 180 \
  tests/Unit/CustomerIdentityLocalPostgresTest.php --compact --fail-on-skipped --fail-on-warning

# Pure backup tooling, no database or customer data.
python3 -B -m unittest discover -s tests/Support -p customer_import_backup_tests.py
```

 Never select the committed local race class together with `CustomerIdentityLocalImportTest.php`: each deliberately refuses ownership of a same-named database created by the other suite. Both committed identity race classes are excluded from default discovery and explicitly selected in separate CI steps. The normal shared-service CI skips the transactional local backend suite and, on non-loopback backends such as Docker bridge networking, the local SQL-evidence suite. The required separate isolated CI step explicitly runs both, plus the pilot workspace tests, with skips and warnings treated as failures. No resets or audit-evidence deletion are used for committed fixtures.

`CustomerImportBackupVerificationTest.php` tests signed synthetic manifests without a Laravel/database bootstrap. `CustomerImportDatabaseFingerprintTest.php` validates exact COPY framing, migration guards and read-only native-COPY parity. The real backup/schema tools are operator-only and are never invoked by the synthetic suite against the website. See [CUSTOMER-IDENTITY-LOCAL-IMPORT.md](CUSTOMER-IDENTITY-LOCAL-IMPORT.md) for current test totals, the actual schema-preparation evidence and mandatory pre-import stop point.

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
# Isolated-runner safety checks: stdlib Python, no database access.
python3 -B -m unittest discover -s tests/Support -p test_isolated_postgres.py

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

## Moving from fake development data to real customers

Keep development, test and production data separate throughout the project. Tests create their own fixtures and may rebuild the dedicated test schema; never put manually entered or real customer records into `belbur_aqua_test`.

For deployment, prefer a fresh production database with reviewed migrations, a separate least-privileged application login, an independent application key, `APP_ENV=production`, and `APP_DEBUG=false`. Do not copy development/test users, sessions, passkeys or fake financial records into it. Never run destructive test/reset commands such as `migrate:fresh`, `db:wipe`, or development seeders against production. Run the PHP and browser suites in development/CI before deployment, and establish backups before entering real customer/payment data.

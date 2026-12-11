# Belbur Aqua

Billing and operations for Belbur Aqua Limited, a community water supplier in Kenya: customers and their connections, monthly meter readings, bills, M-Pesa and cash payments, collections, disconnection and reconnection, customer texts, and the reports the owner runs the business from.

It is used by two kinds of staff:

- **Administrators** do everything: billing, payments, customers, settings, reports.
- **Meter agents** only record meter readings, usually on a phone in the field.

## Stack

Laravel 13 · Livewire (single-file components) · Flux UI · Tailwind · PostgreSQL · PHP 8.4. It is one application (a modular monolith): domain services in `app/Services`, read models in `app/Queries`, screens in `resources/views/components`.

| Need | Version |
|---|---|
| PHP | 8.4, with `bcmath`, `intl`, `pdo_pgsql`, `gd`, `zip` |
| PostgreSQL | 16 or later, with `pg_trgm` and `btree_gist` |
| Node | 24 |

PostgreSQL is required, including for development and tests: migrations and queries use PostgreSQL features (check and exclusion constraints, sequences, row locks), so SQLite will not work.

## Running it locally

```bash
cp .env.example .env              # then edit: see below
composer install
php artisan key:generate
php artisan migrate
npm ci && npm run build           # or `npm run dev` while working on screens
```

In `.env`, keep it a development setup: `APP_ENV=local`, `APP_DEBUG=true`, `SESSION_SECURE_COOKIE=false` (or sign-in fails over plain http), your PostgreSQL connection in `DB_*`, and `BELBUR_ADMIN_EMAIL`, `BELBUR_ADMIN_NAME` and `BELBUR_ADMIN_PASSWORD` (12 or more characters) for the first administrator. SMS and M-Pesa stay on sandbox with no keys, so nothing is sent.

**Demo data.** Seed in this order: each demo seeder expects what the one before made.

```bash
for s in AdminUserSeeder TariffSeeder DemoCustomerSeeder DemoMeterSeeder DemoBillingSeeder DemoServiceFeeSeeder DemoPaymentSeeder; do
  php artisan db:seed --class=$s
done
```

**With Lerd** (Linux; Podman-based, like Herd on macOS): `lerd isolate 8.4`, `lerd link` (serves `https://belbur-aqua.test`), `lerd service start postgres` (`DB_HOST=lerd-postgres`, `DB_PASSWORD=lerd`), `lerd queue:start` for the queue worker. Run Vite on the host with `npm run dev`, not inside the PHP container, or pages cannot reach it. Prefix PHP commands with `lerd`, such as `lerd php artisan migrate`.

**With Herd** (macOS): link the folder, use PHP 8.4 and a PostgreSQL 16+ service.

The queue worker (`php artisan queue:work`) sends texts and runs imports and checks; the scheduler (`php artisan schedule:work`) runs month-end estimates, collection reminders, reconnections, the nightly data health scan and system alerts. Backups are separate scripts in `deploy/backup` (see DEPLOYMENT.md).

## Tests

Tests need the dedicated PostgreSQL database `belbur_aqua_test` (the name is fixed and guarded: tests refuse any other). Create it once, then:

```bash
php artisan test --compact                     # unit and feature tests
php artisan test --compact --filter=money      # tests whose name matches
```

After pulling new migrations, migrate the test database as well (`DB_DATABASE=belbur_aqua_test php artisan migrate`): the PostgreSQL concurrency tests reuse its schema rather than rebuilding it. Browser tests (Playwright), safety rules and CI details are in [TESTING.md](TESTING.md).

Before pushing, the same checks CI runs:

```bash
vendor/bin/pint --test                         # code style
vendor/bin/phpstan analyse --memory-limit=1G   # static analysis, level 7
composer audit
```

## Conventions worth knowing first

- **Money and readings are decimal strings, never floats.** Use `App\Support\Decimal`; money has 2 places, readings 4. See [FINANCIAL-SAFETY.md](FINANCIAL-SAFETY.md), including the lock order every financial write follows.
- **Authorization is checked in the services**, not only on routes: `Staff::admin()` / `Staff::readingRecorder()` inside the transaction.
- **Business dates use `Africa/Nairobi`** (`BusinessDate::today()`); timestamps are stored in UTC.
- **Migrations are named for the day they are written**, several on one day with a rising suffix (`2026_11_29_000001`, `000002` …). A test fails the build on one dated in the future, since it would sort after (and run after) migrations written later.
- **Screens use the shared UI kit** in `resources/views/components/ui` ([ADR 0001](docs/adr/0001-shared-ui-kit.md)); the build fails on UI patterns it replaces.

## Documentation

| Document | What it covers |
|---|---|
| [DEPLOYMENT.md](DEPLOYMENT.md) | The production server (AWS Lightsail or EC2, Ubuntu), setup, backups and restore checks, going live |
| [FINANCIAL-SAFETY.md](FINANCIAL-SAFETY.md) | Money arithmetic, locking, idempotency, authorization and errors |
| [TESTING.md](TESTING.md) | Test databases, browser tests and CI |
| [AUTOMATION.md](AUTOMATION.md) | What runs on its own (reading round, billing, reminders, reconnections) and the rules it follows |
| [CUSTOMER-IMPORT.md](CUSTOMER-IMPORT.md) | Preparing and importing customers from the billing workbook |
| [DATA-HEALTH.md](DATA-HEALTH.md) | The data health report and what each check means |
| [PROJECT-REVIEW.md](PROJECT-REVIEW.md) | Engineering review of November 2026 and the status of its findings |
| [docs/adr](docs/adr) | Architecture decisions |

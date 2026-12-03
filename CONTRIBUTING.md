# Contributing to belbur-aqua

Water billing for Belbur Aqua Limited (Kenya): customers, meters, readings, bills, M-Pesa payments, SMS. Read this
before changing anything, whether you are a person or a coding agent. (`AGENTS.md` and `CLAUDE.md` are ignored here
because Laravel Boost writes them locally; this file is the shared one.) The Rust tools live in a separate private repo, **belbur-aqua-rust**, and are never built
here (see "Rust tools" below).

## Ground rules
- **Never push to `main`, never merge your own PR.** Branch from `origin/main`, one feature per branch and PR. The
  owner merges. After other PRs merge, check yours is still mergeable and fix conflicts by keeping both sides.
- **Money outcomes are the owner's decision.** Don't change what customers are charged (tariffs, estimates, fees,
  allocation, rounding) without it. Record decisions in the code: `Owner's choice (3 Dec 2026): ...`.
- **Out of scope, by the owner's choice:** GPS tracking of agents, meter photos and OCR (on hold), a backup checker.
- **Don't run two test suites at once:** they share one test database and corrupt each other.

## Stack and checks
Laravel 13, Livewire 4 single-file components (`resources/views/components/**/⚡*.blade.php`), Flux UI, Pest,
PostgreSQL. Before every PR:
- `vendor/bin/pest` (PostgreSQL). **Run the full suite** for anything touching billing, payments or estimates.
- `vendor/bin/phpstan analyse` **and** `php tools/phpstan/compile-components.php && vendor/bin/phpstan analyse -c phpstan-components.neon`.
- `vendor/bin/pint`.
- Browser specs in `tests/Browser` (Playwright) for the offline reading screen and the tariff simulator.

## House rules the tests enforce
- **Money is exact:** `App\Support\Decimal` (bcmath strings) and PostgreSQL `numeric`. Never floats for money. In
  views, money goes through `<x-ui.money>`.
- **Tables** use `ba-table ba-table-stack` with a `data-label` on each cell (`tests/Unit/DesignRulesTest.php`).
- **Time:** the business runs on Africa/Nairobi; the app and the database run in UTC. Business dates come from
  `BusinessDate::today()`; write `timestamptz` values with `BusinessDate::instant()` (without it they came back
  3 hours off).
- **Migrations are dated no later than today in UTC:** CI runs in UTC, and `MigrationDatesTest` refuses a migration
  "still to come" (Nairobi is 3 hours ahead, so after 21:00 UTC use yesterday's date).
- **Data health checks** (`app/Health/Checks`) build their columns with `columns()`, which takes literal SQL
  strings only.

## How code is written here
- Comments say **why**, often naming the failure that prompted it: `// (A month before the meter was fitted: the
  preview offered an estimate, then saving refused it.)` Keep that history when you change the code.
- Words shown to office staff or customers are plain English sentences. A finding that could cast suspicion on a
  person ("readings guessed?") says **check**, never accuses, and must be exactly true: a reviewer found one that
  counted four months with estimates in between as "the last 4 months".
- Tests check behaviour through the real code (bills made by `ReadingService`, not inserted rows), name the case
  they protect, and include any reviewer's reproduction.
- Measure before optimising, and say what you measured in the PR.

## Rust tools (belbur-aqua-rust)
Every Rust tool is **optional and off by default**; the app works the same without it.
- A config entry for its binary (default `bin/<tool>`). Where it replaces PHP, a mode: `php` (default), `compare`
  (PHP's answer is used; Rust's is compared and disagreements recorded with `RustTools::recordComparison`, which
  never breaks the user's action), `rust` (Rust's answer, PHP as fallback).
- Versions are pinned in `deploy/rust-tools.versions`; `deploy/fetch-rust-tools.sh` installs them, checking
  checksums. **A PR that pins a new version merges after that version's tag exists.**
- Tests needing a binary read it from an env var (`METER_PATTERNS_BINARY`, ...) and skip without it.
- Exports sent to a tool carry references (connection and meter numbers), never names or phone numbers.

## PRs
Title says what changed for the business. Body: **Why**, **What**, **Tests** (what ran, how many passed). Say what
you didn't run.

# Financial safety and deployment

## Runtime and migrations

PHP's BCMath extension is required (`ext-bcmath` in Composer). Run `composer check-platform-reqs` on the deployment host.

Apply migrations before serving the updated application:

```sh
php artisan migrate
```

The financial-operation migration adds nullable operation keys to payments and account adjustments, and an allocation-operation ledger. Existing rows remain unchanged. The bill-revision migration adds correction snapshots; it does not recalculate old bills or reconstruct missing history.

The `2026_10_12` migrations add financial lookup indexes, nullable service-fee payment operation keys/payload hashes with a global unique key, and a PostgreSQL tariff-period exclusion constraint. Existing service-fee payments remain unkeyed. Rolling back the operation-key migration removes replay metadata; reapplying it does not restore protection for earlier keyed payments.

Rehearse these migrations on a backed-up staging copy and schedule a maintenance window. Lookup/unique indexes are built non-concurrently and can block affected writers. The tariff migration takes `ACCESS EXCLUSIVE` on `tariff_schedules`, blocking tariff reads and writes while inspecting history and installing the constraint. Existing overlapping periods abort that migration with the conflicting IDs; no records are repaired automatically. Resolve the schedule deliberately before retrying. This is not a guaranteed zero-downtime rollout.

## Financial arithmetic

Use `App\Support\Decimal` for business arithmetic. Readings/consumption use four decimal places; money uses two. Inputs must be plain decimal strings (no exponent notation). Rounding is half away from zero. Account summaries, balances, and ledger monetary values now return fixed-scale strings, not floats. Float conversion in display formatting is not suitable for business calculations.

## Account snapshot reads

`AccountService::summary()`, `accountBalance()`, and each non-empty `accountBalances()` call obtain their financial totals in one SQL statement. An empty balance batch issues no query. `paginatedLedger()` obtains both its total and page rows from one statement, including empty/out-of-range pages. These results cannot mix commits between constituent reads; separate method calls or page requests still have independent snapshots. The full `ledger()` method remains a multi-query read.

Ledger running balances cover the customer's lifetime history before pagination, so old bill corrections and adjustments still affect later pages. Do not move the limit ahead of the window calculation without a correct opening balance. The query still processes history; returning a small page does not imply constant database work.

Payment accounting dates and ledger sort timestamps use UTC independently of the PostgreSQL session timezone. `Payment` preserves an explicit offset when persisting `paid_at`; `recordAndAllocate()` retains its existing UTC normalization and second precision. Timezone-free application timestamps such as `created_at` are assumed to represent UTC wall time. Raw SQL/import writers must preserve that convention and provide explicit offsets for payment instants. These changes do not repair previously misstored timestamps.

## Lock protocol

Financial writers discover ownership from persisted records and lock the customer before subordinate connection, installation, reading, bill, payment, fee, and allocation records. Successful nested operations retain locks until the outermost transaction ends. PostgreSQL rollback to a savepoint releases locks acquired after that savepoint; never reuse cached financial totals after a failed operation on the assumption its locks remain held. New writers must follow this protocol; querying an allocation sum without the corresponding customer lock cannot enforce aggregate limits under concurrency. Concurrency verification exercises PostgreSQL READ COMMITTED; the services do not impose or verify stronger isolation for an enclosing caller transaction.

## Billing corrections

A monthly correction recalculates its bill and the immediate following billing reading's bill on the same installation. Monitoring readings are not billing baselines. Each affected bill uses its original tariff schedule and existing standing fee; bill identity, billing period, and due date remain unchanged. A missing dependent bill blocks the correction rather than silently leaving an inconsistent chain.

Payments are never reduced. Excess allocations are released newest first, retaining allocation rows (even at zero) and writing allocation adjustment history. Released amounts become unallocated customer credit and can cover a subsequently generated monthly bill. Corrections do not automatically redistribute credit to existing bills. Growing bills may become partially paid or unpaid.

Before/after bill snapshots are linked to the reading correction in `bill_revisions`. Old corrections predate these snapshots. This remains a recalculation workflow, not a closed-period accounting system. Before production, decide when corrections must instead create debit/credit notes; do not edit historical tariff definitions after issuing bills without a versioning policy.

**Retired meters:** an installation with `removed_at` set has an immutable retirement final reading. A missing `final_reading` blocks every correction pending explicit reconciliation; a corrected value above it is rejected. The latest BILLING reading on the retired installation cannot change, even when later MONITORING readings exist. Earlier billing readings can still be corrected within the preceding/following billing bounds and final reading, using the usual bill revisions and allocation reconciliation. Monitoring corrections remain non-financial and must stay within the inclusive initial-to-final range. Active-meter behavior is unchanged. Historical retirement mismatches are not silently repaired.

## Automatic payment credit

Generating a monthly bill automatically applies the customer's available unallocated payment credit inside the reading/bill transaction. Full charges are retained; allocations reduce outstanding, not consumption or bill totals. Bills become PAID or PARTIALLY_PAID when covered, or remain UNPAID when no credit exists. Excess credit remains available for later bills.

Credit is customer-wide, including payments associated with another connection owned by that customer. Payments are used oldest first by paid_at, then ID. Availability subtracts all existing allocations, and customer/bill/payment locks prevent concurrent spending. Automatic transfers use the existing allocation-operation ledger with UUID operation keys. Repeating applyAvailableCredit() without new available funds makes no financial writes.

Only received payment credit is consumed. CREDIT_ADJUSTMENT entries are distinct accounting credits and are not turned into payment allocations. Zero-charge bills and monitoring readings consume no credit. Existing unpaid bills are not automatically backfilled or reprioritized by this change.

Credit selection filters for positive available payment credit in SQL before locking, hydrating, and limiting candidates to 100-row FIFO keyset batches. Exhausted payments no longer occupy candidate batches, but PostgreSQL still evaluates their correlated allocation sums; this is not constant-time history selection. The fetch size bounds each batch, not total work or transaction locks: successful work accumulates locks across batches until the outermost transaction ends. Rollback to a service savepoint can release that operation's locks earlier.

An internal locked allocation path reuses balances calculated under the customer lock, retaining allocation-operation history and updating bill status once at the end. Do not reuse those cached balances outside the locked transaction.

## Lifecycle and authorization safeguards

Inactive user accounts cannot authenticate or access authenticated application routes; logout remains available. Active-account and role middleware persist across Livewire requests, including already-open workspaces after account deactivation or role revocation.

Customer edits, deactivation, connection creation, and reconnection share customer-first transactional locking. An inactive customer cannot receive new active service; customers with active connections cannot be deactivated. Existing service can still be disconnected to resolve that situation.

Connection status effective dates cannot precede the connection date or latest status event, or lie in the future. Same-day transitions are allowed. Future-dated service creation and meter replacement are also rejected; these workflows do not implement scheduling.

## Meter replacement reconciliation

Replacement does not implicitly issue a bill, rewrite a bill, or carry consumption forward. Before replacement, the final reading must equal the latest billing reading (or installation initial reading if there are no billing readings), and the linked billing history must be consistent. Monitoring readings alone do not reconcile consumption. Outstanding bills do not need to be paid.

Record the old meter's final consumption as a billing reading first. If its month already has a bill, review and correct that monthly reading through Corrections before replacement. The replacement form links to a prefilled Record Reading page, the relevant correction search, and the customer account; these open in a new tab and never save automatically. Monthly uniqueness continues to apply across old and new meters on the same connection, preventing duplicate standing fees. If that month is already billed, additional new-meter readings can be monitoring readings until the next billing period.

An unpaid bill is already part of the customer's account balance and remains there after replacement; do not create an opening balance or adjustment to "carry it forward," because that would double-count the debt. The interface uses short operational messages, while technical details remain in logs and this document.

Replacement dates must not precede installation, any recorded reading date, or the latest billed period. The replacement guard locks the billing history and fetches linked bills in one query; memory and rows locked still grow with installation history.

## Billing and tariff boundaries

Direct bill creation validates its supplied baseline against persisted prior billing readings or the installation initial reading, and rejects insertion before a later billing reading. Monitoring readings are excluded. Corrections revalidate the full persisted ownership chain after acquiring locks.

New/edited tariff brackets must cover consumption from zero through an unlimited final bracket. Inclusive scale-four boundaries are contiguous when the next minimum equals the preceding maximum plus `0.0001`. Existing tariffs are not rewritten automatically.

Tariff schedule periods are globally non-overlapping, including inactive schedules. A PostgreSQL GiST exclusion constraint enforces this for inserts and updates, including direct database writers and races beyond the service precheck. Start/end dates are inclusive; schedules sharing an endpoint overlap, and a `NULL` end is unbounded. A following period must start after the preceding period's end. The service translates only the named overlap/duplicate-start database conflicts into validation errors after rollback; unrelated database failures are not masked.

## Concurrency and performance verification

`tests/Unit/AutomaticCreditPostgresTest.php` uses two independent PHP workers and observes PostgreSQL lock waiting to test same-customer credit serialization. It requires an explicit `belbur_aqua_test` PostgreSQL connection, commits uniquely marked fixtures for worker visibility, and removes them in `finally`. Never point this test at development or production. Run database suites serially, not concurrently with migrations or schema-reset tests.

The credit-history benchmark compares the old history scan with positive-credit filtering for 0/1/10/100/205 available payments, with and without 10,000 exhausted payments by default. It uses rotated samples, exact financial/FIFO checks, and plans for all candidate batches. Compact results are printed; full samples, SQL and plans are written to ignored `storage/framework/testing/credit-history-benchmark.json`. Local warm-cache measurements show substantial history-heavy improvements but do not establish a universal win: short-history workloads can be slower. Measurements exclude fixture setup and are not production latency guarantees.

`tests/Benchmarks/AccountLedgerPerformance.md` records three serial ledger benchmark runs with seven samples per alternative at 264/2,640/13,200 entries, including first/middle/last/out-of-range pages and old corrections. Retain the single-snapshot lifetime window: alternative opening-balance/page and count-window strategies did not demonstrate a safe all-page improvement. Warm-cache synthetic data, changing/stale statistics, and limited tail samples constrain the evidence; PHP memory measurements do not bound database memory.

Exact `#reading-ID` corrections searches bypass related-text search and use the primary key; bare numeric searches retain both ID and text matching. Broader text-search performance still needs representative-data query plans before adding indexes.

## Portable CI and browser verification

See `TESTING.md` for the guarded dedicated `belbur_aqua_test` PostgreSQL setup, portable exported credentials, PHP formatting/PHPStan/tests, and real Chromium runs. `.github/workflows/tests.yml` provisions PostgreSQL and runs PHP checks before Playwright; do not execute schema-reset tests, worker tests, benchmarks or browser runs concurrently against the shared database.

Browser tests cover real login and guest protection, same-document Livewire navigation, customer Manage scrolling on a fresh load and after navigation, and exact signed service-fee payment retries. Playwright owns the bounded local Laravel server. Version-2 fixture manifests track explicit ownership IDs; teardown validates identity/dependencies and deletes only that run's fixtures transactionally. Private credentials/auth state are removed, while diagnostics are retained. An interrupted run or cleanup failure requires deliberate resolution; do not sweep by prefix or point this tooling at a database containing real data.

## Retry safety

`PaymentService::recordAndAllocate()`, `AccountAdjustmentService::record()`, and `ServiceFeeService::recordPayment()` accept an optional trailing `operationKey`. Payment/adjustment/service-fee forms provide locked UUID keys, retained on failure and rotated after success.

The same key and normalized payload returns the original result without repeating financial writes. Reusing a key for a different payload fails. Future import/API callers must persist and reuse a stable key for each intended operation; omitting it does not provide retry protection.

Service-fee keys are unique across all service-fee payments, not scoped to a fee or customer. Replay identity includes the fee, recorder, normalized monetary amount, method, calendar payment date, transaction reference and notes; `NULL` and empty metadata are distinct. An identical retry returns the original payment even after the fee is settled. Conflicting global-key races are resolved only after the failed transaction rolls back. Service-fee payments remain separate from water-payment credit and allocations.

`PaymentService::allocate()` also accepts an optional operation key. A keyed top-up is applied once. Without a key, only an initial allocation for a payment/bill pair is allowed; an existing pair is rejected rather than silently doubled. Provider transaction references are not globally unique because their scope requires a provider-specific policy.

## Seeding and launch

`DatabaseSeeder`, `Demo*` seeders, and `DevelopmentDataSeeder` refuse to run in production. `AdminUserSeeder` validates credentials and creates only a missing user; rerunning it does not change an existing password, role, or profile. Provide `BELBUR_ADMIN_EMAIL`, `BELBUR_ADMIN_NAME` (optional), and `BELBUR_ADMIN_PASSWORD` (at least 12 characters; at most 72 bytes with bcrypt). An existing non-admin account with the same email is not promoted; verify the created administrator explicitly.

Administrator seeding reads `config('seeding.admin.*')`. If configuration is cached, supplying new variables only to the seed command does not override the cached values: rebuild configuration with the intended `BELBUR_ADMIN_*` values before seeding, or deliberately seed with uncached configuration. Caching a configured bootstrap password places it in plaintext in the configuration cache; protect that file. After successful bootstrap, remove `BELBUR_ADMIN_PASSWORD` from the deployment environment/secret source and rebuild configuration again so the bootstrap secret is no longer cached.

Use a separate, empty production database rather than selectively deleting linked demo financial records. Back up and rehearse migrations/imports in staging. Do not run destructive fresh-migration commands against a database containing real data.

Spreadsheet importing is not implemented by this hardening. The importer needs preview/validation, stable external IDs and operation keys, relationship mapping, audit batches, and balance reconciliation. A cutover baseline plus opening balances is distinct from a full historical migration; never import both the historical debt and an opening balance representing that same debt.

## Existing-data review

These changes protect new operations. They do not automatically repair bills previously affected by historical corrections or concurrent over-allocation. Review such data with a read-only reconciliation report before deciding on a repair; do not run an automatic backfill on paid accounts without approval and a backup.

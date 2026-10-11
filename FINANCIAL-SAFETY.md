# Financial safety and deployment

## Runtime and migrations

PHP's BCMath extension is required (`ext-bcmath` in Composer). Run `composer check-platform-reqs` on the deployment host.

Apply migrations before serving the updated application:

```sh
php artisan migrate
```

The financial-operation migration adds nullable operation keys to payments and account adjustments, and an allocation-operation ledger. Existing rows remain unchanged. The bill-revision migration adds correction snapshots; it does not recalculate old bills or reconstruct missing history.

## Financial arithmetic

Use `App\Support\Decimal` for business arithmetic. Readings/consumption use four decimal places; money uses two. Inputs must be plain decimal strings (no exponent notation). Rounding is half away from zero. Account summaries, balances, and ledger monetary values now return fixed-scale strings, not floats. Float conversion in display formatting is not suitable for business calculations.

## Lock protocol

Financial writers discover ownership from persisted records and lock the customer before subordinate connection, installation, reading, bill, payment, fee, and allocation records. Locks live inside the transaction. New writers must follow this protocol; querying an allocation sum without the corresponding customer lock cannot enforce aggregate limits under concurrency.

## Billing corrections

A monthly correction recalculates its bill and the immediate following billing reading's bill on the same installation. Monitoring readings are not billing baselines. Each affected bill uses its original tariff schedule and existing standing fee; bill identity, billing period, and due date remain unchanged. A missing dependent bill blocks the correction rather than silently leaving an inconsistent chain.

Payments are never reduced. Excess allocations are released newest first, retaining allocation rows (even at zero) and writing allocation adjustment history. Released amounts become unallocated customer credit and can cover a subsequently generated monthly bill. Corrections do not automatically redistribute credit to existing bills. Growing bills may become partially paid or unpaid.

Before/after bill snapshots are linked to the reading correction in `bill_revisions`. Old corrections predate these snapshots. This remains a recalculation workflow, not a closed-period accounting system. Before production, decide when corrections must instead create debit/credit notes; do not edit historical tariff definitions after issuing bills without a versioning policy.

## Automatic payment credit

Generating a monthly bill automatically applies the customer's available unallocated payment credit inside the reading/bill transaction. Full charges are retained; allocations reduce outstanding, not consumption or bill totals. Bills become PAID or PARTIALLY_PAID when covered, or remain UNPAID when no credit exists. Excess credit remains available for later bills.

Credit is customer-wide, including payments associated with another connection owned by that customer. Payments are used oldest first by paid_at, then ID. Availability subtracts all existing allocations, and customer/bill/payment locks prevent concurrent spending. Automatic transfers use the existing allocation-operation ledger with UUID operation keys. Repeating applyAvailableCredit() without new available funds makes no financial writes.

Only received payment credit is consumed. CREDIT_ADJUSTMENT entries are distinct accounting credits and are not turned into payment allocations. Zero-charge bills and monitoring readings consume no credit. Existing unpaid bills are not automatically backfilled or reprioritized by this change.

Credit selection advances through payment history in bounded 100-row FIFO keyset batches. An internal locked allocation path reuses balances calculated under the customer lock, retaining allocation-operation history and updating bill status once at the end. Do not reuse those cached balances outside the locked transaction.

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

## Concurrency and performance verification

`tests/Unit/AutomaticCreditPostgresTest.php` uses two independent PHP workers and observes PostgreSQL lock waiting to test same-customer credit serialization. It requires an explicit `belbur_aqua_test` PostgreSQL connection, commits uniquely marked fixtures for worker visibility, and removes them in `finally`. Never point this test at development or production. Run database suites serially, not concurrently with migrations or schema-reset tests.

The test also reports query counts and local timings for 0/1/10/100 available payments and exhausted payment history. These measurements exclude fixture setup and are not production latency guarantees. Exact `#reading-ID` corrections searches bypass related-text search and use the primary key; bare numeric searches retain both ID and text matching. Broader text-search performance still needs representative-data query plans before adding indexes.

## Retry safety

`PaymentService::recordAndAllocate()` and `AccountAdjustmentService::record()` accept an optional trailing `operationKey`. Payment/adjustment forms provide locked UUID keys, retained on failure and rotated after success.

The same key and normalized payload returns the original result without repeating financial writes. Reusing a key for a different payload fails. Future import/API callers must persist and reuse a stable key for each intended operation; omitting it does not provide retry protection.

`PaymentService::allocate()` also accepts an optional operation key. A keyed top-up is applied once. Without a key, only an initial allocation for a payment/bill pair is allowed; an existing pair is rejected rather than silently doubled. Provider transaction references are not globally unique because their scope requires a provider-specific policy.

## Seeding and launch

`DatabaseSeeder`, `Demo*` seeders, and `DevelopmentDataSeeder` refuse to run in production. `AdminUserSeeder` validates credentials and creates only a missing user; rerunning it does not change an existing password, role, or profile. Provide `BELBUR_ADMIN_EMAIL`, `BELBUR_ADMIN_NAME` (optional), and `BELBUR_ADMIN_PASSWORD` (at least 12 characters). With cached configuration, supply these in the command's environment. An existing non-admin account with the same email is not promoted; verify the created administrator explicitly.

Use a separate, empty production database rather than selectively deleting linked demo financial records. Back up and rehearse migrations/imports in staging. Do not run destructive fresh-migration commands against a database containing real data.

Spreadsheet importing is not implemented by this hardening. The importer needs preview/validation, stable external IDs and operation keys, relationship mapping, audit batches, and balance reconciliation. A cutover baseline plus opening balances is distinct from a full historical migration; never import both the historical debt and an opening balance representing that same debt.

## Existing-data review

These changes protect new operations. They do not automatically repair bills previously affected by historical corrections or concurrent over-allocation. Review such data with a read-only reconciliation report before deciding on a repair; do not run an automatic backfill on paid accounts without approval and a backup.

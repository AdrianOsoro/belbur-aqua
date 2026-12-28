# Financial safety and deployment

## Runtime and migrations

PHP's BCMath extension is required (`ext-bcmath` in Composer). Run `composer check-platform-reqs` on the deployment host.

Apply migrations before serving the updated application:

```sh
php artisan migrate
```

Rehearse migrations on a backed-up staging copy and schedule a maintenance window: some build indexes non-concurrently or take exclusive table locks (for example the tariff-period exclusion constraint, which aborts with the conflicting IDs if periods overlap). Never use destructive fresh-migration commands on real data.

## Financial arithmetic

Use `App\Support\Decimal` for business arithmetic. Readings/consumption use four decimal places; money uses two. Inputs must be plain decimal strings (no exponent notation). Rounding is half away from zero. Account summaries, balances, and ledger monetary values now return fixed-scale strings, not floats. Float conversion in display formatting is not suitable for business calculations.

## Account snapshot reads

`AccountService::summary()`, `accountBalance()`, and each non-empty `accountBalances()` call obtain their financial totals in one SQL statement. An empty balance batch issues no query. `paginatedLedger()` obtains both its total and page rows from one statement, including empty/out-of-range pages. These results cannot mix commits between constituent reads; separate method calls or page requests still have independent snapshots. `AccountService::balanceQuery()` defines the per-customer balance used by the customer directory, `accountBalance(s)()` and the disconnection screen; `summary()` derives the same figure from its component totals, and tests assert both agree. A collection-based reference implementation used to cross-check these queries lives in `tests/Support/ReferenceAccountService.php`, not in production code.

Ledger running balances cover the customer's lifetime history before pagination, so old bill corrections and adjustments still affect later pages. Do not move the limit ahead of the window calculation without a correct opening balance. The query still processes history; returning a small page does not imply constant database work.

Payment instants are stored in UTC independently of the PostgreSQL session timezone; the ledger shows and sorts them by their day in `app.business_timezone` (Nairobi). `Payment` preserves an explicit offset when persisting `paid_at`; `recordAndAllocate()` retains its existing UTC normalization and second precision. Timezone-free application timestamps such as `created_at` are assumed to represent UTC wall time. Raw SQL/import writers must preserve that convention and provide explicit offsets for payment instants. These changes do not repair previously misstored timestamps.

## Lock protocol

Financial writers discover ownership from persisted records and lock the customer before subordinate connection, installation, reading, bill, payment, fee, and allocation records. Successful nested operations retain locks until the outermost transaction ends. PostgreSQL rollback to a savepoint releases locks acquired after that savepoint; never reuse cached financial totals after a failed operation on the assumption its locks remain held. New writers must follow this protocol; querying an allocation sum without the corresponding customer lock cannot enforce aggregate limits under concurrency. Concurrency verification exercises PostgreSQL READ COMMITTED; the services do not impose or verify stronger isolation for an enclosing caller transaction.

## Staff authorization and errors

Administrators perform every operation; **meter agents may only record meter readings**. Every domain writer checks this through `App\Support\Staff` (`Staff::admin()`, or `Staff::readingRecorder()` for readings only), re-reading the acting user inside its transaction. Route middleware is a second layer, not the only one. A failed check throws `AuthorizationException` (HTTP 403).

Business-rule failures throw a field-keyed `ValidationException`, which Livewire shows beside the relevant input; screens report anything else as an unexpected error with a generic message. Services do not use plain `RuntimeException` for user-facing rules.

"Cannot be in the future" checks (readings, service and replacement dates, imports) all use `App\Support\BusinessDate::today()` in `app.business_timezone` (`APP_BUSINESS_TIMEZONE`, default UTC; set `Africa/Nairobi` for local operating days).

Fresh staff authorization uses `FOR SHARE` on the user row. This prevents role/active changes during the transaction without conflicting with creator/recorder foreign-key `KEY SHARE` locks. Do not upgrade that actor lock by writing profile or last-login fields inside a financial transaction. Tariff supersession checks the actor before locking the predecessor; bill issuance locks tariff selection and retries a fresh READ COMMITTED selection after a supersession handoff.

## Billing corrections

A monthly correction recalculates its bill and the immediate following billing reading's bill on the same installation. Monitoring readings are not billing baselines. Each affected bill uses its original tariff schedule and existing standing fee; bill identity and billing period remain unchanged, and the due date too except as under "Due dates" below. A missing dependent bill blocks the correction rather than silently leaving an inconsistent chain.

Payments are never reduced. Excess allocations are released newest first, retaining allocation rows (even at zero) and writing allocation adjustment history. Released amounts become customer credit, and the correction then applies available credit in the same customer-locked transaction, exactly like a new payment: oldest eligible charge first. So money freed by a lowered bill settles the customer's other unpaid charges, and a raised bill is covered by any credit the customer already holds; only what remains after that stays as credit. (Before November 2026 corrections left released credit unapplied until the next payment or bill.)

Before/after bill snapshots are linked to the reading correction in `bill_revisions`. Old corrections predate these snapshots.

## Reversed readings

A reading that should never have been recorded (a demonstration, the wrong meter, the wrong month) is **reversed** on the same *Meter reading corrections* screen (`ReadingReversalService`, administrators only, with a reason). A mistyped reading is corrected instead: a correction always leaves a bill with its standing fee, and the month counted as read.

The reading and its bill are **moved, whole, into `reading_reversals`** (the `snapshot` column: the reading, bill, corrections, bill revisions, and payment allocations with their history). They are not marked in place: over 350 queries read `bills` and `meter_readings`, and each would have had to leave reversed rows out. Afterwards the month can be read again from the same starting reading. A new bill for the month carries the same bill number, because the number is made from the month and connection.

- **Payments** are never changed. What was allocated to the bill is released and applied like any credit: oldest unpaid charge first, the rest stays as credit.
- **Texts** about the bill that have not gone out are skipped. If one had reached the customer the screen says so: no text is sent about a reversal, the office tells them. While one is being sent the reversal is refused.
- **Refused** when a later month is billed on the connection, the month is closed, the meter was replaced or retired, the connection is closed, or the bill earned an early payment discount.
- **An estimate the reading had lowered** stays lowered; the next reading bills the difference.
- **The nightly seal** (`ledger-seal`) still covers the bill, exported from the kept copy, so a reversal is not reported as a change outside the app and a changed copy is.
- **bill-checker** (0.5.0 or later) reports a reversed bill that is back, or a bill that still counts from a reversed reading, on Data health. It also works every reversed bill out again from the kept copy, and checks that the money given back is exactly what was paid on it.
- Like a correction, a reversal does not wait for a second administrator. It shows in the activity log and on the customer's page.

## Billing run and month close

**Billing run** (`/admin/billing/run`) shows, for a month, the bills issued and every active installed connection still missing its billing reading (linked to Record Reading). An administrator can **close** the month (a reason is required while readings are missing) and **reopen** it with a reason; `billing_period_events` keeps every close/reopen. A closed month accepts no new bill and no reading correction that would revise one of its bills (a correction revises its own bill and the following one, so both months must be open). Differences discovered after closing belong in an account adjustment in an open month. Bill, adjustment, fee and deposit writers take a shared advisory lock on the month inside their transaction and close/reopen takes it exclusively (`BillingPeriodService`), so nothing is dated into a month while it closes. Missing readings are listed, not estimated automatically. **Reading day:** a month's round counts as done from `billing.reading_cutoff_day` (default the 25th; Settings → Collections and billing; `App\Support\ReadingRound`). Before it, *Estimate all missing* and *Close month* are refused by the services, not only hidden, so hundreds of meters cannot be billed on estimates before they are read; a single connection can still be estimated deliberately. Closing compares calendar months, not instants (an instant comparison of UTC and Nairobi midnights once made the current month uncloseable).

**Retired meters:** an installation with `removed_at` set has an immutable retirement final reading. A missing `final_reading` blocks every correction pending explicit reconciliation; a corrected value above it is rejected. The latest BILLING reading on the retired installation cannot change, even when later MONITORING readings exist. Earlier billing readings can still be corrected within the preceding/following billing bounds and final reading, using the usual bill revisions and allocation reconciliation. Monitoring corrections remain non-financial and must stay within the inclusive initial-to-final range. Active-meter behavior is unchanged. Historical retirement mismatches are not silently repaired.

## Automatic payment credit

Unassigned receipts settle the customer's oldest outstanding eligible charges across water bills, reconnection fees and opening/debit adjustments. Charge ordering is charge date, target type, then ID; receipts are spent by paid_at then ID. Recording receipts, generating bills, assessing reconnection fees, creating positive adjustments and correcting readings apply available credit within their customer-locked transaction. The *Credit not applied to unpaid charges* integrity check on Data health flags any account where unused credit sits next to an unpaid eligible charge. Full charges are retained; allocations reduce outstanding, not consumption or bill totals. Excess after eligible charges are settled remains unallocated customer credit.

Credit is customer-wide, including payments associated with another connection owned by that customer. Payments are used oldest first by paid_at, then ID. Availability subtracts all existing allocations, and customer/bill/payment locks prevent concurrent spending. Automatic transfers use the existing allocation-operation ledger with UUID operation keys. Repeating applyAvailableCredit() without new available funds makes no financial writes.

Only received payment credit is consumed. CREDIT_ADJUSTMENT entries are distinct accounting credits and are not turned into payment allocations. Zero-charge bills receive no allocations; monitoring readings create no bill and do not initiate receipt allocation. Older unpaid eligible charges now take precedence over newly generated bills. Existing historical allocations are not reassigned by migration.

Credit selection filters for positive available payment credit in SQL before locking, hydrating, and limiting candidates to 100-row FIFO keyset batches. Exhausted payments no longer occupy candidate batches, but PostgreSQL still evaluates their correlated allocation sums; this is not constant-time history selection. The fetch size bounds each batch, not total work or transaction locks: successful work accumulates locks across batches until the outermost transaction ends. Rollback to a service savepoint can release that operation's locks earlier.

Existing allocations to every target are fetched and locked once per payment batch, including retained zero-value rows. Exactly one bill, reconnection request or debit/opening adjustment is required per allocation by a database check; each payment/target pair is unique. All targets consume the same receipt availability, so fee payments cannot be reused as water credit. Missing pairs are stabilized by parent locks, not by locks on nonexistent rows.

Active administrators may target a receipt to a specific eligible charge. Transfers record the administrator, target, amount, allocation mode and reason in allocation history. Receipt excess then follows FIFO before becoming credit. Automatic transfers reuse locked balances/rows and update each changed bill once. Do not reuse cached financial state outside its transaction.

`VOID` bills are quarantined from receipt allocation, including manual targets. A status-only change is not an implemented cancellation/reversal workflow: historical charges remain in account statements and balances until explicitly reconciled. This release must not silently forgive historical debt based on that flag.

## Consolidated reconnection charges and eligibility

The configurable reconnection fee defaults to KES 1,000. `reconnection_requests` is the authoritative financial charge; its eventual status event is operational history, not another debit. Water totals remain water-only, while account balances, directory balances and statements include reconnection charges and new-service fees.

New-service fees (`service_fees`) are account charges: each fee is a statement debit and is in the account balance and summary (`service_fee_outstanding`). Receipts for them are ordinary `payments` allocated to the fee (`payment_allocations.service_fee_id`), recorded either on the fee screen or by targeting the fee on Record Payment, so all money is in one table. A fee-targeted receipt may not exceed the fee's remaining balance, and automatic FIFO credit never spends water credit on new-service fees (`eligibleCharges()` includes them only for administrator targeting). Water arrears for reconnection eligibility exclude outstanding reconnection and new-service fees. Fee status is derived from its allocations, not stored. Migration `2026_11_12_000000` copied the former `service_fee_payments` rows into `payments` (provenance in `payments.legacy_service_fee_payment_id`); the old table is kept read-only as the rollback source.

The existing active `ADMIN` role assesses a fee, approves the request, and confirms actual reconnection. Assessment and approval leave the connection DISCONNECTED. Standard approval requires **overdue** water arrears (`AccountService::overdueWaterArrears`: everything owed for water, including cutover opening arrears, less credit, except bills not yet due; decided 2026-11-13) and the applicable fee to be settled: a current bill that is not yet due does not block a reconnection. If a payment is later reversed or moved so that an approved request no longer qualifies, the approval is withdrawn (back to PENDING) and its RECONNECTION job closed. Closing a connection cancels any open request (status CANCELLED) and its jobs; a fee already charged stays on the account. Independent water-arrears and unpaid-fee exceptions require an approval reason; append-only approval records retain the administrator, exact outstanding amounts, flags and timestamp. Confirmation rechecks eligibility, ownership and operational state. Neither approval nor confirmation reduces or writes off debt.

Assessment binds a selected disconnection-event identity and stable UUID. Delayed actions from an older cycle and historical confirmation replays cannot create a new fee or reactivate service; calendar date alone is insufficient for same-day cycles. Fee settlement follows the charge's snapshotted customer; restoring service separately verifies the connection's current customer.

The disconnection UI also binds a selected latest status-event identity and UUID. A keyed replay returns its original event without changing the current service state; unseen stale intents and changed payloads reject. Success messages distinguish an historical audit event from the actual current status. Legacy direct unkeyed `disconnect()` calls remain supported for trusted callers, but are not replay protected.

The new financial migration does not backfill old reconnection logs: collection history cannot be inferred safely. Reconcile any legacy fees deliberately. Rollback is refused before destructive DDL once the new financial/audit structures have been used; use a reviewed forward migration or verified backup instead.

## Lifecycle and authorization safeguards

Inactive user accounts cannot authenticate or access authenticated application routes; logout remains available. Active-account and role middleware persist across Livewire requests, including already-open workspaces after account deactivation or role revocation.

Customer edits, deactivation, connection creation, and reconnection share customer-first transactional locking. An inactive customer cannot receive new active service; customers with active connections cannot be deactivated. Existing service can still be disconnected to resolve that situation.

Connection status effective dates cannot precede the connection date or latest status event, or lie in the future. Same-day transitions are allowed. Future-dated service creation and meter replacement are also rejected; these workflows do not implement scheduling.

Ordinary readings require an ACTIVE connection and fresh active staff authorization. Only an ADMIN may explicitly record non-active-service operational MONITORING with FINAL, VERIFICATION or INVESTIGATION context and a reason. Such readings are not monthly bills. The form binds the selected installation identity; replacement or ownership drift requires reselection, never silent reassignment to a new meter. Actual reading dates and supplied billing months cannot be in the future; legitimate late entry across month boundaries remains supported.

## Meter replacement reconciliation

Replacement does not implicitly issue a bill, rewrite a bill, or carry consumption forward. Before replacement, the final reading must equal the latest billing reading (or installation initial reading if there are no billing readings), and the linked billing history must be consistent. Monitoring readings alone do not reconcile consumption. Outstanding bills do not need to be paid.

Record the old meter's final consumption as a billing reading first. If its month already has a bill, review and correct that monthly reading through Corrections before replacement. The replacement form links to a prefilled Record Reading page, the relevant correction search, and the customer account; these open in a new tab and never save automatically. Monthly uniqueness continues to apply across old and new meters on the same connection, preventing duplicate standing fees. If that month is already billed, additional new-meter readings can be monitoring readings until the next billing period.

An unpaid bill is already part of the customer's account balance and remains there after replacement; do not create an opening balance or adjustment to "carry it forward," because that would double-count the debt. The interface uses short operational messages, while technical details remain in logs and this document.

Replacement dates must not precede installation, any recorded reading date, or the latest billed period. The replacement guard locks the billing history and fetches linked bills in one query; memory and rows locked still grow with installation history.

## Due dates

A bill is due its tariff's `due_days` after the day it is **issued** (decided 2026-11-13), never before it exists: counting from the 1st of the billing month made a bill issued on the 26th overdue the day it was made. A correction keeps the bill's due date, except one that raises a bill already paid in full, or raises any bill by at least the disconnection minimum: that bill gets a fresh due date, `due_days` from the correction, so it is never overdue the day it is raised. Bills issued before this rule keep theirs.

## Billing and tariff boundaries

Direct bill creation validates its supplied baseline against persisted prior billing readings or the installation initial reading, and rejects insertion before a later billing reading. Monitoring readings are excluded. Corrections revalidate the full persisted ownership chain after acquiring locks.

New/edited tariff brackets must cover consumption from zero through an unlimited final bracket. Inclusive scale-four boundaries are contiguous when the next minimum equals the preceding maximum plus `0.0001`. Existing tariffs are not rewritten automatically.

Tariff schedule periods are globally non-overlapping, including inactive schedules. A PostgreSQL GiST exclusion constraint enforces this for inserts and updates, including direct database writers and races beyond the service precheck. Start/end dates are inclusive; schedules sharing an endpoint overlap, and a `NULL` end is unbounded. A following period must start after the preceding period's end. The service translates only the named overlap/duplicate-start database conflicts into validation errors after rollback; unrelated database failures are not masked.

New schedules start on the first day of a calendar month. Each monthly bill uses the schedule effective on that month's first day and one whole-consumption bracket; there is no automatic monthly rate change or mid-month proration. Active ADMIN supersession closes an ongoing schedule and creates its successor atomically, preserving old rates and issued bills. A boundary in/before an already issued predecessor billing month is rejected. Legacy mid-month starts are not silently rewritten.

## Concurrency and performance tests

`tests/Unit/AutomaticCreditPostgresTest.php` runs two PHP workers against PostgreSQL to prove same-customer credit serializes. It requires the `belbur_aqua_test` database; run database suites one at a time. Benchmarks in `tests/Benchmarks/` compare query strategies on synthetic data; they are evidence for the current designs, not production latency guarantees.

## Portable CI and browser verification

See `TESTING.md` for the guarded dedicated `belbur_aqua_test` PostgreSQL setup, portable exported credentials, PHP formatting/PHPStan/tests, and real Chromium runs. `.github/workflows/tests.yml` provisions PostgreSQL and runs PHP checks before Playwright; do not execute schema-reset tests, worker tests, benchmarks or browser runs concurrently against the shared database.

Browser tests cover real login and guest protection, same-document Livewire navigation, customer Manage scrolling on a fresh load and after navigation, and exact signed service-fee payment retries. Playwright owns the bounded local Laravel server. Version-2 fixture manifests track explicit ownership IDs; teardown validates identity/dependencies and deletes only that run's fixtures transactionally. Private credentials/auth state are removed, while diagnostics are retained. An interrupted run or cleanup failure requires deliberate resolution; do not sweep by prefix or point this tooling at a database containing real data.

## Retry safety

`PaymentService::recordAndAllocate()`, `AccountAdjustmentService::record()`, `ServiceFeeService::recordPayment()`, `ConnectionStatusService::disconnect()` and `ReconnectionService::request()` accept an optional operation key, all handled by `App\Support\Idempotency`: one key format (1–100 letters, digits, `.`, `_`, `:` or `-`; forms use UUIDs, retained on failure and rotated after success), one payload hash, one replay rule. The same key and payload returns the original record without repeating writes; the same key with a different payload is rejected; omitting the key gives no retry protection. Keys are unique per table, not per customer, so a race on the same key is resolved by re-reading after the failed transaction rolls back.

Replay identity includes every input that changes the outcome (customer/fee, actor, normalized amount, method, dates, reference and notes); `NULL` and empty metadata are distinct. An identical retry returns the original payment even after its charge is settled. Provider transaction references are not globally unique because their scope requires a provider-specific policy.

Receipts are allocated only when they are recorded (to an administrator-selected charge, then FIFO). There is no separate API for moving existing credit between charges.

## Seeding and launch

`DatabaseSeeder`, `Demo*` seeders, and `DevelopmentDataSeeder` refuse to run in production. `AdminUserSeeder` validates credentials and creates only a missing user; rerunning it does not change an existing password, role, or profile. Provide `BELBUR_ADMIN_EMAIL`, `BELBUR_ADMIN_NAME` (optional), and `BELBUR_ADMIN_PASSWORD` (at least 12 characters; at most 72 bytes with bcrypt). An existing non-admin account with the same email is not promoted; verify the created administrator explicitly.

Administrator seeding reads `config('seeding.admin.*')`. If configuration is cached, supplying new variables only to the seed command does not override the cached values: rebuild configuration with the intended `BELBUR_ADMIN_*` values before seeding, or deliberately seed with uncached configuration. Caching a configured bootstrap password places it in plaintext in the configuration cache; protect that file. After successful bootstrap, remove `BELBUR_ADMIN_PASSWORD` from the deployment environment/secret source and rebuild configuration again so the bootstrap secret is no longer cached.

Use a separate, empty production database rather than selectively deleting linked demo financial records. Back up and rehearse migrations/imports in staging. Do not run destructive fresh-migration commands against a database containing real data.

Customer spreadsheet import (see `CUSTOMER-IMPORT.md`) creates customers, connections, meters and opening meter readings only; it never writes bills, payments, adjustments or balances. Spreadsheet `OpeningArrears` is not imported: record reconciled opening balances separately, and never import both historical debt and an opening balance representing that same debt.

## Existing-data review

These changes protect new operations. They do not automatically repair bills previously affected by historical corrections or concurrent over-allocation. Review such data with a read-only reconciliation report before deciding on a repair; do not run an automatic backfill on paid accounts without approval and a backup. For unapplied credit specifically, `php artisan payments:apply-credit` lists the affected accounts (dry run) and, with `--apply`, settles them through the normal FIFO path and audit trail.

## Estimated bills

A meter that cannot be read can be billed on an estimate from **Billing run → Estimate** (one connection) or **Estimate all missing** (administrators only; never automatic). The estimate is the meter's average use over its last `billing.estimation.history_bills` (3) bills from **actual** readings, so estimates never feed later estimates, and a meter may be estimated at most `billing.estimation.max_consecutive` (2) months in a row. Meters with no actual bill yet cannot be estimated and stay listed for reading.

An estimated reading is an ordinary BILLING reading with `is_estimated` and an `estimate_basis`; its bill is marked **ESTIMATED** on the billing run, the customer's bills, the printed bill (with an explanation for the customer), the reading screen and the dashboard; a meter that cannot be estimated again is on the *Meters that must be read next* data health check.

The next actual reading trues it up inside the same customer-locked transaction:
- Actual **at or above** the estimate: the new bill charges the difference, so the total billed equals the water used.
- Actual **below** the estimate(s): each estimate above it (earliest first) is corrected down to the actual reading through `MeterReadingCorrectionService::trueUpEstimate()`, with bill revisions, allocation release and credit re-application as for any correction. This may be triggered by a meter agent because the value comes from the reading, not from a choice: it applies only to estimated readings and only lowers them. If an estimated month is closed, the reading is refused with a message to reopen that month.

## Payment references

`PaymentService::recordAndAllocate()` requires a reference for M-Pesa (a 10-character confirmation code, stored upper case without spaces) and bank payments. A reference already on another payment (compared case- and space-insensitively) is refused: always for M-Pesa, and for other methods unless the administrator confirms it is a different payment (`allowRepeatedReference`). A transaction-scoped advisory lock on the reference, taken before the idempotency replay check, serializes concurrent entries of the same code, so a retried request still replays its original payment. Blank references are treated as none. The Record payment screen warns as soon as a used reference is entered.

## Customer messages

Bills, payments, overdue reminders and disconnection warnings queue a text message (`sms_messages`) after the money record is written; a message that cannot be recorded never blocks the bill or payment. Automatic messages are unique per subject (`bill:12`, `payment:7`, `customer:3:2026-11`), so retries and reruns never text twice. Sending is at most once per message: `SendSms` claims a message (QUEUED/FAILED → SENDING) in one conditional UPDATE, and an unclear provider outcome is stored as UNCONFIRMED, which only an administrator can re-send (logged as "text re-sent"). See `config/sms.php` and DEPLOYMENT.md. There are no late-payment penalties (business decision, November 2026).

## M-Pesa statement import and notifications

`App\Mpesa\MpesaPayments` records M-Pesa payments from a Paybill statement (CSV) or, once enabled, Safaricom C2B notifications. Each receipt is stored once in `mpesa_transactions` (unique `trans_id`), matched to a customer by the account number typed (case, spaces and dashes ignored; customer number before connection number; ambiguous numbers never match), and recorded through `PaymentService::recordAndAllocate()` with the receipt as both reference and operation key (`mpesa:<receipt>`), so it cannot be recorded twice by any path. Matched statement payments are recorded oldest charge first after an administrator confirms; any can be held back. Unmatched or held payments are assigned by an administrator, optionally to a specific charge with a reason (the same rule as targeting on Record payment), or marked as not a customer payment with a reason. KCB's own notifications (`App\Kcb`, source `KCB`, off by default) are filed and recorded the same way once their RSA signature is checked. KCB may name a payment by its own reference, so `bank_reference` and `statement_code` tie that to the M-Pesa code: `MpesaPayments::liveTotal()` counts money under either name, and a payment that only looks like one already here (same amount, about the same day) is held for an administrator. Automatic C2B recording uses a dedicated system account (`mpesa:system-user`) and is off by default.

## Administrator messages

Administrators can text one customer from their account (Messages tab) or a group (all active customers, a zone, customers owing at least an amount, or those due for disconnection) from Messages → New message. Group announcements skip customers who stopped announcements (`customers.sms_opt_out`); bills, receipts, reminders, warnings and one-to-one messages still reach them. Each announcement is recorded in `sms_campaigns` and sends at most one message per customer even if rerun.

## Split payments and KCB collections

Customers pay through KCB's Paybill into one bank account, so a payment's account reference rarely identifies the customer. Statement rows are matched by an account reference after `#`, then by the payer's full phone number when exactly one active customer has it; name matches are only suggestions an administrator confirms. One M-Pesa receipt may pay for several customers: an M-Pesa code can be recorded again only for a **different** customer and only when the administrator confirms the split (`allowRepeatedReference`), which marks the later payments `reference_shared`. The same code twice for one customer is always refused. The M-Pesa queue's *Split* records all parts in one transaction and requires them to add up to the receipt. Data health's duplicate-reference check ignores confirmed splits.


## Payment reversals and transfers

Reversing one share of a split M-Pesa receipt reverses every share (the reversal dialog lists them first) and returns the receipt to review to be split again; a single share can instead be moved to another customer. A reversed payment no longer holds its reference, on Record payment and when statements or notifications arrive. Record payment refuses amounts with more than 2 decimal places, above KES 10,000,000 or dated in the future; the service itself refuses future dates and rounds to cents.

A payment recorded by mistake is reversed, never deleted (`PaymentReversalService`). The payment row keeps its amount and gets `reversed_at`, `reversed_by` and `reversal_reason`; each of its allocations is released to zero with a `payment_allocation_adjustments` row; the bills it paid return to unpaid or partly paid; then the customer's other credit is applied oldest charge first, as for any payment. Reversed payments are excluded from balances, credit, collections figures and the duplicate-reference check (so the money can be recorded again correctly). The statement shows the payment on its date and a matching *Payment reversed* debit on the reversal date, so statements printed earlier still reconcile. The monthly *Collected* figure works the same way: a payment counts in the month it was received and its reversal is subtracted in the month it was reversed, so a closed month's figure never changes later. Money moved to another customer counts once (the copy is not collected again).

A transfer is a reversal plus a new payment on the right customer with the same amount, method, reference and date, linked both ways (`transferred_to_payment_id` / `transferred_from_payment_id`); both customers are locked in id order. A reversed M-Pesa receipt goes back to *M-Pesa payments* for review; a transferred one follows the new payment.

## Credit adjustments, refunds and write-offs

Credit adjustments (opening credits, write-offs) reduce the balance but do not settle bills: only payments are allocated. Every figure of money *owed or overdue* is therefore capped: collections (Disconnections, warnings, the customer page) at the customer's water arrears (`AccountService::waterArrearsQuery`: balance less outstanding reconnection and new-service fees), reminders at the overall balance, and Aged debt at the balance with the credit taken off the oldest band first. Nobody is reminded or listed for disconnection while they owe no water. A disconnection is due when water arrears are overdue by at least the setting's days (a bill due exactly 30 days ago counts) and at least the minimum amount. Payment plans count only money that went to water, not to reconnection or new-service fees. Refunds are debit adjustments with `category = REFUND`, write-offs credit adjustments with `category = WRITE_OFF`; neither may exceed the credit or the debt.

## CSV exports

Every CSV download is written with `App\Support\Csv::row()`. A text cell starting with `=`, `+`, `-`, `@`, a tab or a carriage return gets a leading apostrophe so a spreadsheet does not run it as a formula (a customer named `=HYPERLINK(…)`); numbers, including negative balances, are left as they are. The cutover checklist counts source arrears only for customers the import actually created.

## timestamptz values

Every value written to, or compared with, a `timestamptz` column must carry an explicit offset (`BusinessDate::instant()`, or the model mutators on `Payment` and `ServiceInterruption`). Without one PostgreSQL reads it in its session time zone, which on a development machine may not be UTC.

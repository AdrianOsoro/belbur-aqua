# Belbur Aqua engineering review

Review date: 13 November 2026. Base commit: `c905167`. Scope: the working tree, including existing uncommitted changes. Additional source/test edits appeared during the review; isolated test runs exercise their copied source snapshot, not edits made after that copy. This is an architecture and source review with local verification, not a production penetration test or a measured production capacity assessment. No application behavior was changed for this review.

## Status of the findings (updated 15 November 2026)

Checked against the code on branch `launch-blockers` at `af50f17`. The findings below are kept as written on 13 November.

| # | Finding | Status |
|---|---|---|
| 1 | MFA enrolment enforced only on GET | Fixed: two-factor sign-in is required on writes too. |
| 2 | Cash banking balance check and retry | Fixed: deposits are locked and a retry replays the original. |
| 3 | Queued warnings counted as sent | Fixed in `370dac4`: the field-list countdown counts only warnings that went out. |
| 4 | Issued-billing reports use mutable bill totals | **Open, deferred by the owner until after go-live** (see journal corrections). |
| 5 | Tariff row lock serialises billing | Fixed: shared lock. |
| 6 | Refund/write-off checks before idempotency replay | Fixed. |
| 7 | One payment triggers system-wide collections work | Fixed: `cancelStaleDisconnectionJobs` is scoped to the paying customer. |
| 8 | Bulk estimates and month printing inside one request | **Fixed.** Estimates: month-end estimating runs from the scheduler (`billing:month-end`) and the Estimate all button now queues a job, with the page showing the result when it finishes. Whole-month printing is now in parts of 150 bills, each its own document with the others linked. |
| 9 | Customer CSV export loads everything first | Fixed in `af50f17`: 500 rows at a time. |
| 10 | SMS rules not rechecked at send | Fixed: `checkBeforeSend` runs in `SendSms`, and the daily limit and claim are serialised. |
| 11 | After-commit dispatch is not durable | **Fixed.** For texts in `af50f17` (`sms:recover` requeues stuck texts every 15 minutes) **and for interruption notices** (the same command requeues a notice whose job was lost). **Fixed for data-health scans and customer imports** too: the same command queues again one waiting with no job of its kind in the queue (both claim their work in one conditional update, so a copy never runs twice). The restore notice too: whether staff chose to send it is now kept when the interruption ends. |
| 12 | M-Pesa resolution not atomic with recording | Fixed: every path takes the reference lock and the row lock. |
| 13 | Water balance mixes billing periods with measurement intervals | Fixed: household water is counted by month of use (catch-up bills shared evenly, labelled), measured and estimated shown apart, coverage per month, each month firm or provisional with reasons, and a 3-month figure. |
| 14 | Backup restore check does not cover files | **Mostly fixed**: the weekly restore check also checks the restored money (no payment or bill allocated beyond its amount), that the 20 newest meter photos the restored database refers to are in the file backup, and, from the manifest of checksums each nightly backup now stores, that every backed-up file is in S3, with 20 chosen at random downloaded and checked. **Open**: a timed full rehearsal (database, files and APP_KEY on a fresh server). |
| 15 | Background activity has no actor | **Fixed.** Automation is logged as Automatic (system) (`af50f17`); a customer import running in the background is logged under the administrator who started it. |
| 16 | Additional gaps | Fixed: reminder retry and selection are aligned; the staff-mutation deadlock (administrator rows are now locked first, in one order, before the actor's check); the billing gap query loads status history once; backdated cash deposits use one cumulative query; CI runs the Python tooling tests; every source-reading correction is kept in the activity log with its value before and after; a data health scan reads one snapshot (REPEATABLE READ, a savepoint per check). The other items are **not rechecked**. |

Workflow automation added since this review is described in `AUTOMATION.md`.

## Overall assessment

The modular monolith is an appropriate architecture for this business. Keep Laravel, Livewire and PostgreSQL. Splitting the system into microservices would make its most difficult problems—atomic financial operations, ownership, authorization and audit—harder without addressing the current bottlenecks.

The strongest work is in financial transaction safety: exact decimal arithmetic, persisted ownership checks, customer-level serialization, idempotency keys, allocation history, bill revisions, tariff exclusion constraints and real PostgreSQL concurrency tests. This is substantially more careful than a typical CRUD billing application.

The main weaknesses are inconsistent enforcement at workflow boundaries, mutable historical reporting, expensive global work inside individual financial transactions, and background processing that needs stronger recovery and state-transition guarantees. These deserve attention before expanding customer volume or worker concurrency.

Priority means: **P1** fix before relying on the affected workflow in production; **P2** address in the next hardening cycle; **P3** planned improvement. Findings below distinguish code-visible defects from scalability risks. Concurrent failure scenarios are reasoned from lock and transaction boundaries unless explicitly described as exercised by a test.

## How the application works

```mermaid
flowchart TD
    Staff[Admin or meter agent] --> Web[Routes, middleware, Livewire components]
    Web --> Services[Domain services: billing, payments, connections, operations]
    Web --> Queries[Queries: directory, accounts, collections, reports]
    Services --> DB[(PostgreSQL)]
    Queries --> DB
    Services --> Messages[SMS records and queued jobs]
    Jobs[Queue worker] --> Messages
    Jobs --> Imports[Customer import and health scan jobs]
    Imports --> DB
    Messages --> SMS[Africa's Talking]
    MPesa[M-Pesa callbacks and statement uploads] --> Payments[Matching and payment services]
    Payments --> DB
    Scheduler[Laravel scheduler] --> Jobs
    Scheduler --> Collections[Collections and monitoring commands]
    Backups[External backup scripts] --> S3[S3 backups]
    DB --> Backups
```

- **Identity and permissions:** Fortify authentication, passkeys/2FA, active-user provider, web middleware and persistent Livewire role checks. `Staff` defines two broad abilities: administrator management and meter reading.
- **Customer/service model:** customer → connections → meter installations → readings. Ownership change creates a new connection rather than moving old bills to a new customer. Connection status events preserve service history.
- **Billing:** an actual or estimated BILLING reading issues a bill in the same transaction. Tariff category, effective dates, consumption bracket, months covered and standing fees determine the charge. Monitoring readings do not bill. Billing periods protect closed months.
- **Money:** payments feed a shared customer receipt pool. Allocations settle eligible charges; corrections can release allocations and reapply credit. Reversals retain the original payment and release allocations; transfers link reversal and replacement payment.
- **Read model:** `app/Queries` contains SQL-focused workspaces and reports. `AccountService` also owns balance and ledger reads, including a single-statement paginated running-balance snapshot.
- **Imports:** private frozen source upload → bounded CSV/XLSX parsing → normalized preview → explicit import job → per-row transactions and recorded results. Opening debt is reconciled separately through cutover.
- **Messaging:** durable message rows, optional bill approval, conditional send claims, provider outcome handling, delivery callbacks, pause/test/daily controls and inbound self-service.
- **Operations:** work orders, disconnection/reconnection, payment arrangements, source meters, plant logs, outages, cash banking, data-health scans, backup reporting and system monitoring.
- **Runtime:** documented single EC2 server with nginx/PHP-FPM, local PostgreSQL, database-backed sessions/cache/queue, one queue worker, local private files and external S3 backups.

## Prioritized findings

### 1. P1 — Administrator MFA enrollment is enforced only on GET

**Evidence:** [RequireAdminTwoFactor.php:26](app/Http/Middleware/RequireAdminTwoFactor.php#L26), [SystemHealthTest.php:123](tests/Feature/SystemHealthTest.php#L123), [AppServiceProvider.php:79](app/Providers/AppServiceProvider.php#L79).

The middleware explicitly passes every non-GET request. An authenticated administrator without an enrolled factor is redirected when opening pages, but administrative Livewire POST operations are not subject to the same restriction. An already-open component after a factor reset is a particularly concrete path. Role checks still pass because this user remains an active administrator. Existing MFA tests exercise GET navigation only.

**Impact:** the stated production requirement that an administrator enroll a factor before using management functions is not a complete authorization boundary. This is not a claim that Fortify's challenge for an already-enrolled user is bypassed.

**Fix:** enforce enrollment on protected reads and writes, with narrowly scoped setup/recovery exceptions. Check the originating Livewire component/route rather than blanket-exempting the update endpoint. Decide whether factor reset must revoke sessions and whether existing sessions must prove a new authentication factor. Test signed Livewire writes after reset and before enrollment.

### 2. P1 — Cash banking can pass its balance check concurrently and can duplicate on retry

**Evidence:** [CashDepositService.php:40](app/Services/CashDepositService.php#L40), [cash-deposit migration](database/migrations/2026_11_20_000007_create_cash_deposits.php).

`record()` reads available cash and inserts a deposit without locking a common cashbook row or taking an advisory lock. Two transactions can each see KES 1,000 available and each bank KES 800, leaving negative cash despite neither administrator approving an excess. The staff shared lock does not serialize these operations. There is also no operation key or uniqueness policy for identical submissions.

**Fix:** serialize cash-affecting decisions using a documented cashbook lock shared with cash refunds/reversals where needed, and introduce payload-bound idempotency. Use a dedicated cash balance query rather than rendering a complete cash-up report for every validation date. Add a two-process PostgreSQL race test and a lost-response retry test.

`remove()` physically deletes a deposit and retains only a shortened activity description. Prefer a deposit reversal record with original identity, actor, timestamp and reason so historical cashbooks can be reconstructed.

### 3. P1 — Queued warnings count as customer notification for automatic disconnection

**Evidence:** [CollectionsWorklist.php:54](app/Queries/CollectionsWorklist.php#L54), [console.php:119](routes/console.php#L119), [CustomerNotifications.php](app/Sms/CustomerNotifications.php).

`warned_at` is `MAX(created_at)` for statuses that include QUEUED and SENDING. `collections:field-list` starts its delay from this value. A warning sitting in a stopped/backlogged queue can therefore satisfy the waiting period before any provider handoff. Even a message eventually sent starts the countdown at enqueue time. Recent-warning suppression also includes QUEUED/SENDING.

**Impact:** when automatic field dispatch is enabled, an account can reach the disconnection crew without the intended notification interval. The feature is configuration-dependent; the default disabled setting limits exposure.

**Fix:** distinguish warning requested, provider accepted, delivered and unconfirmed. Use the business-approved notification event/time for field eligibility, usually provider handoff or delivery. Pending jobs must not independently qualify. Test an old queued warning, delayed send and failed delivery.

### 4. P1 — Historical issued-billing reports use mutable bill totals

**Evidence:** [FinancialReports.php:130](app/Queries/FinancialReports.php#L130), [CashUp.php:85](app/Queries/CashUp.php#L85), [MeterReadingCorrectionService.php](app/Services/MeterReadingCorrectionService.php), [AccountService.php:480](app/Services/AccountService.php#L480).

Monthly billing and the accountant's journal group bills by original creation date but sum their current `total_charges`. Corrections update that total and save a `BillRevision`; the reports do not consume the revision history. A KES 1,000 bill issued in October and changed to KES 700 in November makes October's issued billing fall by KES 300. Reopening a closed billing period permits this too. Payment reversals already have a more careful event-date treatment, so the reporting models are inconsistent.

**Fix:** define whether a report is a restated operational view or a financial journal. For journals, retain the original issue amount and post correction deltas on their accounting date. Prefer append-only financial postings, with bill/allocation rows as operational projections. Apply the same policy to cancelled reconnection charges, backdated entries and statement reproduction. Test reports before and after later corrections and reopenings.

### 5. P1 — Tariff row locking serializes otherwise unrelated billing transactions

**Evidence:** [BillingService.php:28](app/Services/BillingService.php#L28), especially `lockForUpdate()` at line 42 and credit/message work before `createBill()` commits.

Every transactional tariff lookup takes an exclusive row lock. All domestic customers billed under the same schedule contend on one row, despite having independent customer locks. The lock remains held through allocation and notification preparation, so slow work on one account delays other accounts using that tariff.

**Impact:** additional PHP or queue workers cannot provide proportional billing throughput. A lock convoy can amplify tail latency during reading rounds.

**Fix:** preserve tariff supersession safety while allowing compatible bill readers, for example a carefully tested shared-lock protocol or immutable published tariff versions. Do not simply remove synchronization. Add a test proving two different customers under one schedule can progress concurrently while a tariff supersession remains safe.

### 6. P2 — Refund/write-off wrappers check changed balances before idempotency replay

**Evidence:** [AccountSettlementService.php:23](app/Services/AccountSettlementService.php#L23), [AccountAdjustmentService.php:68](app/Services/AccountAdjustmentService.php#L68).

A full refund consumes the credit before the identical retry arrives. The wrapper then refuses the retry because the credit is gone, never reaching `AccountAdjustmentService`'s replay lookup. Full write-offs have the same problem. Partial retries can fail once the remaining balance drops below the original amount. Money is not duplicated, but a successful operation can be reported as a failure after a lost response.

**Fix:** normalize/fingerprint the complete operation, check for a matching replay under authorization and the customer lock, then evaluate current eligibility only for a new operation. Include refund method in the underlying adjustment fingerprint; it is persisted but omitted from that service's hash. Test full and partial retries, payload conflicts and a retry crossing a business-day boundary.

### 7. P2 — A single-account payment can trigger system-wide collections work

**Evidence:** [PaymentService.php:505](app/Services/PaymentService.php#L505), [CollectionsWorklist.php:42](app/Queries/CollectionsWorklist.php#L42), [CollectionsWorklist.php:118](app/Queries/CollectionsWorklist.php#L118), [AdminOverview.php:129](app/Queries/AdminOverview.php#L129).

`cancelStaleDisconnectionJobs($customerId)` scopes the jobs but constructs `dueForDisconnection()` globally. That method immediately executes a pluck of all overdue customer IDs before the outer caller applies a customer filter. `isDue($customerId)` has the same construction behavior. The global IDs are copied into PHP and then supplied to account aggregate queries.

**Impact:** payment latency and customer-lock duration can grow with the entire overdue population. Pagination on the eventual worklist does not bound this preliminary work. Separate statements can also observe different committed states.

**Fix:** accept an optional customer scope at the base query and push it into charge/balance subqueries before execution. Keep global candidate selection in SQL using a joined subquery/CTE instead of PHP ID arrays. Benchmark both single-customer and global paths using realistic multi-customer histories, recording actual rows, buffers and p95 latency.

### 8. P2 — Bulk estimates and whole-month printing exceed request-sized work

**Evidence:** [billing-run component:155](resources/views/components/admin/billing/⚡billing-run.blade.php#L155), [EstimationService.php:117](app/Services/EstimationService.php#L117), [BillingDocuments.php:69](app/Queries/BillingDocuments.php#L69).

“Estimate all” loads all missing connections and performs per-account billing transactions synchronously. The component allows 300 seconds, while the documented nginx timeout is 120 seconds. Partial successful commits remain after a timeout, but the administrator can lose the result. Whole-month printing loads every bill, relationships, balances and rendered pages into one response/browser document.

**Fix:** use a durable batch record with bounded jobs, explicit per-item results, progress, cancellation semantics and safe resume. Generate printable bundles in bounded sections or as background artifacts. Return a batch identity immediately. Keep each customer's monetary transaction atomic.

### 9. P2 — Customer CSV export is not actually bounded in memory

**Evidence:** [CustomerDirectory.php:86](app/Queries/CustomerDirectory.php#L86), specifically `get()->chunk(500)` at line 95.

The generator appears to stream, but `get()` materializes the complete filtered directory before PHP chunks it. First-byte latency and memory therefore grow with total export size. Balance sorting can additionally require global aggregation before output.

**Fix:** fetch bounded pages using a deterministic cursor compatible with each sort, or generate a background export from a defined snapshot. Preserve stable order and avoid OFFSET drift under writes. Test peak memory and first-byte time as row count grows, not merely output correctness.

### 10. P2 — SMS safety rules are not all rechecked at the actual send boundary

**Evidence:** [SendSms.php](app/Jobs/SendSms.php), [Messenger.php:211](app/Sms/Messenger.php#L211), [SendingControls.php:15](app/Sms/SendingControls.php#L15), [MessageAudience.php](app/Sms/MessageAudience.php).

Age/current-account/phone checks run when held or paused messages are released. A message already QUEUED can sit behind a long import and be sent after its receipt was reversed, a debt was paid, a customer changed phone, or an announcement recipient opted out. `SendSms` checks test/pause/daily switches but not these business conditions. Audience opt-outs are evaluated during campaign expansion, not handoff.

The daily ceiling is also count-then-send, with `sent_at` recorded after the provider call. Concurrent workers—or a synchronous staff alert alongside a worker—can exceed the ceiling. `sent_at` is not indexed in the reviewed SMS migrations, making the repeated daily count increasingly expensive with retained history.

**Fix:** add one final message-validity decision at claim/handoff; rebuild permitted dynamic content and honor announcement opt-outs there. Reserve daily capacity atomically, accounting for uncertain outcomes and SMS parts if the setting is intended as a cost limit. Preserve the existing conservative no-automatic-resend treatment for uncertain sends.

### 11. P2 — After-commit dispatch is not a complete durable delivery protocol

**Evidence:** [Messenger.php:97](app/Sms/Messenger.php#L97), [InterruptionService.php:53](app/Services/InterruptionService.php#L53), [RunCustomerImport.php](app/Jobs/RunCustomerImport.php), [DataHealthScanner.php:48](app/Health/DataHealthScanner.php#L48).

Messages and interruption records can commit before a queued job is durably inserted. A process exit or enqueue failure in that gap leaves durable business intent without execution. I did not find a general queued-message reconciler that repairs that gap. Some jobs also read a status and then update it rather than atomically claiming it; duplicate delivery can race those transitions. Import advisory locking mitigates simultaneous imports, but the task state machine itself is still separate.

**Fix:** use a transactional outbox or an atomic database job insert where appropriate, plus a periodic reconciler for unexecuted intents. Claim tasks with conditional updates/leases and explicit recovery policies. Keep uncertain external sends distinct from jobs that were never handed off; never recover both by blindly resending.

### 12. P2 — M-Pesa resolution state is not atomic with payment recording

**Evidence:** [MpesaPayments.php:192](app/Mpesa/MpesaPayments.php#L192), [MpesaPayments.php:373](app/Mpesa/MpesaPayments.php#L373), [MpesaPayments.php:172](app/Mpesa/MpesaPayments.php#L172).

`record()` calculates the remaining receipt amount before entering PaymentService's transaction and updates the M-Pesa queue row after that transaction completes. `ignore()` validates a supplied model's status and updates it without locking/reloading it. A stale “ignore” can overwrite a concurrent assignment's recorded state; a failure after payment commit can leave the queue row unresolved. Split recording has an outer transaction, but does not establish one consistent receipt/customer lock protocol across all resolution paths.

**Fix:** serialize receipt resolution, re-read its status and live total under that serialization, and commit payment plus queue state together. Define lock ordering across receipt/reference/customer locks, including reverse/transfer, before adding locks. Replays should return the original resolution. Test assign-vs-ignore, assign-vs-assign, split-vs-reverse and failure immediately after payment insertion.

### 13. P2 — Water-balance reports mix billing periods with physical measurement intervals

**Evidence:** [WaterBalance.php:68](app/Queries/WaterBalance.php#L68), [WaterBalance.php:147](app/Queries/WaterBalance.php#L147), [BillingService.php:148](app/Services/BillingService.php#L148).

The report sums an entire bill's consumption into its `billing_period`. Bills now support multiple covered months, while source volumes represent intervals between source readings. A two-month customer bill posted in November puts both months' household use against November's pumping; October is understated and November can show artificial negative loss. The report warns about source-reading gaps but does not reconcile customer billing gaps in the same way. Estimated consumption is also mixed into physical usage totals.

**Fix:** define a measurement-interval policy. Either compare equivalent cumulative intervals, allocate consumption using an explicitly labeled assumption, or mark loss as provisional/unavailable when intervals do not match. Report actual versus estimated volume and completeness separately. Test customer gaps, source gaps, replacements and subsequent true-ups together.

### 14. P2 — Backup recovery verification does not cover the complete recoverable system

**Evidence:** [belbur-backup.sh](deploy/backup/belbur-backup.sh), [belbur-restore-check.sh:25](deploy/backup/belbur-restore-check.sh#L25), [DEPLOYMENT.md](DEPLOYMENT.md).

The database is timestamped, but private files are synced into a shared `files/` prefix with no per-backup manifest. The weekly restore check restores the database and checks counts for five tables; it does not restore/check referenced photos/import files, decrypt staged import evidence, or validate financial allocation invariants. Counts compared against today's database are a useful smoke test, not proof of an exact historical restore.

**Fix:** attach a manifest of required file keys, versions and hashes to each backup; rehearse database plus files plus application key recovery. Run read-only financial integrity checks against the restored database. State recovery point and recovery time objectives, measure them, and document recovery of data after the last nightly dump. Preserve the existing unprivileged restore role and independent backup execution.

### 15. P2 — Background activity attribution loses the explicit initiating actor

**Evidence:** [ActivityLog.php:23](app/Support/ActivityLog.php#L23), [RunCustomerImport.php](app/Jobs/RunCustomerImport.php), [Staff.php](app/Support/Staff.php).

Domain services receive and validate an explicit actor, but generic activity logging always uses `Auth::id()`. Queue and console execution normally have no authenticated web user. Imported customer/model activity can therefore show no actor even though the requesting administrator is available. Financial tables often preserve their own actor, so this is specifically a generic audit consistency problem.

**Fix:** pass an explicit actor or scoped execution context to audit logging, including requester, executor and correlation/batch ID where appropriate. Test a real asynchronous job separately from a synchronous web invocation.

### 16. P3 — Additional correctness and maintainability gaps

- **Reminder retries disagree with selection:** `Messenger::queue()` can retry certain SKIPPED reminders, but `CollectionsWorklist::dueForReminder()` excludes existing messages in every status except LOGGED/FAILED. A reminder skipped for no phone or expiry can remain excluded even after becoming sendable. Align selection and retry predicates.
- **Billing gap query growth:** `monthsCovered()` calls `disconnectedAllMonth()` once per missing month, and each call loads status history. Fetch the relevant interval history once and calculate covered months in one pass.
- **Cash validation query multiplication:** a backdated deposit calls the full `CashUp::day()` for every subsequent deposit date. Replace many full report queries with one cumulative cash movement/minimum-balance calculation.
- **Source corrections retain only part of history:** `SourceReadingService::correct()` preserves the first value and most recent correction metadata, but not every intermediate correction in a dedicated history; `SourceReading` does not use `LogsActivity`. Add append-only source-reading revisions.
- **Staff mutation deadlock risk:** `StaffService` first share-locks the actor and then update-locks all administrator rows. Two administrators editing concurrently can each hold a share lock the other needs to upgrade. Establish one lock order and test opposite concurrent mutations; handle retryable deadlocks deliberately.
- **Health scans are not a single snapshot:** count, stored rows and each integrity check are separate statements. Concurrent legitimate writes can create transient findings or mismatched counts. Either label scan consistency or use an appropriate bounded snapshot strategy. The stored finding cap also means “new” refers to retained samples, not necessarily the entire affected population.
- **Authorization is coarse:** all administrators can move money, write off debt, reset staff and message everyone. Consider cashier, supervisor and read-only roles plus approval thresholds if staffing grows. This is a business control decision, not a reason to introduce complex tenancy today.
- **Zone names are identity:** connections use a mutable text name and outages use arrays of names. Stable zone IDs would reduce cross-table rename/merge synchronization, particularly when ended or queued notices reference old names.
- **Build reproducibility:** font downloading adds external network availability to asset builds. Consider checked-in/self-hosted licensed font assets. CI and deployment document different Node versions; standardize the supported build runtime.
- **Python tool checks are absent from CI:** the workflow runs PHP and browser checks but not the isolated-runner unit tests or the bridge's Python tests. Add them as independent jobs where their filesystem/process requirements are supported.
- **Static analysis does not cover embedded component PHP:** `phpstan.neon` includes app/bootstrap/config/database/routes, but excludes the PHP embedded in Livewire Blade components. Keep consequential logic in analyzed services and consider supported component analysis or extracting complex component classes.

## Architecture and scalability recommendations

### Keep the monolith; tighten its boundaries

Group code around Billing, Payments, Connections, Collections, Messaging, Imports and Operations. Existing services/query objects are a good foundation. Livewire components should validate interaction data and invoke explicit commands; the same domain invariants must hold for web, queue and console callers. Avoid adding a generic repository abstraction over Eloquent solely for uniformity.

Create a documented lock hierarchy and operation replay contract. Current customer-first locking is valuable, but cross-customer receipts, shared tariffs, staff administration, period closing and cashbook operations need an explicit combined ordering. Record whether each command is idempotent, rejects repeat intent or requires a new operation identity.

Unify financial facts incrementally. The current balance is reconstructed from bills, payments, fees, adjustments and mutable allocations, with several independent SQL definitions. Central append-only postings would make issue/correction/reversal timing explicit and support reproducible journals. Introduce reconciliation against the current formula before switching reads; do not rewrite historical money automatically.

### Prioritize the actual bottlenecks

| Path | Growth driver | First change | Evidence to collect |
|---|---|---|---|
| Concurrent billing | Shared exclusive tariff lock | Compatible reader locking/versioning | Lock waits and cross-customer throughput |
| Record payment | Global overdue candidate scan inside customer transaction | Push customer scope to base query | Rows/buffers and transaction p95 |
| Collections/dashboard | Repeated lifetime aggregates and PHP candidate lists | SQL candidates, scoped aggregates, reusable read result | EXPLAIN ANALYZE on representative data |
| Bulk estimates | Per-account work in HTTP request | Bounded durable jobs | Per-item runtime, batch completion, retry outcomes |
| CSV/print | Full materialization | True bounded fetching/background artifacts | Peak memory and first-byte/render time |
| Long-gap billing | Repeated status-history loads | One interval-history pass | Query count versus gap length |
| SMS | One shared worker, network latency, repeated daily counts | Separate queues, atomic budget, send-time checks | Queue age by class, provider latency, acceptance rate |
| Cash banking | Full reports for every later deposit date | Dedicated cumulative cash query | Query count versus historical deposit days |
| Account statements | Lifetime sort/window before pagination | Retain until representative evidence justifies change | Deep-page p95, sorts/spills, exact balance parity |

The existing ledger benchmark already documents why fewer queries do not necessarily mean faster execution and why an opening-balance alternative did not justify replacing every page path. Preserve that discipline. Do not replace exact lifetime balances with a naive cursor that resets running totals.

For growth beyond the initial single-server deployment, separate latency-sensitive SMS/heartbeat work from imports and scans first. Add bounded concurrency only after lock/contention fixes. Use shared private object storage and shared session/cache state before multiple web nodes. Ensure only one scheduler owns singleton tasks, or use shared locks/single-server scheduling. Local private files currently bind execution to one host.

Database capacity planning should include retained years of bills, allocations, audit operations, SMS and imports—not just customer count. Measure autovacuum behavior, index size, slow queries and lock waits. Introduce retention rules for operational logs/uploads/messages while retaining financial evidence according to the business's requirements. Do not add partitioning or balance caches without measured need and a reconciliation/invalidation design.

### UI and field reliability

The UI has useful safeguards: confirmation flows, signed/locked operation identities on sensitive forms, browser photo shrinking, private image routes and same-document navigation tests. The main interaction risk is long-running work with uncertain responses. A batch identity and reloadable result is more useful than increasing PHP time limits.

The reading component catches browser photo-conversion failures and falls back to the original upload, which is appropriate. The generic pending-form Map needs failure/navigation cleanup so detached forms and controls are not retained after unsuccessful requests. Verify keyboard focus, mobile layouts, slow connections, upload failures and stale open tabs with browser tests. No claim of full accessibility compliance is established by the current tests.

### Developer bridge

The personal Python bridge is separate from the application runtime. It restricts tasks to owner-authored issues with explicit prefixes, distinguishes review from implementation tools, keeps work in separate worktrees, persists task claims and publishes draft PRs without merging. Its local unit tests passed (5 tests). Preserve that separation. The documented tool allowlist is not an operating-system sandbox; avoid treating it as containment for arbitrary repository content. Add its tests to CI and use an actual secret scanner if publishing automation expands. No bridge worker or external agent task was started by this review.

### Security and operations

Keep private storage, active-user revalidation, login limiting, CSV formula escaping and bounded XML/ZIP parsing. Those are sound controls. Avoid passing secrets in callback paths where practical; otherwise explicitly redact nginx/proxy/application URLs and provider payloads, rotate tokens and minimize logged customer/payment information. `MpesaCallbackController` logs rejected full payloads, and the fallback SMS gateway logs message contents; these need an intentional retention/access policy.

Keep monitoring independent of the queue and add an external uptime check as documented. Measure oldest queued age per class, not just heartbeat recency. One import may legitimately occupy the only worker for 900 seconds, delaying both customer messages and queue heartbeats. A database-backed alert UI cannot substitute for out-of-process database/server monitoring.

Use atomic releases or a deployment strategy that stops/drains old workers before incompatible migrations. The documented maintenance window blocks normal traffic but allows an existing worker to continue while code/schema changes; `queue:restart` occurs only later. Rehearse upgrade and restore from representative prior-release data, not just empty migrations.

## Test and verification strategy

The repository has broad feature coverage, real PostgreSQL concurrency workers, guarded disposable database tooling, PHPStan level 7, formatting checks and real Chromium workflows. These are significant strengths. Current CI uses synchronous queues for application tests, so the presence of passing SMS/import tests does not establish all production database-queue timing and crash behavior.

Highest-value additional regressions:

1. Unenrolled/reset-factor admin attempting an already-open Livewire money write.
2. Two simultaneous cash deposits and identical deposit retries.
3. Queued warning never sent, delayed provider handoff and field eligibility.
4. Issued journals before/after later corrections, reopenings and fee cancellation.
5. Two different customers billing under one tariff while supersession competes.
6. Full refund/write-off replay with the same key after the balance is consumed.
7. Receipt assignment/ignore/split/reversal races and commit/enqueue crash points.
8. Queued announcement after STOP, receipt after reversal, warning after repayment, concurrent daily SMS limit.
9. Query/memory budgets for one-account payment, global collections, CSV and bulk print on realistic distributions.
10. Full restore of database, private files and decryption key with financial reconciliation.

Local verification:

- **Disposable PostgreSQL/Pest:** the compact rerun passed **1,743 tests, 43,834 assertions, zero skipped tests, zero failures/errors and zero PHPUnit issue events** in 210.15 seconds of test execution. The runner confirmed clean database shutdown and removed its owned temporary checkout. It used locally installed PostgreSQL 18.6; CI uses PostgreSQL 17.
- **Earlier full run:** returned nonzero. Its very long output did not retain an actionable failure excerpt in this review, so it was followed by the compact run above. The working tree changed between snapshots; a later pass does not identify the earlier failure's cause.
- **PHPStan:** the initial and final level-7 runs passed with zero errors. The final run required permission for the analyzer's local loopback socket.
- **Pint:** the final recheck failed on `fully_qualified_strict_types` in `app/Support/AdminNavigation.php` and `no_unused_imports` in `tests/Feature/ReadingsFieldFixesTest.php`; no formatting fix was applied by this review.
- **Python developer bridge:** 5 local unit tests passed.

Production services, external providers, live cloud backups and deployed infrastructure were not accessed. Browser execution, dependency vulnerability feeds and production load tests were not performed; installed versions alone do not establish security or capacity. The findings are primarily source-derived and the proposed concurrent failure cases are not newly added regression tests.

## Suggested delivery sequence

1. **Production correctness:** MFA write enforcement, warning timestamp semantics, cashbook serialization/idempotency, historical journal policy and tariff lock contention. Add targeted regressions with each change.
2. **Workflow recovery:** settlement replay ordering, atomic M-Pesa resolution, send-time SMS validation, atomic send budgets and durable outbox/reconciliation.
3. **Performance:** scoped collections queries, bounded exports/printing/estimates, shared-history interval calculation and queue isolation. Establish endpoint/query budgets before adding infrastructure.
4. **Operational maturity:** complete restore rehearsals, representative load tests, atomic deployment/draining, explicit audit actor context, retention policy and refined staff abilities.

The recommended direction is to preserve the existing careful financial core and make its guarantees consistent across every entry point, report and asynchronous boundary.

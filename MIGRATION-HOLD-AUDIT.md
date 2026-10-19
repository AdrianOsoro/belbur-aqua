# Phase 2, Stage A.1 — migration-hold audit

## Scope and environment

Stage A.1 adds identity assessment/planning and an account-wide safety flag. It does **not** implement an operational importer or a hold-release workflow. No customer/service/financial records were imported, no existing customer was automatically put on hold, and the website/development database was not migrated or modified.

The additive migration was exercised only through guarded synthetic tests against the dedicated `belbur_aqua_test` PostgreSQL database. The real workbook assessment used a separate, verified **READ ONLY** transaction on local `belbur_aqua_dev`; no Laravel application boot or audit-plan persistence was needed for that assessment.

## Flag and lock contract

- `customers.migration_hold` is `NOT NULL DEFAULT false`. Native customers retain their existing behavior.
- The flag is boolean-cast and **not mass assignable** on `Customer`.
- ORM saves and a PostgreSQL trigger reject changing an existing true flag to false. There is no A.1 release service, endpoint, job, command or UI control.
- `CustomerMigrationHold::assertClear()` is query-free. Each protected writer supplies the **fresh persisted owning customer already locked FOR UPDATE** inside its transaction, not a caller's stale/modified model or relationship.
- Customer status, connection status and migration hold are independent states. Setting customer status ACTIVE cannot clear the hold, restore service or authorize finance.
- New writers/jobs must call the guarded domain services. These guards do not make arbitrary SQL or direct operational-model inserts an authorized import API; runtime database privileges must remain restricted.

Successful native command paths keep their existing query counts. Unique-key recovery paths in allocation/adjustment services intentionally reacquire and recheck the customer after rollback, since rollback to a savepoint may release locks acquired after that savepoint.

## Protected public mutation entry points

| Service | Protected entry points | Effects blocked while held |
| --- | --- | --- |
| `CustomerConnectionLifecycleService` | `createConnectionWithMeter()` | Connection, meter and installation creation. |
| `ReadingService` | `record()` | Billing and monitoring readings, including administrator non-active-service operational monitoring. |
| `BillingService` | `createBill()` | Direct or nested bill issuance and credit application. |
| `MeterReadingCorrectionService` | `correct()` | Billing/monitoring corrections, current/following bill revisions, allocation releases and associated audit writes; includes retired meters. |
| `MeterService` | `replaceMeter()` | Installation retirement, physical meter replacement and new installation. |
| `PaymentService` | `recordAndAllocate()` | New unassigned/targeted receipts and their allocation/FIFO effects. Exact stored-receipt replay exception below. |
| `PaymentService` | `applyCustomerCredit()`, `applyAvailableCredit()` | Customer-wide or bill-triggered credit distribution, including direct trusted calls and empty/no-credit cases. |
| `PaymentService` | `allocate()`, `allocateReconnection()` | Explicit allocations, financial status/audit effects and mutating-command replay acknowledgments. Persisted payment-source ownership is authoritative. |
| `AccountAdjustmentService` | `record()` | Opening, debit and credit adjustments, command replay and credit redistribution. |
| `ServiceFeeService` | `create()`, `recordPayment()` | Service-fee assessment and new fee receipts. Exact stored-receipt replay exception below. |
| `ReconnectionService` | `request()`, `approve()`, `confirm()` | Fee assessment, request resumption/replay, exception approval and actual service restoration, including confirmed-request replay. |

These are **16 public entry points**, exercised through 24 command variants. Private allocation, revision, correction and status helpers are reached through protected writers, not exposed as alternate command APIs.

### Receipt versus command retries

An exact `PaymentService::recordAndAllocate()` or `ServiceFeeService::recordPayment()` retry may still return its **already stored receipt** on hold. The operation key and complete normalized payload must match. The return performs no mutation, does not redistribute newly available credit, change receipt timestamps, settle other charges or clear the hold. New keys and changed payloads do not gain this exception.

Allocation, adjustment and reconnection **commands** reject on hold even when an earlier operation exists. Their semantics can imply further financial or operational effects; an old key/request is not authorization to resume them. Allocation and adjustment unique-key recovery rechecks the persisted source lock and hold after rollback.

## Deliberately allowed operations

- Genuine **nonfinancial disconnection** remains available, including for a held INACTIVE customer with an ACTIVE connection. Fresh administrator authorization, chronology, status checks and disconnection-key semantics are unchanged. It does not create a charge, spend credit or release the hold.
- Ordinary identity/contact/account-status editing remains available through `saveCustomer()`. Existing prevention of deactivation while any connection is ACTIVE remains intact.
- Account/statement reads, data-health reports, outstanding/eligible-charge reads and tariff calculations remain read-only. Global tariff maintenance is not a customer-specific mutation.
- Deprecated direct `ConnectionStatusService::reconnect()` remains rejected; it is not an alternate restoration path.

There is intentionally no blanket hold guard in `withLockedConnection()`, which is also used by legitimate safety disconnection.

## Administrative, job and ACTIVE-use audit

The audit followed raw writes and service call sites in application actions/providers/models, routes, admin Livewire components and the shared reading component. No application `app/Jobs` or `app/Console` mutation tree exists in the inspected checkout. Fortify actions mutate staff/authentication records, not customer-domain accounts. Routes contain no raw customer-domain writer. Future background jobs must use the same guarded services.

`manage-customers::reactivateCustomer()` previously performed a direct status update. It now uses lifecycle `saveCustomer()` with customer-first locking, supplying only `status => ACTIVE`. It still does not release holds or reconnect service.

Other UI writers delegate to the protected services: customer connection creation; meter replacement; reading recording/correction; global receipts; account adjustments; service fees/payments; reconnection assessment/approval/confirmation. Disconnection intentionally delegates to its unchanged safety path.

Existing ACTIVE predicates were reviewed:

- Customer ACTIVE is still required for new/reconnected service, but **does not replace** a hold check.
- Customer deactivation still checks for any ACTIVE connection.
- Reading authorization still distinguishes ACTIVE service from explicit administrator operational monitoring; neither bypasses the hold.
- Global receipts may associate the first ACTIVE connection; native connectionless/disconnected accounts can still receive receipts, but held accounts cannot receive a **new** receipt.
- Reconnection still verifies DISCONNECTED service/current cycle; confirmation replay checks the actual ACTIVE connection/event but also rejects on hold.
- Directory filters, fee worklists and existing status displays keep their original meaning; displaying/selecting a held customer does not authorize a save.
- Meter replacement uses unremoved installations, not customer ACTIVE as readiness. Data-health ACTIVE-connection checks are diagnostics, not release criteria.
- Staff active/role authorization remains independent of all customer states.

### Operational UI behavior

Replacement, correction and adjustment forms now propagate safe `ValidationException` errors instead of hiding the hold in generic failure handling. Account-level errors are escaped and visible in the relevant service/financial forms. Inputs, selections and retry keys survive rejection; success events are not emitted.

Where a customer is already loaded, informational hold banners reuse that model and introduce no render queries. Other forms show the authoritative service error without loading a customer merely for a banner. Controls are not the security boundary, and the flag is not a browser-editable authorization input. Genuine disconnection and ordinary contact/status editing remain available.

## Future hold-release design — not implemented or approved for execution

Release requires a separately approved domain workflow and forward migration; it must never be inferred from customer ACTIVE, a successful identity plan, or one apparently ready connection.

Proposed release evaluation must bind a policy version and reviewed evidence hashes to:

1. **Identity/provenance:** stable source namespace/ID, exact successful import binding, current target ownership, no unresolved identity drift or accidental adoption.
2. **Every connection:** an explicit disposition for each active, disconnected, historical, pending or intentionally unserved relationship. Resolve duplicate meters/ownership and installation-history constraints. A disconnected connection may legitimately stay disconnected; release must not require every connection to be ACTIVE. Zero-connection identity-only accounts need an explicit approved disposition, not a fabricated connection.
3. **Per-connection billing eligibility:** verified physical installation facts where required, verified cutover reading/effective date, tariff/billing boundary, last Sheets month and first Belbur Aqua month, and reconciliation proving no duplicated periods or unaccounted consumption. Unverified/disconnected/historical service must remain non-billable rather than being silently activated.
4. **Account-wide financial reconciliation:** separately approved effective date, balance sign, service/reconnection fee inclusion, adjustments and unapplied credit treatment, reconciled source totals and an explicit opening-balance strategy. No financial import or sign assumption is enabled by A.1. One ready connection cannot authorize customer-wide receipts/FIFO while another relationship is unresolved.
5. **Authorization and atomicity:** fresh authorized administrator under the established actor/customer lock protocol, mandatory reason, stable release operation key, fresh prerequisite evaluation and drift rejection in the same transaction as any future release.
6. **Append-only release evidence:** actor/time/reason, policy version, evaluated connection IDs/dispositions, source/target reconciliation hashes, before/after hold state and outcome. Exact retries return the recorded result; changed payloads or stale approvals reject. Do not overwrite the immutable A.1 plan or turn its UI into a release control.

Future per-connection billing readiness is separate from the account-wide financial hold. Its storage and enforcement must be reviewed before any release is possible. Whether release requires an independent second approver and how accepted exceptions are authorized remain explicit business decisions. **Release is always unavailable in A.1**, even if proposed prerequisites appear satisfied.

## Validation (19 October 2026)

All tests use synthetic fixtures in the dedicated guarded test database, run serially:

- Hold domain/UI suites: **126 passed, 749 assertions**, including stale callers/forms, rollback recovery, exact receipt retries, multiple/no/disconnected connections, native controls and unchanged query budgets.
- Combined identity/import/hold suites: **664 passed, 5,611 assertions**.
- Full `php artisan test --compact`: **1,596 passed, 2 expected registration skips, 44,702 assertions**. Includes existing PostgreSQL concurrency and exact-query-count regressions.
- PHPStan: no errors. Scoped Pint formatting passed. Production asset build passed (pre-existing optional `fontaine` advisory only).

JUnit output is local/ignored under `storage/framework/testing/customer-import-a1-*.xml`. Tests do not prove production cutover correctness, workbook accounting semantics or authorization to import/release anything. No browser E2E run is claimed for this stage.

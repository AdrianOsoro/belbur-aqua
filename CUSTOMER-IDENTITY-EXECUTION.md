# Customer identity execution — Stage A.2a historical delivery

> **Current local implementation:** Stage A.2b adds explicitly authorized local-only execution, scoped pilots and reconciliation. See [CUSTOMER-IDENTITY-LOCAL-IMPORT.md](CUSTOMER-IDENTITY-LOCAL-IMPORT.md) for the current gate, verified migrations/backup, test results and mandatory pre-import confirmation. The A.2a restrictions and deployment state below describe that earlier delivery, not the current local promotion. Production remains denied; no real identities have been imported.

## Delivery boundary

A.2a implements the identity executor and review workflow, **not permission to import real customers**. This stage did not execute the real workbook, create imported customers in either existing database, reset a database, apply website migrations, or create service/financial data. Stage B, Stage C, financial migration and hold release remain unavailable.

The last real-workbook assessment remains **112 identity READY / 0 REVIEW_REQUIRED / 0 BLOCKED**, against the earlier read-only development snapshot. The **110 service deferrals and 2 duplicate-meter conflicts remain unchanged**. These are not current production checks or an authorization to execute. The executor's 112-row preservation test uses synthetic records, never the real workbook.

## Two independent closed gates

- `config/customer-imports.php` sets `identity_execution_enabled` to literal **false**. There is no environment variable that enables it.
- `CustomerIdentityExecutionGate` additionally requires CLI, Laravel **testing**, a configured PostgreSQL `belbur_aqua_test` connection, and verification of the **actual** database name. Approval and execution both check it.
- Binding/outcome insert triggers additionally require the actual `belbur_aqua_test` database and a transaction-local executor context, plus valid approval/provenance proofs.
- The executor sets that context only after checking the gate and locking fresh authorized staff. It is not a secret or a defense against a database owner deliberately bypassing controls.

Consequently setting a flag alone cannot enable website/development/production imports. A separately reviewed promotion of **both application and database gates** is required before any first real import. Do not change `.env`, rename a real database to `belbur_aqua_test`, or use test credentials to bypass these restrictions.

The admin workspace remains useful read-only while execution is closed. Approval/execution controls are absent, and direct calls also reject. If the separate A.2a schema is not installed, execution review fails safely without hiding existing Phase 1/A.1 evidence.

## Modules

| Module | Responsibility |
| --- | --- |
| `CustomerIdentityPlanning` | Existing A.1 immutable plan creation; its read-only source-evidence verifier is reused. |
| `CustomerIdentityPlanVerifier` | Reload and verify original source/evidence, policy, intended payloads, fingerprints, keys, counts and the exact versioned plan hash. Never repairs evidence. |
| `CustomerIdentityExecutionGate` | Closed, synthetic-only application boundary and actual-database check. |
| `CustomerIdentityExecution` | Exact-plan approval, bounded execution, fresh conflict/retry resolution and outcome summaries. |
| `CustomerIdentityApproval` | Immutable exact-plan approval, encrypted reason, acknowledgment, policy, actor and expiry. |
| `CustomerIdentityBinding` | Immutable authoritative successful source-to-customer provenance, not a candidate match. |
| `CustomerIdentityOutcome` | Immutable item result for an approval: CREATED, IDENTICAL_RETRY, CONFLICT or SKIPPED. |

No queue, scheduler, unattended loop, import CLI or alternate operational writer was added. No new Composer/npm dependency or Python production runtime is required.

## Explicit approval

An active administrator must type the exact saved SHA-256 plan hash, give a nonblank reason (maximum 1,000 characters), and acknowledge identity-only scope, reviewed warnings/phone values, mandatory holds and service/finance exclusions. Browser selections are locked UUIDs; approval is resolved server-side under the selected batch and plan.

The backend independently verifies the source and exact plan, then rechecks the administrator under FOR SHARE while the approval and its event commit together. Approval does **not** create customers. It binds the immutable plan's proposed customer status and complete intended payloads; source service status cannot choose the account status.

Approvals last **60 minutes** and are unique per plan. An exact repeated approval by the same actor/reason returns the original approval. Changed approval intent, expiry or stale evidence requires a **new reviewed plan**, not an update to old approval evidence. A different active administrator may execute/resume the approved plan, but both that executor and the original approver must remain active administrators. This is not a two-person approval policy; independent dual approval remains a business decision.

Approval/binding instants preserve explicit UTC offsets independently of the PostgreSQL session timezone. Application checks and database wall-clock expiry checks fail closed. Staff/server clocks must still be synchronized.

## Transactions, conflicts and retries

One explicit interface request processes **at most 25** pending items. The service accepts a bounded limit of 1–100 for controlled callers; the UI fixes it at 25. It does not run remaining chunks automatically.

For each item:

1. Recheck the actual execution gate.
2. Acquire transaction-scoped advisory locks for the stable source identity and, where present, its folded-name/exact-phone pair. Sorted lock keys coordinate competing import plans without locking all customers.
3. Lock and freshly authorize the executor and approver; recheck approval hash, policy and expiry. Lock the immutable item without changing it.
4. Return an existing outcome for that exact approval/item without another write.
5. Resolve authoritative successful bindings, current held-customer identity/status and fresh target conflicts. An existing unbound legacy ID is **not adopted**, even if its other fields match.
6. If creation is eligible, save a normal `Customer` with exact planned legacy ID/name/phone/status and `migration_hold=true`. Leave customer numbering to the existing `Customer::creating` hook.
7. Insert the binding, result and sanitized audit event **in the same transaction as the new customer**.

A failure at any insert rolls back the whole item. Successful prior items remain committed and held; later items remain pending. Resume discovers missing outcomes rather than trusting a browser cursor. Do not enclose an entire chunk in an outer application transaction: Laravel savepoints cannot provide independent durability before their outer transaction commits. Integration test transactions are only fixture cleanup; the independent worker tests prove actual commits and process-loss recovery.

A uniqueness race with a native writer rolls back before one fresh retry transaction resolves the conflict. Advisory locks coordinate importers; PostgreSQL's legacy-ID and binding uniqueness constraints remain the final duplicate-key defense.

### Outcome semantics

| Result | Meaning |
| --- | --- |
| CREATED | New held identity plus binding/result/event committed atomically. |
| IDENTICAL_RETRY | An authoritative binding has identical source/payload hashes and a consistent current held customer. No customer update occurs. This also handles a new plan classified REVIEW_REQUIRED solely because an identity is already bound. |
| CONFLICT | Existing unbound legacy ID, possible current identity match, changed binding payload or target drift. No adoption, merge, overwrite or flag restoration. |
| SKIPPED | The immutable source identity was not eligible for creation. Service-only deferrals do not produce this result. |

A finalized conflict/skip is retained, not automatically retried under the old approval. Resolve its evidence deliberately and prepare/approve a new plan. A matching source ID or old preview alone never establishes a successful receipt. Read-only retries do not restore edited contact/status/hold values. Holds cannot be released in A.2a.

## Additive database migration

`database/migrations/2026_10_19_000002_create_customer_identity_execution.php`:

- Creates `customer_identity_approvals` and `customer_identity_outcomes` with restricted foreign keys, required acknowledgment, valid hashes/expiry, outcome/reference checks and unique plan approval / approval-item result constraints.
- Adds structural item ownership keys and binding references to the exact run and approval.
- Replaces A.1's blanket binding-insert ban with a synthetic-only, approval/item/customer proof trigger. It verifies policy, active actors, exact source/key/hashes, READY creation, customer legacy/status and mandatory hold. Successful retry outcomes may reference matching bindings from an earlier plan.
- Protects both new tables against UPDATE, DELETE and TRUNCATE. Existing plans, rows, bindings and events remain immutable.
- Refuses rollback once approvals, outcomes or bindings exist. It reinstates the old binding ban before dropping proof infrastructure on an unused schema.

This migration was exercised only in new disposable test clusters. It has **not** been applied by this implementation to the website database or the existing persistent test database. It does not backfill customer records, clear holds, move balances, infer installation dates or change service statuses. Rehearse DDL/locks and confirm backups and the exact target before any approved migration elsewhere.

## Testing without database resets

```sh
# New backend/UI tests plus worker races, synthetic only, one fresh disposable cluster.
composer test:isolated -- --timeout 300 \
  tests/Unit/CustomerIdentityExecutionIntegrationTest.php \
  tests/Unit/CustomerIdentityExecutionWorkspaceTest.php \
  tests/Unit/CustomerIdentityExecutionPostgresTest.php \
  --compact --fail-on-skipped

# Full default regression suite in a separate new cluster.
composer test:isolated -- --timeout 600 --compact

# Required separate concurrency run (also configured as a separate CI step).
composer test:isolated -- --timeout 180 \
  tests/Unit/CustomerIdentityExecutionPostgresTest.php --compact --fail-on-skipped
```

The new integration/workspace tests use DatabaseTransactions, not RefreshDatabase. The isolated TestCase hook verifies the owned PostgreSQL data directory, reuses the normally migrated schema, and rejects reset SQL before execution. Persistent/shared-database tests retain their existing behavior; ordinary `php artisan test` is **not** a no-reset command.

The new concurrency class is excluded from default suite discovery because its committed append-only audit fixtures cannot legitimately be deleted. It must run by explicit file selection in its own owned cluster; default exclusion does not exclude this CI step. Nothing disables triggers or deletes audit evidence for cleanup. The runner stops its own server and removes its own temporary directory only after confirmed shutdown.

Coverage includes exact approvals, closed gates, revocation/expiry, same-chunk reauthorization, private-source changes, XLSX numeric IDs, preserved nonstandard phones, blocked identities, synthetic 110/2 service evidence, item rollback at every insert stage, resumable manual chunks, drift/no-overwrite checks, safe UI errors, independent pagination and non-UTC approval instants. Real PostgreSQL worker cases prove distinct backends/observed lock waits, identical and conflicting plans, the same approval raced twice, killed-worker rollback, and native-writer unique-key recovery.

Final validation (19 October 2026):

| Check | Result |
| --- | --- |
| Full isolated default regression suite | **1,659 passed, 2 expected registration skips, 45,261 assertions** |
| Focused A.2a backend/UI/races | **68 passed, 658 assertions**, no skips or PHPUnit issue events |
| Separate PostgreSQL race run | **5 passed, 101 assertions**, no skips |
| PHPStan / scoped Pint / asset build | Passed |

The full runner also reports two pre-existing redundant `use RuntimeException` warnings in `MeterReadingCorrectionServiceTest.php` and `MeterServiceTest.php`; these are not assertion failures and were not changed as part of this stage. The build's optional `fontaine` advisory is unchanged. No real browser E2E run is claimed. The full suite excludes the five append-only executor races by design; their separate explicit run is required, not a substitute for skipped coverage.

## Remaining execution risks and decisions

- **Real-environment execution remains disabled in this stage.** Promotion, exact target permission and a rehearsal are separate approvals, not a checkbox or environment change.
- Source-valid names/phones and exact numeric conversion do not independently prove real-world identity or recover earlier spreadsheet precision/leading-zero loss. Administrators must verify and approve source warnings and the target status policy.
- Name/phone matching is a review heuristic, not database identity uniqueness. Import advisory locks coordinate importers, but native customer edits/creation do not take those locks. Before a real migration, pause native identity maintenance or approve shared coordination. Legacy-ID uniqueness still protects native key races; different-ID name/phone races are not claimed impossible.
- The one-hour approval window, manual chunk size and single-administrator approval policy need operational acceptance. Expired partial work requires a new approved plan; successful rows resolve through their bindings.
- Per-row revalidation and database constraints do not turn a staged snapshot into a reservation. Source deletion/change, staff revocation, new conflicts or target drift can interrupt a partially completed run.
- Runtime/schema-owner privileges, clock synchronization, private source/key backups and restore procedures require deployment review. Database owners can bypass application controls; this is not a cryptographic signature or adversarial-database audit system.
- High-volume production timing, PHP/web timeouts and peak memory require a representative staging rehearsal. Bounded 5,000-row ingestion and 25-row manual chunks are not a promise of constant total processing time.
- A newly created held identity has no imported financial history. A displayed zero account balance is **not** a reconciled declaration that the customer owes nothing. Do not collect, bill or release holds before the separately approved cutover/finance workflow.
- Stage B meter/connection facts, duplicate-meter resolution, Stage C cutover/billing boundaries, opening-balance reconciliation and audited hold release remain excluded.

## Exact sequence for a separately approved first real import

1. Explicitly approve controlled real-execution promotion and **name the intended environment/database**. Prefer a new production database and a rehearsal, not repurposing fake development accounts.
2. Back up and prove restoration of that target, private source files and required encryption keys. Agree the source owner, native-identity maintenance freeze and intended customer status policy.
3. Review a separate application/forward-migration change promoting both closed gates for that specific target. A.2a cannot be enabled by an environment variable. Do not bypass guards, rename databases or disable audit triggers.
4. Apply only reviewed normal additive migrations to the approved target; never reset/reseed it. Verify actual connection identity and schema before allowing execution.
5. Obtain a new frozen authorized export, stage it privately, and prepare a new identity plan against that target. Review every identity diagnostic, numeric-ID/phone warning and service conflict. Do not assume the earlier 112 READY assessment still applies.
6. Review the immutable intended payload/status/hold and checksum/policy/plan hash. An active administrator types the exact hash, supplies the reason and acknowledges identity-only scope and warnings. Record that approval without executing yet.
7. Execute one explicit bounded chunk. Reconcile created/skipped/conflicting identities, generated customer numbers, exact legacy IDs and bindings; verify all new customers are held and that service/financial tables are unchanged.
8. Continue explicit chunks while authorization and approval remain valid. Reloading/resuming uses recorded outcomes. Investigate conflicts without merging/overwriting; prepare new plans where necessary. Do not delete successful audited customers to restart.
9. Reconcile final counts and bindings against approved rows. Preserve source and append-only evidence, then close the approved migration window and disable the promoted execution capability according to its separately approved procedure.
10. Stop with identities on hold. Obtain separate approval before Stage B, Stage C, finance or any hold release.

## Stage A.2a file inventory

New: `app/Imports/Customers/CustomerIdentityExecution.php`, `CustomerIdentityExecutionGate.php`, `CustomerIdentityPlanVerifier.php`; `app/Models/CustomerIdentityApproval.php`, `CustomerIdentityOutcome.php`; the `000002` migration; `tests/Unit/CustomerIdentityExecutionIntegrationTest.php`, `CustomerIdentityExecutionWorkspaceTest.php`, `CustomerIdentityExecutionPostgresTest.php`, `CustomerIdentityExecutionWorker.php`; this document.

Updated: `CustomerIdentityPlanning.php` (reuse read-only verifier), `CustomerIdentityBinding.php` (provenance typing and offset-preserving instant), `config/customer-imports.php`, the customer import SFC, `tests/TestCase.php`, the A.1 planning test's no-reset/trigger checks, `phpunit.xml`, `.github/workflows/tests.yml`, `CUSTOMER-IMPORT.md`, `FINANCIAL-SAFETY.md`, `TESTING.md`. Earlier approved A.1 changes remain in the same uncommitted working tree; they were not reverted or represented as newly written A.2a domain guards.

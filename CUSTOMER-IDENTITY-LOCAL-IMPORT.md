# Local customer identity import — Stage A.2b

## Current checkpoint — 23 October 2026

The owner-approved identity-only pilot and remainder have both been executed against local `belbur_aqua_dev` and reconciled. **All 112 source identities are imported and remain on migration hold. Service installation, billing/cutover, historical records, finances and hold release are not approved or implemented by this run.**

- Website target: Laravel `local`, PostgreSQL `belbur_aqua_dev`, `127.0.0.1:5432`, database OID `16384`.
- Customer count is **624**: the 512 original customers plus 112 imported identities. Exactly 112 are on `migration_hold=true`, with `ACTIVE` status; original customers were unchanged.
- Original preview remains one batch, 112 rows, **110 service DEFERRED / 2 CONFLICT**. The duplicate-meter conflicts remain for manual service review.
- The separately approved five-row pilot created five identities. The separately authenticated remainder permit covered all 112 plan items and completed in five explicit groups of at most 25: **107 CREATED, five authoritative IDENTICAL_RETRY, zero conflicts/skips/pending**. All 112 have authoritative bindings and audit outcomes.
- Final saved reconciliation `01a168f5-5b99-72c9-8b15-9aec526feac3` is **PASSED**. It reports 112 held, zero customer mismatches, zero unexpected original-customer changes and zero operational/financial table changes. An independent read-only check confirmed 624 customers, 112 distinct held/bound identities, valid generated numbers and zero connections, payments or adjustments linked to imported customers.
- A fresh full restore-verified private backup (`20261023T132241707965Z-c1e1b12ded5846028c21140040b0d5df.manifest.json`) preceded remainder authorization. The source workbook and customer information remain private and uncommitted.
- After final reconciliation the latest local authorization was **revoked** and `CUSTOMER_IDENTITY_IMPORT_ENABLED` returned to `false`; the execution gate is closed. Production remains hard-denied.
- The administrator workspace uses four tabs and restores validated batch/plan selections from the URL. Saved import evidence is immutable. Future stages require separate scope, verification and approval.

Developer phase/stage descriptions have been removed from the administrator workspace. It now gives concise identity-only guidance, migration-hold/billing restrictions and the actual current gate state. Detailed checksums are available under technical details; important safety warnings were not removed.

## Boundaries and modules

Production import processing remains PHP/Laravel. Python is operator-only backup/restore or offline workbook-analysis tooling; no new production dependency, queue, scheduled executor or service/financial writer was added.

| Module | Responsibility |
| --- | --- |
| `CustomerIdentityPlanning::draft()` | Verify the frozen original preview, read fresh target context and build the same would-be items/plan hash without inserts, files, sequences or reservations. Caller owns read-only transaction isolation. Returned identities are private data, not public API output. |
| `CustomerIdentityLocalEnvironment` | Exact local configuration plus writer-PDO target identity, active authorizer, fresh current environment grant, source checksum and exact pilot-selection authorization. |
| `CustomerImportBackupVerification` | Authenticate a private v2 backup manifest with the application key, verify freshness, restore attestations and the archive's actual bytes/hash. |
| `CustomerIdentityLocalImport` | Exact five-item pilot approval; separate remainder approval after passed pilot; serialized execution, preflight checks and durable reconciliation. |
| `CustomerIdentityExecution` | Existing normal `Customer` creation and number-generation mechanism, one atomic customer/binding/outcome/event transaction per identity; fresh authorization and uniqueness handling. Its old public execution method rejects local calls, including calls supplied a permit. The local entry must pass through controlled orchestration. |
| `CustomerIdentityImportSnapshot` | Verify exact source-to-customer/binding/outcome mappings, recorded generated numbers, mandatory holds, existing-customer contents and 19 operational/financial/tariff tables. |
| Import Livewire workspace | Thin active-admin-only review, exact selection/plan confirmation, manual chunks, counters and safety-check outcomes. No automatic continuation. |

There are no connection, meter, installation, reading, status-event, bill, payment, allocation, adjustment or balance-import operations in this workflow. Imported `ACTIVE` does not mean operational: **every imported customer retains `migration_hold=true`**, and the existing domain guards remain mandatory. `OpeningReading`, connection dates and arrears remain source evidence, never invented billing or accounting facts.

## Execution permissions and immutable evidence

Two independent permissions are necessary:

1. An operator authorizes the exact local database/cluster connection and source/pilot selection using a recent verified backup. The server flag must also be explicitly enabled.
2. An active administrator reviews and approves the exact saved immutable plan and its selected item IDs, supplies both confirmation hashes and a reason, and acknowledges the warnings, holds and excluded scope.

`customer-import:authorize-local` records/revokes **environment metadata only**. It never prepares or approves a plan and never executes an import. It requires an explicitly selected active administrator; do not nominate an arbitrary account on someone else's behalf. The browser's authenticated account records the actual plan approval.

- Environment authorizations expire within 24 hours. Selecting the latest authorization occurs before expiry/enabled filtering so a disabled/newer row does not fall back to an older grant.
- Plan approvals expire after 60 minutes; permit expiry cannot exceed the parent approval or environment authorization.
- A pilot contains **exactly five distinct READY, unbound identities**, not the executor's old default group of 25.
- A new remainder plan requires its own explicit approval, passed pilot receipt and the same five exact identity/payload mappings. It processes all source items, including five authoritative identical retries, without recreating those customers.
- Each item rechecks actual environment, active authorizer/approver/executor, expiry, source, conflicts and scope immediately before writing.
- Append-only tables reject UPDATE, DELETE and TRUNCATE. Initial INSERT proofs also validate ordered scalar/distinct IDs, exact selection hashes, membership, current authorization and genuine outcomes. Empty/malformed/arbitrary reconciliation reports do not constitute a passed pilot.
- Generated customer numbers are recorded in immutable bindings and checked exactly, not merely against a format.
- A finalized conflict, skip or FAILED reconciliation stops continuation. No customer is adopted, overwritten, merged or deleted to restart.

Successful item commits survive interruption. Resume only pending selected items under still-current authority; a killed in-flight item rolls back its customer, binding and outcome together. Session advisory locks serialize local chunks and are released on connection loss. An expired or revoked approval never resumes automatically. A partially completed pilot whose approval expires needs a separately reviewed recovery path; do not approve five additional customers or edit old evidence to work around it. A normal remainder can be replanned/reapproved with authoritative prior successes resolved as retries. Failed reconciliation is source-terminal under this version and requires investigation, not a blind new plan.

## Backup and database changes

Verified private artifacts:

```text
storage/app/private/customer-import-backups/
  20261023T115511256384Z-19d70b42d74a4d0f8762c0fc6bbf0fba.dump
  20261023T115511256384Z-19d70b42d74a4d0f8762c0fc6bbf0fba.manifest.json
```

- Completed: **2026-10-23 11:55:16 UTC**.
- Archive: 569,125 bytes; SHA256 `31f5b79b13ebfc773d91074e1c47ecee3ced47319d0f4aeedd6c2c2cac2c49df`.
- Fully restored into a **new Unix-socket-only PostgreSQL 18.6 cluster**, with a different system identifier from the website server.
- All 41 source table counts and streaming content hashes matched the restored database. Ownership/ACL restoration and a clean owned-server shutdown were verified.
- Constraint/trigger comparison retains raw hashes. PostgreSQL's demonstrated varchar-array-to-text CHECK round-trip spelling is compared using the narrow directional rule `pg18-check-varchar-literal-array-to-text/v2`; v2 additionally covers `ANY`/`ALL` arrays containing simple loopback-address and filename-sentinel literals required by the installed import constraints. It does not normalize general SQL, reverse rewrites, changed values/order, escaping, paths, collation, constraint metadata or triggers.
- Backup directory mode 0700; dump/manifest mode 0600. Dumps contain personal data and are not encrypted by the manifest HMAC. Preserve application/decryption keys separately and protect/off-machine-copy backups under an approved policy.

Before migration, `tests/Support/customer_identity_schema.php --check` independently authenticated the manifest/archive, verified actual server/database/role identity and matched all 36 live fingerprints against the backup.

The following **two pending** migrations were then applied normally inside one guarded outer transaction, with SHARE locks excluding original table writers and 5-second lock/60-second statement timeouts:

```text
2026_10_19_000002_create_customer_identity_execution
2026_10_20_000000_authorize_local_customer_identity_import
```

The preview and identity-planning migrations were already applied. **One new migration was added by A.2b** (`2026_10_20_000000...`): it creates local authorizations, scoped permits and reconciliation tables/proof functions, and a nullable generated-number field on bindings. It does not backfill/change customers or issue a grant. The existing pending execution migration adds approvals/outcomes. No database reset, truncate, seed or replacement occurred.

The approved target now has 41 tables. Only migration-history contents changed among the original tables; their exact original history was preserved and exactly the two expected rows were added. A separate post-commit READ ONLY check verified all **35 non-migration original tables byte-for-byte against the backup**. All five new evidence tables are empty.

The schema utility is deliberately tied to the authenticated **pre-A.2b 36-table/512-customer snapshot**, not a generic deployment/migration runner. After successful application, do not rerun it expecting that old inventory to match the new schema. New preparation needs a new reviewed baseline/procedure. Its optional evidence file attests pre-commit checks only; successful process exit and the independent post-commit evidence establish the actual application result.

## Fresh real-workbook rehearsal

The existing frozen workbook was inspected offline with `openpyxl` 3.1.5 and raw ZIP/XML/Decimal token checks, then with the same PHP reader/planning logic against a **REPEATABLE READ / READ ONLY** development transaction. No workbook, original preview evidence, plan, approval or customer was written.

- Source SHA256: `1b84ceb96c79ad175ad4e9a8aeb2e1dd2b38f670bb866c261637a147d549e9b6`.
- 21 worksheets in this frozen file; only `Customers` is assessed/importable here.
- Header row 3, actual rows 4–115: **112 identities**.
- Fresh target readiness: **112 READY / 0 REVIEW_REQUIRED / 0 BLOCKED**.
- All 112 raw numeric CustomerID tokens are exact 13-digit integers, stored in scientific notation. No float round trip or automatic identifier repair was used.
- All 112 names and phone strings match the retained source values. The unusual nine-digit phone at **row 42** remains unchanged.
- Duplicate meter assignments at **rows 25–26** remain manual service-review conflicts. No reassignment or merge occurred.
- Original service evidence remains **110 DEFERRED / 2 CONFLICT**, not restaged as identical previews.
- Source `active`/`disconnected` values are service status, not approval of a customer account status. Both ACTIVE and INACTIVE draft variants were rehearsed; neither is a saved executable plan or an approved choice.

Private post-schema review evidence:

```text
storage/app/private/customer-import-reviews/
  20261020T023155Z-81d2b0a6f0.html
  20261020T023155Z-81d2b0a6f0.json
  20261020T023152Z-1022b92d93.post-schema.json
```

The HTML contains the five exact proposed identities; open it locally, never serve it publicly or commit it. The JSON contains only metadata/counts/hashes. The original reference folder is now excluded by the shared `.gitignore`, in addition to the private storage rules. No customer rows, source workbook, backup, application key or credentials were added to Git.

## Approved pilot record and remaining execution sequence

Steps 1–10 below document the completed five-identity pilot and separately approved remainder workflow on 23 October 2026. They are a historical audit checklist, not instructions to run the import again.

1. Review the private five-row artifact and original admin preview. Proposed pilot: **source rows 4, 5, 6, 7 and 8**. It excludes the unusual phone and duplicate-meter rows.
2. Obtain the owner's explicit confirmation of these rows, `belbur_aqua_dev` only, identity-only scope, retained holds and **ACTIVE or INACTIVE** as the intended customer status. Do not derive the choice from source service status.
3. Agree a quiet window: pause native customer/service/financial maintenance and relevant jobs. Recheck target, backup freshness/availability and source/target conflicts; make another restore-verified backup if the old one is stale or the baseline changed.
4. Using the intended active administrator's authenticated workspace, select the original preview and prepare/review a new immutable plan with the confirmed account status. Select exactly the five source rows. The resulting real run-item IDs establish the executable selection hash; rehearsal hashes are not approval tokens.
5. A trusted operator explicitly records an environment authorization bound to that source/selection and verified backup using `customer-import:authorize-local`, then enables `CUSTOMER_IDENTITY_IMPORT_ENABLED` **only on this local environment**. Do not enable production, change database names or use testing flags to bypass the gate. Review configuration-cache handling without changing unrelated environments.
6. The active administrator explicitly approves the exact saved plan and five-item selection in the workspace, including hashes/reason/acknowledgment. Neither the environment grant nor the owner's chat confirmation substitutes for this approval.
7. Execute only the five-item pilot, then reconcile immediately. Expected: **512 → 517 customers**, exactly five CREATED outcomes/bindings, normal generated `CUS-XXXXXXXX` numbers, exact legacy IDs/names/phones/status, five holds and **zero** service/financial changes. No remainder scope is approved implicitly.
8. If anything fails reconciliation, stop. Preserve completed customers/evidence, leave holds intact and investigate. Do not delete/reset/reassign to force a passing result.
9. Present actual pilot reconciliation and request the owner's **separate approval for the remainder**. Only then prepare a new plan and administrator-approved remainder scope. Initially expect 107 new identities plus five authoritative retries; determine actual results from evidence, not that expectation.
10. Process explicit groups of up to 25 with progress and checks; preserve prior commits across interruptions. After final reconciliation, revoke local authorization/turn the flag off, retain source/audit evidence, and stop with all imported identities held.

Final evidence confirms 624 customers: 512 original customers plus all 112 imported identities. The original customers were not replaced.

## Validation

All database tests used synthetic data in disposable clusters, never the website/persistent test database. The local-path tests create a **new database also named `belbur_aqua_dev` only inside the runner-owned cluster**, with actual data-directory/OID/ephemeral-port checks and normal migrations. Their same-name database is not the website database.

| Check | Actual result |
| --- | --- |
| Final full isolated default suite after migration-replay regression | **1,992 passed; 2 expected registration skips; 53,557 assertions** |
| Full ordinary CI-style schema-refresh lifecycle, local PostgreSQL 18.6 | **1,956 passed; 38 expected skips; 52,855 assertions; table rebuild verified** |
| Fail-fast migration/environment preflight | **71 passed; no skips or warnings** |
| Full local translated-endpoint/table-refresh verification after networking-test corrections | **1,960 passed; 38 expected skips; 52,880 assertions** |
| Separate original executor PostgreSQL races | **5 passed; 101 assertions; no skips or issue events** |
| Committed local PostgreSQL interruption/native-writer races | **3 passed; 519 assertions** |
| Backup manifest/fingerprint focused suite | **216 passed; 6,447 assertions; no issue events** |
| Python isolated-runner safety tests | **48 passed** |
| Pure Python backup tests | **62 passed** |
| Real Chromium browser suite | **9 passed; no skips, flaky results or failures; fixture cleanup verified** |
| PHPStan / full Pint / `git diff --check` | Passed |
| Frontend asset build / Composer validation and platform requirements | Passed |
| Live pre/post schema checks and read-only workbook rehearsal | Passed; no real import |

The CI replay fix changes all 12 newly introduced PostgreSQL helper definitions to `CREATE OR REPLACE FUNCTION`, preserving signatures, bodies, OIDs and safeguards when Laravel's table-only refresh leaves functions behind. `CustomerIdentityMigrationReplayTest.php` reproduced the duplicate-function error before this change and now checks replay/data/proof preservation in both definition groups. No website migration, database reset or real import was needed for the fix. See `TESTING.md` for the difference between ordinary CI refresh and prepared-schema reuse; a passing isolated run alone previously missed that difference. Direct inspection of hosted PostgreSQL 17 run `39371106319` at commit `a1c0920` confirmed that duplicate-function errors were gone, but exposed 38 different failures from a Docker client/server endpoint assumption in SQL-evidence/fingerprint tests. Those tests are now separated/corrected without changing the runtime gate: actual non-loopback local SQL proofs run in the required isolated step, read-only COPY identity verification permits translated endpoints, and four negative shared-service tests continue proving that remote addresses cannot authorize local import. The preflight now fails fast on migration and environment checks. Local translated-address/port verification passed; Docker was not running locally, and the new hosted PostgreSQL 17 result still requires a push/rerun. No protection, plan or repository visibility settings were changed.

The final default suite includes the local transactional tests in the owned runner; committed race classes are deliberately excluded from default discovery and run separately. CI now explicitly runs both local-path safeguards and committed local races so shared-service skips cannot masquerade as local coverage.

The full run reports two pre-existing redundant `use RuntimeException` warnings in `MeterReadingCorrectionServiceTest.php` and `MeterServiceTest.php`. They are not assertion failures, but `--fail-on-warning` still treats them as failures. Two registration tests skip because Fortify registration is disabled. The subsequent comprehensive verification ran all nine real Chromium tests in another owned disposable checkout/cluster, including three new import-workspace cases. The asset build reports the existing optional `fontaine` fallback advisory. No production-load, mobile-browser or cross-browser performance run is claimed.

Browser coverage in `tests/Browser/customer-import.spec.js` verifies real administrator `wire:navigate` access and simplified notices, absent execution controls while locked, the header-only CSV download through Livewire, and guest rejection. It does not stage real data, create import audit evidence or execute imports. The full browser suite also covers login, repeated directory filtering/scrolling, critical admin/account navigation and signed service-fee payment retries. Browser fixtures/authentication files were cleaned, owned clusters shut down cleanly and the original website environment was never used for synthetic writes.

The existing composite-FK test now accepts PostgreSQL's specific RESTRICT SQLSTATE (`23001`) or general FK SQLSTATE (`23503`), and additionally verifies the exact composite constraint name. No constraint was relaxed.

## Remaining risks and decisions

- The owner confirmed ACTIVE status and pilot rows 4–8; an active administrator separately approved the pilot and remainder. Numeric conversion/source validity does not independently prove real-world identity or leading zeros before this frozen export.
- Native writers do not all participate in import advisory locks. Legacy-ID uniqueness prevents duplicate IDs; name/phone races with a different ID are not promised impossible. A quiet migration window is required. Conservative global fingerprints deliberately stop continuation even for unrelated legitimate native changes during that window.
- Long processing, expired/revoked authority, stale source files, clock changes or network/process loss can interrupt a run. Do not automatically renew approvals or discard successful evidence. A failed reconciliation blocks this source cohort under the current policy.
- PHP/global snapshot timing and memory at the 5,000-row ceiling need representative staging measurements before scaling. The 112-row synthetic test/rehearsal is not a high-volume throughput guarantee.
- Backup signature authenticity relies on a trusted operator and protected application key. Private file attestation does not defend against a malicious same-UID/root operator or a database owner deliberately disabling constraints. Backups need an approved retention/off-machine policy.
- A held customer's displayed zero account balance is not a declaration that the customer has no historical debt. Do not bill, collect, import arrears or release holds before separately approved service/cutover/accounting work.
- Stage B, Stage C, financial migration and hold release remain out of scope.

## Changed-file inventory

New runtime files: `app/Imports/Customers/CustomerIdentityImportSnapshot.php`, `CustomerIdentityLocalEnvironment.php`, `CustomerIdentityLocalImport.php`, `CustomerImportBackupVerification.php`; `app/Models/CustomerIdentityLocalAuthorization.php`, `CustomerIdentityPermit.php`, `CustomerIdentityReconciliation.php`; the `2026_10_20_000000...` migration.

Updated runtime/configuration: existing identity execution/gate/planning services, `CustomerIdentityBinding`, concise `Customer`/`CustomerMigrationHold` messages, the import SFC, seven operational views containing that message, `config/customer-imports.php`, `routes/console.php`. Existing domain migration-hold behavior was preserved.

New testing/operator files: `tests/Unit/CustomerIdentityLocalImportTest.php`, `CustomerIdentityLocalEvidenceTest.php`, `CustomerIdentityLocalPostgresTest.php`, `CustomerIdentityLocalWorker.php`, `CustomerIdentityPilotWorkspaceTest.php`, `CustomerImportBackupVerificationTest.php`, `CustomerImportDatabaseFingerprintTest.php`, `CustomerIdentityMigrationReplayTest.php`, `CustomerIdentityEnvironmentBoundaryTest.php`; `tests/Feature/CustomerIdentityRehearsalTest.php`; `tests/Browser/customer-import.spec.js`; `tests/Support/CustomerIdentityOwnedLocalDatabase.php`, `CustomerImportDatabaseFingerprint.php`, `customer_identity_schema.php`, `customer_import_backup_tests.py`.

Updated testing/operator/configuration: existing `tests/Support/customer_import_backup.py` and `customer_import_backup_config.php`; focused planning/hold assertions; `phpunit.xml`, `.github/workflows/tests.yml`, `.gitignore`. Documentation: this file, `CUSTOMER-IMPORT.md`, `CUSTOMER-IDENTITY-EXECUTION.md`, `TESTING.md`. Private evidence and temporary operator/analysis scripts are ignored and contain no committed customer data. No Git commit or branch was created.

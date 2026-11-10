# Customer import

## Current flow (November 2026): Upload → Review → Import

**Customer Management → Import customers** (`/admin/customers/import`, active `ADMIN` only):

1. **Upload** an `.xlsx` (sheet `Customers`) or `.csv` (template columns, headers on row 1 or 3). Parsing/validation reuses the bounded readers and `CustomerImportNormalizer` described below.
2. **Review**: `CustomerImporter::plan()` classifies every row against the *live* database — **New customer**, **Add connection** (customer already exists by `CustomerID` but has no connection), or **Skip** with a reason. Upload-time database checks stored on preview rows are ignored and re-checked.
3. **Import**: `CustomerImporter::import()` re-plans, then executes each row in its own transaction through the same services as the manual screens (`CustomerConnectionLifecycleService::saveCustomer()` / `createConnectionWithMeter()`, `ConnectionStatusService::disconnect()` for `DISCONNECTED` rows). Outcomes are recorded per row in `customer_import_results` and shown on the page.

Rules:

- Customers are matched on the unique `legacy_customer_id` (`CustomerID`), so **re-running a file is safe**: existing customers are skipped or only receive a missing connection. A Postgres advisory lock stops two imports of the same upload running at once.
- A row gets a connection + meter + installation (initial reading = `OpeningReading`) when it has a meter number, `ConnectionDate` and `OpeningReading`, and the meter is not already registered or repeated in the file. Otherwise the customer is still created and the note says why the connection was not.
- Rows with validation errors or a repeated `CustomerID` are skipped. A row whose name + phone match a manually added customer (no `CustomerID`) is skipped to avoid duplicate accounts.
- `OpeningArrears` is **not imported**; record opening balances separately (`OPENING_BALANCE` adjustment) once reconciled. Past disconnection/reconnection dates on active rows are not imported as history.
- Imported customers are ordinary customers. The one-way `migration_hold` was retired by `2026_11_11_000000_release_customer_migration_holds` (drops the no-release trigger and clears existing holds; the column and guard remain but nothing sets it).

The earlier staged identity/service/financial workspace is kept as the unrouted component `admin.customers.import-customers-legacy`, with its classes and append-only evidence tables untouched. The sections below describe that earlier design and are retained as history.

---

# Earlier design — preview, identity planning and controlled identity execution

The upload/preview and immutable identity-planning workflows write only private source files and audit evidence. The identity-only executor now supports separately authorized **local `belbur_aqua_dev` execution**, an exact five-customer pilot, explicit administrator approvals and reconciliation. Its local flag/grant remain off at the pre-import confirmation checkpoint; **no real identities have been imported**. Production is hard-denied. Service/financial imports and migration-hold release remain unavailable. See [CUSTOMER-IDENTITY-LOCAL-IMPORT.md](CUSTOMER-IDENTITY-LOCAL-IMPORT.md) for the current implementation, verified migrations/backup, tests and first-pilot procedure; `CUSTOMER-IDENTITY-EXECUTION.md` preserves the earlier A.2a delivery design.

## Modules and workspace

- `App\Imports\Customers\Readers`: bounded CSV/XLSX reading, archive/XML safety checks, canonical headers and source cell types.
- `App\Imports\Customers\CustomerImportNormalizer`: exact-string normalization, validation diagnostics and operational/financial holds; no domain writes.
- `App\Imports\Customers\CustomerImportPreview`: authoritative upload validation, fresh authorization, current-database conflict checks, policy-bound fingerprints and preview audit persistence.
- `App\Models\CustomerImportBatch` / `CustomerImportRow`: `customer_import_batches` / `customer_import_rows`; not operational customer tables.
- `App\Imports\Customers\CustomerIdentityReadiness`: pure identity-only classification from source evidence and supplied target snapshots; never writes to a database.
- `App\Imports\Customers\CustomerIdentityPlanning`: verifies Phase 1 evidence, checks current target conflicts in batches and atomically persists a disabled identity plan, encrypted items and an audit event.
- `App\Support\CustomerMigrationHold`: domain-level account-wide safety guard; see `MIGRATION-HOLD-AUDIT.md` for all protected/allowed operations and the future release design.

Open **Customer Management → Import customers**, or the adjacent overview shortcut. The GET route is `/admin/customers/import`, named `admin.customers.import`. Only active `ADMIN` users are authorized: persistent middleware protects Livewire requests, and fresh persisted-user checks protect component boot and actions, including direct component access and mid-session revocation.

The UI retains a locked selected batch UUID, not a reactive batch/row payload. It shows the latest 10 batch metadata records across administrators and loads saved rows server-side, 25 per page, with category filters, all diagnostics and escaped source-versus-normalized evidence. The only download is the administrator-only **blank CSV template**, never a source, row-evidence or summary export.

## Deployment and private storage

An authorized deployment administrator must first install the committed dependencies with `composer install`, then apply **normal additive migrations** through the approved deployment process (`php artisan migrate --force` for production). Do not use database resets, `migrate:fresh` or truncation. Production reading uses PHP; **Python is not required**.

Use the dedicated local filesystem disk `customer-imports`, rooted at `storage/app/private/customer-imports`, with private visibility and `serve => false`. Local directories must use **0700**, files **0600**, and ownership must permit only the intended application/deployment account. Never expose this directory through a public symlink, static serving or a download route.

`config/livewire.php` also pins **temporary uploads and their original-filename metadata** to `customer-imports/livewire-tmp`, regardless of `filesystems.default` (even `public`). The real signed upload POST requires `web`, `auth`, fresh `role:ADMIN` authorization and `throttle:30,1`; possessing a signed URL does not bypass guest, role or active-account checks. Upload URLs expire after five minutes, and temporary validation permits only `.csv`/`.xlsx` files of at most 5120 KiB; the preview service remains authoritative for source format and content. Temporary-file browser previews are disabled.

After staging retains its independent audit source, the component deletes the temporary payload **and its `.json` metadata sidecar** before resetting the upload. Livewire's opportunistic cleanup of temporary uploads older than 24 hours remains enabled; it is not an audit-retention purge. Customer import is currently the application's only Livewire upload feature, so this restriction is global. Review authorization explicitly before adding other upload workflows.

Source values, cell types and normalized row evidence are encrypted in the database by the application. Frozen workbook files are not application-encrypted; protect their filesystem/volume and backups. Audit metadata such as filenames and indexed legacy IDs is not encrypted. Protect `APP_KEY` and required previous decryption keys; rotation needs a reviewed re-encryption/compatibility plan. Retain keys needed to restore retained backups, and test recovery before retiring keys. Secure the database, private-file backups and separately controlled key backups; row encryption does not replace filesystem/volume protection.

There is **no automatic purge** of retained source files or audit evidence. Migration rollback refuses to drop nonempty preview audit tables. Administrators must own a retention and reviewed deletion policy covering files, database evidence and backups. Keep real customer reference workbooks, exports and evidence out of Git. The shared `.gitignore` now excludes `/import-reference/`; private application storage and test-run artifacts are also ignored. `.git/info/exclude` alone is **local to one clone**, and no ignore rule untracks files already in history. Use synthetic fixtures only.

## Accepted sources and limits

- `.xlsx`: the exact `Customers` worksheet; headers at row **1 or 3**. Other worksheets are not imported.
- `.csv`: **UTF-8, comma-separated**, headers at row **1 or 3**; quoted fields are supported. CSV fields remain text.
- Header names are case-sensitive canonical names; order may vary. `CustomerID` and `Name` are required columns and required identity values. The other 13 columns are optional. Unknown/duplicate headers are rejected. The optional `FormLabel` helper (including the original `FormLabel (used by Form + script — do not edit)` header) is ignored, not an import field; blank/helper-only rows are skipped.

The 15 canonical fields are:

```text
CustomerID,Name,Phone,MeterNo,Zone,Address,ConnectionDate,OpeningReading,OpeningArrears,Status,DisconnectedDate,DisconnectedReason,ReconnectedDate,DisconnectedBy,DisconnectedNote
```

Formulas and source-cell errors are not trusted, including cached formula results. Malformed, unsupported or unsafe sources must be corrected rather than relaxed into acceptance.

Default safety ceilings (`customer-imports` configuration and archive safeguards):

| Limit | Default |
| --- | --- |
| Uploaded file | 5 MiB (5120 KiB) |
| Customer records | 5,000 |
| Scanned customer-sheet rows | 10,000 |
| Customer-sheet columns | 32 |
| ZIP entries | 512 |
| Expanded XLSX archive | 32 MiB |
| Text per cell | 4,096 characters |
| ZIP expansion ratio | 200:1 |

Unrelated worksheets do not consume customer row/column limits. Separate XML depth, node, metadata and memory budgets bound package-wide inspection. The service/reader limits are authoritative, not the browser's file picker. Previewing is synchronous and bounded; no queue worker is needed. Host PHP/web-server upload limits must also permit the advertised file size (`upload_max_filesize` at least 5 MiB and `post_max_size` larger than the full multipart request). No host PHP settings are changed by this feature.

## Normalization and readiness

- `CustomerID`, `MeterNo` and `Phone` are identifiers, not arithmetic values. Text identifiers preserve exact characters and leading zeroes: **no automatic trimming, padding or repair**. Identifier whitespace/scientific-notation text produces diagnostics rather than guessed corrections.
- Numeric XLSX identifiers must represent exact nonnegative integers of **at most 15 digits**. Raw XML decimal/scientific tokens are interpreted losslessly, without a binary floating-point round trip; this cannot recover precision already lost in the source workbook. Numeric phone cells are blocked because original leading zeroes cannot be established.
- Dates must resolve to unambiguous ISO calendar dates (`YYYY-MM-DD`). Historical connection/disconnection/reconnection values remain staged evidence, not proof of physical installation dates, event history or a billing baseline. Source connection status does not set customer status.
- A source address of `0` remains operational evidence requiring review/deferment, not an automatically verified address or silently invented replacement.
- `OpeningReading` and `OpeningArrears` remain **unverified source evidence**. No installation/billing baseline, opening balance, debt, credit, fee, payment or allocation is established. No monetary totals are imported or approved.

Most workbook rows are **DEFERRED** because service fields do not establish verified physical facts or a cutover baseline.

| Category | Meaning |
| --- | --- |
| `READY` | Staged identity only; **not runnable** and not an approval to import. |
| `DEFERRED` | Operational/baseline evidence needs independent verification. |
| `CONFLICT` | Validation, source duplication or existing-database conflict needs review; no overwrite. |
| `IDENTICAL_RETRY` | A previous identical **preview**, **not already imported**. |

Retries still perform fresh database conflict checks; previous preview identity is not a bypass. Failed batches remain auditable with generic failure messaging, not raw upload/SQL exceptions.

## Audit semantics

Batches capture the actor, source filename/type and checksum, policy version, status and row counts. Rows retain source row numbers, policy-bound fingerprints/hashes, encrypted source/normalized evidence and diagnostics. The captured validation timestamp identifies when these checks were made.

**A checksum, policy-bound hash and validation timestamp describe a snapshot, not a reservation.** They do not lock customer identities/meters, guarantee future readiness, or authorize later execution. Database state may change after preview; any future execution design must revalidate it.

## Testing and remaining scope

Use **only a dedicated disposable test database**, never the website's database or valuable development data. Feature/full tests may reset their test database. Run database suites sequentially; do not run overlapping or parallel database tests. Tests use synthetic data and counts; actual customer references, PII and monetary values are unnecessary.

Targeted suites and the full integration suite:

```sh
php artisan test --filter='CustomerImport(Reader|Normalizer)Test'
php artisan test --filter='CustomerImport(Preview|Workspace)Test'
php artisan test
```

Stage A.2b implements tightly scoped local identity execution with the real pilot still awaiting explicit confirmation. See the local-import document for its separate environment and administrator gates. Stage B service migration and Stage C billing enablement require separate approval. Service migration still requires verified physical meter/installation facts and baseline dates/readings, a stable connection identity/key, explicit readiness and cutover rules, and conflict revalidation. Accounting/cutover reconciliation and financial migration require separate approval and design. **Finance remains disabled; neither Phase 1 nor A.1 provides a mechanism to import balances or execute financial migration.**

## Stage A.1 — independent identity readiness

Select a saved preview batch, explicitly choose a **proposed** customer status (ACTIVE or INACTIVE), then use **Prepare identity plan**. This does not create customers or change their status. Every proposed future payload includes `migration_hold=true`; source connection Status never determines customer account status. Reviewing an old plan does not change that plan or apply the current status selection.

| Identity state | Meaning |
| --- | --- |
| `READY` | Identity evidence is valid and current target checks found no conflict. Data eligibility only; not approval or permission to execute. |
| `REVIEW_REQUIRED` | Target has a possible case-folded-name/exact-phone match, a matching prior binding, or target checks have not been performed. No automatic adoption or merge. |
| `BLOCKED` | Invalid identity, repeated canonical source ID, existing unbound legacy ID, inconsistent binding or current target drift. All duplicate-ID source occurrences are retained for review. |

Only CustomerID, Name and Phone affect the identity fingerprint. Meter assignments, service status/dates, historical OpeningReading and OpeningArrears cannot poison or authorize identity readiness. Phone is optional; shared phones do not merge or block otherwise unrelated identities. Full Unicode name case folding is consistent between the classifier and the bounded target lookup. Target phone candidates are indexed and bounded; an excessive context requires manual review rather than silently truncating matches.

The workspace shows identity readiness alongside the **unchanged original Phase 1 service snapshot category**, proposed status/hold, and locked billing. Identity items have separate 25-row pagination. The selected plan is a locked UUID scoped to the selected batch, with the latest 10 plan metadata records available for review. Neither source payloads nor an approval/execution flag are browser-authoritative.

### Evidence and retry semantics

Before planning, the service reloads the original preview and verifies its supported policy, private generated path, original file checksum, worksheet/header, exact retained raw values/cell types, row fingerprints, category summary and original manifest. It verifies rather than reclassifies dated Phase 1 service evidence. The Phase 1 v1 manifest verifier reconstructs its original issue-key serialization, including the differently ordered IDENTICAL_PREVIEW diagnostic; no existing manifest or row is rewritten.

- **Identity fingerprint:** namespace + identity policy + canonical CustomerID/Name/Phone. Independent of service fields and proposed account status.
- **Payload hash:** identity policy + intended identity/status/hold payload. A different explicit status changes this hash, not the source identity fingerprint.
- **Operation key:** stable source namespace + exact canonical legacy ID, independent of file, row and payload. Missing/unbounded IDs have no executable key. No key executes anything in A.1.
- **Plan hash:** deterministic content hash binding source checksum/manifest, identity policy, proposed status, source-row references, classified items and diagnostics. Repeated planning of unchanged evidence/target conditions creates a new audit run with the same plan hash; prior evidence is never replaced.

Initial fresh administrator authorization occurs before validation. The final fresh actor check holds FOR SHARE while the run, bounded item inserts and audit event commit together. Failure rolls back the entire new plan; prior plans, Phase 1 rows and frozen sources are left untouched. No operational domain writer, queue job or binding insertion is called.

Target checks describe observations at plan time, **not reservations or an execution-safe transaction snapshot**. A later separately approved executor must revalidate the source, policy, authorization, binding/legacy uniqueness and current target under appropriate locks. A matching binding is not permission to create another customer or restore an edited identity. No-overwrite remains mandatory.

### Additive schema and deployment boundary

`database/migrations/2026_10_19_000001_create_customer_identity_plans.php` adds:

- `customers.migration_hold NOT NULL DEFAULT false` and a phone-lookup index, plus a structural composite index on Phase 1 rows; no source evidence or domain history is rewritten.
- `customer_import_runs`: immutable actor/source/policy/status/checksum/manifest/plan hash and identity counts; database checks require IDENTITY / PLANNED, execution disabled and target checks recorded.
- `customer_import_run_items`: encrypted intended identity payload, source references, readiness/issues, identity/payload hashes, stable operation key and original service category; execution state is constrained to NOT_ENABLED.
- `customer_identity_bindings`: reserved successful-import provenance with unique source identity, operation key and target customer, but **insertion is database-disabled in A.1**. A separately approved A.2 forward migration/executor must explicitly enable and constrain its use.
- `customer_import_events`: append-only actor-linked planning events with counts/hashes, not customer PII or private paths.

Composite foreign keys enforce run/batch and source-row/batch ownership, and audit references restrict deletion. READY operation keys are unique within a plan; blocked duplicate rows remain reviewable. Models reject normal audit updates/deletes; PostgreSQL triggers also reject raw updates, deletes and truncation. Rollback refuses to remove nonempty planning evidence or migration protection while held customers exist.

The A.1 migration is now installed on the approved website development database. A.2b also applied the pending execution migration and new local-authorization migration after backup/restore verification and exact native-data fingerprints; see `CUSTOMER-IDENTITY-LOCAL-IMPORT.md` for actual deployment evidence. Confirm target, backup/restore and the deployment window before applying migrations elsewhere. The indexes/DDL can block writers; rehearse in staging. Serve this code only after its approved additive migration. Never use a database reset to deploy it. Production runtime roles should not own the schema or retain DROP/ALTER/TRUNCATE privileges; triggers are not protection against a database owner deliberately disabling them.

A.1 cannot clear an existing hold through ORM or raw UPDATE. See `MIGRATION-HOLD-AUDIT.md` for account-wide finance versus per-connection billing readiness, legitimate disconnected services, zero/multiple connections and the proposed audited release conditions. These are future design prerequisites, not implemented release behavior.

### Existing workbook assessment — 19 October 2026

The frozen local reference was reassessed read-only using the **same PHP source reader and identity classifier used by production planning**, without staging a real-data batch, creating a plan, booting Laravel or applying a development migration.

- Checksum: `1b84ceb96c79ad175ad4e9a8aeb2e1dd2b38f670bb866c261637a147d549e9b6`.
- Customers header row 3; **112 actual records**, rows 4–115.
- **Source-only:** 112 source-valid identities, 0 blocked. Without target checks the public classification is deliberately 112 REVIEW_REQUIRED / 0 READY, not 112 creation-ready customers.
- **Verified local development target:** REPEATABLE READ / READ ONLY on `belbur_aqua_dev`, with 512 existing customers and no identity-binding table yet: **112 READY, 0 REVIEW_REQUIRED, 0 BLOCKED**. This is not a production-target check or a reservation.
- **Warnings:** exact numeric-ID conversion on 112 rows; one preserved nine-digit phone at source row 42. No identifier or phone was automatically padded or repaired. Exact source tokens cannot prove that earlier spreadsheet edits never lost leading zeroes.
- Original Phase 1 service snapshot: **110 DEFERRED / 2 CONFLICT**. Duplicate meter source rows **25–26 remain manual service-review conflicts**, even though their distinct customer identities are eligible for planning. No meter was merged or reassigned.

This report contains only counts, source-row references and the checksum, not customer identities or financial amounts. The real workbook remains local/ignored; tests contain synthetic fixtures only. Refresh the frozen export and repeat all checks for the actual deployment target and cutover.

### Stage A.1 validation and remaining approvals

- Combined identity/readiness/planning/workspace/hold and Phase 1 regressions: **664 passed, 5,611 assertions**.
- Full PHP suite: **1,596 passed, 2 expected registration skips, 44,702 assertions**.
- PHPStan passed, scoped Pint passed, asset build passed. No new production dependency or Python runtime was added.
- No browser E2E run is claimed for this stage.

Remaining decisions: approval of A.2 identity execution and its transaction/recovery contract; final proposed customer-status policy; stable connection keys and verified service/meter facts; cutover/billing boundaries; separately approved accounting reconciliation; explicit hold-release/billing-readiness authorization and any independent-approver requirement. Existing A.1 plans must remain immutable even when execution is later designed—record results/retries/recovery as separate append-only evidence. **A.1 remains immutable historical planning evidence. A.2a has since been implemented with real execution disabled; see `CUSTOMER-IDENTITY-EXECUTION.md`.**

### Stage A.1 changed-file inventory

New files:

```text
app/Imports/Customers/Concerns/ImmutableImportPlan.php
app/Imports/Customers/CustomerIdentityPlanning.php
app/Imports/Customers/CustomerIdentityReadiness.php
app/Models/CustomerIdentityBinding.php
app/Models/CustomerImportEvent.php
app/Models/CustomerImportRun.php
app/Models/CustomerImportRunItem.php
app/Support/CustomerMigrationHold.php
database/migrations/2026_10_19_000001_create_customer_identity_plans.php
tests/Feature/CustomerIdentityPlanningTest.php
tests/Feature/CustomerIdentityWorkspaceTest.php
tests/Feature/CustomerMigrationHoldTest.php
tests/Feature/CustomerMigrationHoldUiTest.php
tests/Unit/CustomerIdentityReadinessTest.php
MIGRATION-HOLD-AUDIT.md
```

Updated files:

```text
app/Models/Customer.php
app/Services/AccountAdjustmentService.php
app/Services/BillingService.php
app/Services/CustomerConnectionLifecycleService.php
app/Services/MeterReadingCorrectionService.php
app/Services/MeterService.php
app/Services/PaymentService.php
app/Services/ReadingService.php
app/Services/ReconnectionService.php
app/Services/ServiceFeeService.php
resources/views/components/admin/billing/⚡record-account-adjustment.blade.php
resources/views/components/admin/customers/⚡customer-connections.blade.php
resources/views/components/admin/customers/⚡import-customers.blade.php
resources/views/components/admin/customers/⚡manage-customers.blade.php
resources/views/components/admin/customers/⚡replace-meter.blade.php
resources/views/components/admin/payments/⚡record-payment.blade.php
resources/views/components/admin/readings/⚡correct-reading.blade.php
resources/views/components/admin/service-management/⚡new-service-fees.blade.php
resources/views/components/admin/service-management/⚡reconnections.blade.php
resources/views/components/meter-readings/⚡record-reading.blade.php
CUSTOMER-IMPORT.md
FINANCIAL-SAFETY.md
```

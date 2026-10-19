# Customer import — Phase 1 preview only

Phase 1 uploads, validates and stages an immutable customer preview. It writes **only preview audit records and private source files**. It does not execute an import, overwrite existing records, or create/change customers, connections, meters, installations, readings, status events or financial records. There is no executor, confirmation-to-import action, background import job or financial import feature.

## Modules and workspace

- `App\Imports\Customers\Readers`: bounded CSV/XLSX reading, archive/XML safety checks, canonical headers and source cell types.
- `App\Imports\Customers\CustomerImportNormalizer`: exact-string normalization, validation diagnostics and operational/financial holds; no domain writes.
- `App\Imports\Customers\CustomerImportPreview`: authoritative upload validation, fresh authorization, current-database conflict checks, policy-bound fingerprints and preview audit persistence.
- `App\Models\CustomerImportBatch` / `CustomerImportRow`: `customer_import_batches` / `customer_import_rows`; not operational customer tables.

Open **Customer Management → Import customers**, or the adjacent overview shortcut. The GET route is `/admin/customers/import`, named `admin.customers.import`. Only active `ADMIN` users are authorized: persistent middleware protects Livewire requests, and fresh persisted-user checks protect component boot and actions, including direct component access and mid-session revocation.

The UI retains a locked selected batch UUID, not a reactive batch/row payload. It shows the latest 10 batch metadata records across administrators and loads saved rows server-side, 25 per page, with category filters, all diagnostics and escaped source-versus-normalized evidence. The only download is the administrator-only **blank CSV template**, never a source, row-evidence or summary export.

## Deployment and private storage

An authorized deployment administrator must first install the committed dependencies with `composer install`, then apply **normal additive migrations** through the approved deployment process (`php artisan migrate --force` for production). Do not use database resets, `migrate:fresh` or truncation. Production reading uses PHP; **Python is not required**.

Use the dedicated local filesystem disk `customer-imports`, rooted at `storage/app/private/customer-imports`, with private visibility and `serve => false`. Local directories must use **0700**, files **0600**, and ownership must permit only the intended application/deployment account. Never expose this directory through a public symlink, static serving or a download route.

`config/livewire.php` also pins **temporary uploads and their original-filename metadata** to `customer-imports/livewire-tmp`, regardless of `filesystems.default` (even `public`). The real signed upload POST requires `web`, `auth`, fresh `role:ADMIN` authorization and `throttle:30,1`; possessing a signed URL does not bypass guest, role or active-account checks. Upload URLs expire after five minutes, and temporary validation permits only `.csv`/`.xlsx` files of at most 5120 KiB; the preview service remains authoritative for source format and content. Temporary-file browser previews are disabled.

After staging retains its independent audit source, the component deletes the temporary payload **and its `.json` metadata sidecar** before resetting the upload. Livewire's opportunistic cleanup of temporary uploads older than 24 hours remains enabled; it is not an audit-retention purge. Customer import is currently the application's only Livewire upload feature, so this restriction is global. Review authorization explicitly before adding other upload workflows.

Source values, cell types and normalized row evidence are encrypted in the database by the application. Frozen workbook files are not application-encrypted; protect their filesystem/volume and backups. Audit metadata such as filenames and indexed legacy IDs is not encrypted. Protect `APP_KEY` and required previous decryption keys; rotation needs a reviewed re-encryption/compatibility plan. Retain keys needed to restore retained backups, and test recovery before retiring keys. Secure the database, private-file backups and separately controlled key backups; row encryption does not replace filesystem/volume protection.

There is **no automatic purge** of retained source files or audit evidence. Migration rollback refuses to drop nonempty preview audit tables. Administrators must own a retention and reviewed deletion policy covering files, database evidence and backups. Keep real customer reference workbooks, exports and evidence out of Git. `.git/info/exclude` is **local to one clone**, not shared protection, and does not untrack existing files. Use synthetic fixtures only; no shared ignore-file changes are needed for this workflow.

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

Phase 2 still requires verified physical meter/installation facts and baseline dates/readings, a stable connection identity/key, explicit readiness and cutover rules, conflict revalidation and separately approved execution semantics. Accounting/cutover reconciliation and financial migration require separate approval and design. **Finance remains hard-disabled; Phase 1 provides no mechanism to enable or execute it.**

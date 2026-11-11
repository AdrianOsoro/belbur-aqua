# Customer import

**Customer Management → Import customers** (`/admin/customers/import`, route `admin.customers.import`). Only active `ADMIN` users can use it; authorization is re-checked on every action.

## Flow: Upload → Review → Import

1. **Upload** an `.xlsx` workbook (sheet named `Customers`) or a UTF-8 `.csv`, with headers on row 1 or 3. `CustomerImportPreview::stage()` stores a private copy, parses it with the bounded readers, validates each row with `CustomerImportNormalizer`, and saves the raw and normalized rows (encrypted) to `customer_import_batches` / `customer_import_rows`; a row's stored `category` is only `READY` or `CONFLICT` (file-level validation). Nothing operational is written.
2. **Review**: `CustomerImporter::plan()` re-validates each row from its stored raw source with the current rules and classifies it against the **live** database:
   - **New customer**: `CustomerID` not yet in the system.
   - **Add connection**: the customer already exists (matched on `CustomerID`) but has no connection; the row's connection and meter will be added.
   - **Skip**, with the reason shown (validation error, repeated `CustomerID`, already imported, possible duplicate of a manually added customer).
3. **Import**: `CustomerImporter::import()` re-plans, then processes each row in its own transaction through the same services as the manual screens: `CustomerConnectionLifecycleService::saveCustomer()` and `createConnectionWithMeter()`, plus `ConnectionStatusService::disconnect()` for `DISCONNECTED` rows. Every outcome (Created / Connection added / Skipped / Failed, with messages) is stored in `customer_import_results` and shown on the page.

## Rules

- Customers are matched on the unique `customers.legacy_customer_id` (`CustomerID`). **Re-running a file is safe**: existing customers are skipped, or only receive a missing connection. A PostgreSQL advisory lock prevents two imports of the same upload from running at once, and the unique constraint is the final guard.
- A row gets a connection + meter + installation (installation date = `ConnectionDate`, initial reading = `OpeningReading`) when it has a meter number, `ConnectionDate` and `OpeningReading`, and the meter is not already registered, not repeated in the file, and not all zeros. Otherwise the customer is still created and the note says why the connection was not; add it from Manage customers.
- `Status` `ACTIVE` (or blank) → active connection. `DISCONNECTED` → the connection is created and then disconnected on `DisconnectedDate` (or the import date) with the source reason/notes. `PENDING`/`CLOSED` → customer only.
- A source `Address` of `0` is treated as blank. Past disconnection/reconnection dates on active rows are not imported as history.
- A row whose name + phone match an existing customer **without** a `CustomerID` is skipped, to avoid creating a duplicate account.
- **`OpeningArrears` is not imported as money.** It is kept as evidence and prefilled on the go-live checklist below, where an administrator confirms the reconciled opening balance. The import itself never writes bills, payments, adjustments or balances.
- Imported customers are ordinary `ACTIVE` customers with generated `CUS-` numbers.

## Go-live checklist

After importing, **Customer Management → Go-live checklist** (`/admin/customers/cutover`) walks through every imported customer (those with a `CustomerID`):

- **Opening reading:** confirm each active meter's opening reading, the baseline for its first bill. It can be corrected, with a reason, only while no reading has been recorded against that meter.
- **Opening balance:** confirm the reconciled balance once, prefilled from the spreadsheet's `OpeningArrears`. Positive posts an `OPENING_BALANCE`, negative a `CREDIT_ADJUSTMENT`, zero just records the confirmation; each carries the page's "reconciled from" note and date. Later changes are ordinary account adjustments.

Both steps are recorded once each in `cutover_events` (enforced by unique indexes), and the page shows overall progress.

## Accepted sources and limits

- Header names are case-sensitive; order may vary. `CustomerID` and `Name` are required; the other columns are optional. Unknown or duplicate headers are rejected. The `FormLabel` helper column is ignored. Blank rows are skipped.
- Canonical columns (also the downloadable CSV template):

```text
CustomerID,Name,MeterNo,Phone,Zone,Address,ConnectionDate,OpeningReading,OpeningArrears,Status,DisconnectedDate,DisconnectedReason,ReconnectedDate,DisconnectedBy,DisconnectedNote
```

- Identifiers (`CustomerID`, `MeterNo`, `Phone`) are kept as exact text; leading zeros are preserved, and numeric XLSX identifiers are converted losslessly (no float round trip). Numeric phone cells are rejected because their leading zero is lost.
- Dates must resolve to ISO `YYYY-MM-DD` and cannot be in the future. `OpeningReading` must be nonnegative with at most 4 decimals.
- Formulas and cell errors are not trusted.

| Limit (`config/customer-imports.php`) | Default |
| --- | --- |
| Uploaded file | 5 MiB |
| Customer records | 5,000 |
| Scanned rows | 10,000 |
| Columns | 32 |
| ZIP entries / expanded XLSX | 512 / 32 MiB |
| Text per cell | 4,096 characters |

Import runs synchronously in the request (bounded by the row limit). Host PHP `upload_max_filesize` must be at least 5 MiB.

## Private storage

Uploads use the private `customer-imports` disk (`storage/app/private/customer-imports`, never publicly served). Livewire temporary uploads are pinned to `customer-imports/livewire-tmp` and deleted after staging. Row values are encrypted with `APP_KEY`; the stored source files are not, so protect the filesystem and backups. There is no automatic purge. Keep real workbooks out of Git (`/import-reference/` is ignored).

## History

An earlier staged workflow (identity plans, approvals, pilots, local authorizations, migration holds, a staged service import and a historical financial ledger) was removed in November 2026; its code is preserved in Git history at commit `983d2e2`. Its database tables and evidence were left in place. `2026_11_11_000000_release_customer_migration_holds` cleared the holds it created, and `2026_11_11_000002_drop_legacy_service_import_guards` removed its triggers from live tables. The `customers.migration_hold` column remains but is no longer used.

## Tests

```sh
php artisan test tests/Feature/CustomerImporterTest.php tests/Feature/CustomerImportPreviewTest.php \
  tests/Unit/CustomerImportReaderTest.php tests/Unit/CustomerImportNormalizerTest.php
```

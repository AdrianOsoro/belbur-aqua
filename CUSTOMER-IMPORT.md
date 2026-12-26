# Customer import

**Customer Management → Import customers** (`/admin/customers/import`, route `admin.customers.import`). Only active `ADMIN` users can use it; authorization is re-checked on every action.

## Preparing the file from the live billing workbook

Do not upload the live billing workbook as it is. Its `Customers` sheet holds each meter's reading and arrears from when billing began in the sheet (June 2026), not today's. Imported like that, every first bill charges all the water used since June at one month's band: the November 2026 rehearsal overbilled 113 of 114 first bills by about KES 765,000 in total. Run instead:

```bash
php artisan go-live:prepare "path/to/Belbur Aqua Billing System - LIVE.xlsx"
```

It only reads the workbook, and writes two files to `storage/app/private/go-live/<time>/` (owner-only; they hold names and balances):

- **`customers-for-import.csv`**, the file to upload:
  - **`OpeningReading`** is the customer's latest `CurrentReading` on `Readings_Bills`. **`OpeningReadingDate`** is that bill's `BillDate`. A customer never billed in the sheet keeps the Customers sheet's reading, dated their `ConnectionDate`.
  - **`OpeningArrears`** is the sheet's running balance: the latest bill's `TotalDue` less its `PaidAmount`, which is the figure the customer was texted. Where a credit covered that bill, the sheet shows `TotalDue` 0, so what is left of the credit (`Arrears` + `Bill`) is used. It is only filled in when it agrees within KES 5 with June's arrears plus every `Bill` less every logged payment. (The sheet rounds `TotalDue` to whole shillings each month.) Otherwise it is left blank, so the checklist asks you for it.
  - **Phone and address:** a phone Excel stored as a number gets its leading 0 back, and an address of `0` is left blank.
- **`go-live-reconciliation.csv`**: both balances side by side for every customer, with what to check listed first. That covers a balance to decide, a meter not read in the newest month, a reading lower than the month before, a meter on two customers, a payment dated outside 2024 to today, and a zone that looks like a typo.

The command prints the agreed opening balances total. That is the control total the go-live checklist asks for.

Read and bill the latest month in the workbook first. The checklist only confirms an opening reading in bulk if it is at most 35 days old.

**The first bill is for the round after the opening reading's.** The importer keeps each meter's `OpeningReadingDate` (`meter_installations.initial_reading_on`), and the reading round decides which month that reading belongs to (`ReadingRound::roundOf`: before the reading day, default the 25th, it is the previous month's). For example, a reading dated 2 November is October's, which the sheet already billed. So the app neither lists nor accepts an October reading for that meter, and its first bill is November's, read from 25 November. A meter last read in August starts in September, and its first bill covers every month since, with a standing fee for each. An undated import keeps the earlier rule: billing starts from the round it was imported in.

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
- Imported customers are ordinary `ACTIVE` customers with generated five-digit customer numbers (a running number and a check digit, e.g. `10427`; see `App\Support\CustomerNumber`).

## Go-live checklist

After importing, **Customer Management → Go-live checklist** (`/admin/customers/cutover`) walks through every imported customer (those with a `CustomerID`):

- **Opening reading:** confirm each active meter's opening reading, the baseline for its first bill. It can be corrected, with a reason, only while no reading has been recorded against that meter.
  - **Reading date:** each reading shows the date the import file gave it (`OpeningReadingDate`).
  - **Old readings:** a reading more than 35 days old (`CutoverChecklist::READING_MAX_AGE_DAYS`) is confirmed as it stands only with a reason.
    - **Not read since** (the sheet billed nothing after it): keep it. Its first bill covers every month since.
    - **Billed after that date:** enter that latest billed reading. A replaced old or undated reading is dated today. A recent reading corrected for a typo keeps the file's date.
- **Opening balance:** confirm the reconciled balance once, prefilled from the spreadsheet's `OpeningArrears`. Positive posts an `OPENING_BALANCE`, negative a `CREDIT_ADJUSTMENT`, zero just records the confirmation; each carries the page's "reconciled from" note and date. Later changes are ordinary account adjustments.

Both steps are recorded once each in `cutover_events` (enforced by unique indexes), and the page shows overall progress.

**Confirming in bulk.** Steps whose value is exactly what was imported (an opening reading still at its imported value, a balance with spreadsheet arrears) can be confirmed together with **Confirm what matches the spreadsheet**. Each still goes through `CutoverService` and gets its own event, as if confirmed individually; about 6 seconds for 250 customers.

- **Control total:** before balances can be confirmed in bulk, the administrator types the arrears total from the reconciled spreadsheet. It must equal the total of all imported `OpeningArrears` (blank amounts excluded), showing the import read every amount correctly.
- **Needs attention:** a customer is kept out of the batch entirely and listed under *Needs attention* if they have any of these:
  - no spreadsheet arrears;
  - an opening reading that is undated (an older import file) or more than 35 days old;
  - a value changed on the page;
  - a step that failed in a bulk run.

  Missing amounts come first, then the largest balances. These are confirmed one by one, as before.
- The confirmation carries a fingerprint of the batch the administrator reviewed; if the checklist changed in the meantime (for example, another administrator confirmed a customer), nothing is confirmed and the page asks for a fresh review.

## Accepted sources and limits

- Header names are case-sensitive; order may vary. `CustomerID` and `Name` are required; the other columns are optional. Unknown or duplicate headers are rejected. The `FormLabel` helper column is ignored. Blank rows are skipped.
- Canonical columns (also the downloadable CSV template):

```text
CustomerID,Name,MeterNo,Phone,Zone,Address,ConnectionDate,OpeningReading,OpeningReadingDate,OpeningArrears,Status,DisconnectedDate,DisconnectedReason,ReconnectedDate,DisconnectedBy,DisconnectedNote
```

- Identifiers (`CustomerID`, `MeterNo`, `Phone`) are kept as exact text; leading zeros are preserved, and numeric XLSX identifiers are converted losslessly (no float round trip). Numeric phone cells are rejected because their leading zero is lost.
- `OpeningReadingDate` (optional) is the date `OpeningReading` was read. An unreadable date is left out with a note; the customer is still imported, and their reading then counts as undated.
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

Host PHP `upload_max_filesize` must be at least 5 MiB.

## Background import

Pressing **Import** records a `customer_import_tasks` row and queues `App\Jobs\RunCustomerImport`; the page polls and shows progress, and the administrator can leave and come back (reopening the upload shows the run in progress or its results). A 5,000-row file takes roughly a minute, which is too long to hold a web request open.

- **Production needs a queue worker**, for example `php artisan queue:work --tries=1` under Supervisor or systemd. Without one, imports stay queued and the page warns after two minutes. `composer dev` already runs a worker locally.
- The job times out after 900 s and is never retried automatically. The database queue's `retry_after` (`DB_QUEUE_RETRY_AFTER`, default 960 s) must stay above that timeout, or a worker could start a second copy of a running import.
- Only one import of an upload can be queued or running at a time (a partial unique index enforces this). A failed or interrupted run keeps the rows it finished; starting the import again skips them.
- The preview plan is reused between clicks for up to 10 minutes, encrypted with `APP_KEY` in the cache. The import itself always re-plans against the live database.

## Private storage

Uploads use the private `customer-imports` disk (`storage/app/private/customer-imports`, never publicly served). Livewire temporary uploads go to the private `livewire-tmp` disk (`storage/app/private/livewire-tmp`), shared with meter photos, and the import's copy is deleted after staging. Row values are encrypted with `APP_KEY`; the stored source files are not, so protect the filesystem and backups. There is no automatic purge. Keep real workbooks out of Git (`/import-reference/` is ignored).

## History

An earlier staged workflow (identity plans, approvals, pilots, local authorizations, migration holds, a staged service import and a historical financial ledger) was removed in November 2026; its code is preserved in Git history at commit `983d2e2`. `2026_11_11_000000_release_customer_migration_holds` cleared the holds it created and `2026_11_11_000002_drop_legacy_service_import_guards` removed its triggers from live tables. `2026_11_14_000002_drop_retired_customer_import_tables` then dropped its tables, their records, functions and triggers, and the `customers.migration_hold` column. That drop cannot be undone from the application: restore from a backup taken before it if those records are ever needed.

## Tests

```sh
php artisan test tests/Feature/CustomerImporterTest.php tests/Feature/CustomerImportPreviewTest.php \
  tests/Unit/CustomerImportReaderTest.php tests/Unit/CustomerImportNormalizerTest.php
```

# Data health report

Active administrators can open **Core System → Data health**, or `/admin/reports/data-health`.

## Behavior

The report checks business data without creating, changing, deleting, or repairing it. Application sessions and failure logs may still be written by the framework. No database migration is required for this report.

Counts run on first load and when **Refresh checks** is clicked. Choosing a category or paging does not rerun every count. Detail findings query current data with 25 rows per page (50/100 optional). Counts can differ from details if another user changes data after the scan; refresh checks to update counts. One record can be reported in several categories, so the total is finding occurrences, not distinct affected records.

Customer links open the relevant account. Reading links open the corrections workspace with the exact reading ID prefilled in its search. Selecting a link does not perform a correction.

## Checks

Errors:
- Billing readings without bills.
- Monitoring readings with bills.
- Bill ownership, period, reading, consumption, rate, or charge mismatches. Charges use the bill's original tariff schedule and its stored standing fee.
- Billing baselines differing from the preceding billing reading on the same installation, or from the installation initial reading. Monitoring readings are excluded.
- Bill or payment overallocations.
- Allocations linking different payment and bill customers.
- Bill statuses inconsistent with charges and allocations, including zero-total bills.
- Multiple unremoved installations sharing a connection or meter.

Warnings:
- Active connections without active meter installations. A connection awaiting installation can legitimately appear here.

Queries use PostgreSQL numeric arithmetic and grouped allocation totals. Results and counts are computed in the database rather than loading the full dataset into PHP.

## Review, not automatic repair

A finding is evidence to investigate, not authorization to rewrite financial history. Check its expected and actual values against source documents and existing correction/payment history. Back up the database before any approved repair.

A report with zero findings is not a complete audit: it does not prove that customer details, tariff definitions, initial baselines, opening balances, or recorded payments match external records. It also does not replace concurrency tests or spreadsheet-import reconciliation. Edited historical tariff definitions may produce mismatches even when bills originally matched the then-current definitions.

If a scan or findings query fails, the page displays a safe error and does not present that failure as a successful clean report.

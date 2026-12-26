# Data health report

Administrators open **Reports → Data health** (`/admin/reports/data-health`). The dashboard shows a notice linking to it whenever something needs attention.

## What it checks

The page has two parts.

**Data issues** are records someone should fix or confirm. Each says why it matters, what to do, and links to the screen where it is fixed.

| Check | Urgency | Flags |
| --- | --- | --- |
| Same payment reference recorded twice | Urgent | Payments sharing a transaction reference (case and spaces ignored). Placeholders such as `M-PESA`, `cash` or `N/A` are ignored. |
| Payment under a reversed or set-aside M-Pesa receipt | Urgent | Unreversed payments (any method) whose reference is an M-Pesa receipt that M-Pesa reversed, or that was marked "not a customer payment" on the M-Pesa page: no money may have been received. |
| Active connections not billed | Urgent | Active, metered connections of active customers with no bill in the last `unbilled_months` completed months, counted from the opening reading. When most have none (and at least 10), the round was not billed: one line for the month instead of one per customer. |
| Months without a tariff | Urgent | This month or the next `tariff_months_ahead` months with no tariff schedule. |
| Unusually high water use | Review | Bills in the last `recent_months` using at least `spike_factor` times the meter's average over its previous `spike_history` bills, and at least `spike_min_increase` m³ more. |
| Meters showing no use | Review | Active meters whose last `zero_consumption_bills` bills all used no water. |
| Go-live steps not done | Review | Imported customers whose opening reading or balance is unconfirmed. |
| Active connections without meters | Review | Active connections with no installed meter (valid while one is on order). |
| Customers sharing a phone number | Review | Active customers whose numbers match on the last nine digits. |
| Customers who may be the same person | Review | Pairs of active customers whose names, phones and connection addresses suggest one person entered twice, with the reasons (fuzzy-match, optional; refreshed hourly and at 01:40). |
| Customers without a phone number | Review | Active customers with no phone. |
| Meters that must be read next | Review | Active meters estimated for as many months in a row as Settings allows (`billing.estimation.max_consecutive`): they cannot be estimated again. One ordinary estimate is not listed. |
| Meters that cannot be read | Review | Active meters an agent reported broken or missing, or could not read in two of the last three months (reported with **Can't read this meter?** on Record reading). |

Thresholds live in `config/data-health.php`. Finished months waiting to be closed are on the overview and the billing run, not here.

**System integrity** checks rules the software keeps itself: bills matching their readings and tariff, billing baselines, no over-allocation of bills, payments, reconnection fees, adjustments or new-service fees, payments and charges belonging to the same customer, and bill statuses, and unused payment credit sitting next to unpaid charges (*Credit not applied*; older accounts are settled with `php artisan payments:apply-credit`). A finding here is a software fault: do not edit the records by hand; export the findings and send them to support. While they all pass, this part is folded into one line.

Conflicting active meter installations are no longer checked: database unique indexes make them impossible.

## How it runs

- **Nightly at 02:00** (Nairobi) via `php artisan data-health:scan` in the scheduler. **The server needs the Laravel scheduler**: a cron entry `* * * * * php artisan schedule:run`.
- **Re-run checks** on the page queues a scan for the queue worker (see `CUSTOMER-IMPORT.md`). Only one scan runs at a time; one left waiting or running for over an hour is treated as abandoned.
- Each scan stores, per check, the full count and up to `stored_findings_per_check` findings, so the page opens instantly instead of re-running every query. The last `keep_scans` scans are kept.
- A finding remembers when it was **first seen** across consecutive scans; findings first seen in the latest scan are marked **New**.
- A check that errors is shown as **Could not run**; it is never presented as clean.

## Jobs for urgent problems

After each scan, every **urgent** finding gets a job on the Jobs page (`App\Services\UrgentJobs`); review items do not. More than five from one check are one job, and all integrity problems together are one job for support. A connection that month-end already asked to be read gets no second job; that job turns urgent once the meter has gone three months without a reading. A job closes by itself when the finding is gone or marked as OK. One closed by hand is not raised again for the same finding.

## Mark as OK

A data issue that is acceptable (a meter on order, a family sharing a phone) can be **marked as OK** with a reason. It stays hidden in later scans, with who decided and why, until someone chooses **Undo "OK"**. Integrity findings cannot be marked as OK.

## Review, not repair

The checks only read business data; scans write only their own tables, and jobs for urgent findings. A finding is evidence to investigate, not authorization to rewrite financial history. A clear report is not a complete audit: it does not prove customer details, tariffs, opening balances or recorded payments match outside records.

# Account snapshots and ledger benchmark

## Status / production policy

**Measured status:** three parent-approved serial benchmark runs completed successfully against the migrated existing `belbur_aqua_test` PostgreSQL schema. Each used the requested 24/240/1,200-month datasets, 3 connections, 6 payments per month, 7 iterations, 50 entries per page, full plans, and a 240-second overall runtime limit. All exact row/count/order/decimal and historical-correction parity checks passed; there were no failures or timeouts. The parent reports the dedicated Unit snapshot/parity/concurrency/timezone suites also passed; they were not rerun in this benchmark session.

**Decision: retain `production_snapshot_window`; do not promote either alternative globally.** The service was not edited during measurement. Future DB runs still require explicit parent scheduling and must never overlap migrations, `RefreshDatabase` tests, or another benchmark.

Production now reads each summary, single balance, non-empty balance batch, and paginated ledger in one SQL statement. There are no transactions/isolation changes imposed on callers, stored checkpoints, durable balance caches, or new indexes.

The paginated ledger retains the correct lifetime running-balance window **before** pagination. Count and page are joined in one statement, with a count-only sentinel for empty/out-of-range pages. This is a snapshot correctness change, not a claim that lifetime history processing has been optimized. The PHP full ledger uses the same calendar-date / sort-time / entry-order / ID ordering while preserving Carbon dates in its public rows.

Ledger payment accounting dates and sort timestamps are normalized explicitly to UTC, matching the configured application timezone and the UTC wall-clock `created_at` columns. SQL converts `paid_at` with `AT TIME ZONE 'UTC'` before the union; PHP normalizes a copy of the payment's Carbon timestamp. The support bootstrap inherits the real application and PostgreSQL session timezone settings instead of forcing UTC. Fixture payments carry explicit offsets, and the independent PHP oracle normalizes source timestamps/dates to UTC.

The benchmark compares:

| Variant | Statements | Algorithm |
| --- | ---: | --- |
| `legacy_count_window` | 2 | Pre-change union count, then lifetime running window + pagination. |
| `production_snapshot_window` | 1 | Retained lifetime window, count + page in the same statement. |
| `count_window` | 1 | Lifetime running window + count window, materialized so empty pages retain totals. |
| `opening_plus_page` | 1 | Materialized event union, ordered-prefix aggregate for opening balance, page-local window. |

All variants, including the legacy two-statement algorithm, use the same corrected UTC event projection; the benchmark compares algorithms, not the original session-dependent timezone bug.

Only benchmark/test code contains the alternative algorithms. `opening_plus_page` sums **all rows preceding the page in the exact same ordering**; it does not incorrectly reset the running balance by paginating before summation. Its extra sorts/scans/materialization can cost more than the original window, especially on deep pages. `count_window` can also add full-history materialization and spill costs. Neither alternative is promoted without measured evidence.

## Scheduled commands (project root)

PHPUnit's existing configuration supplies explicit test DB credentials for these tests. They deliberately use committed UUID-owned fixtures and cleanup, **not** `RefreshDatabase`, schema resets, or migrations:

```sh
vendor/bin/pest tests/Unit/AccountSnapshotTest.php --compact
vendor/bin/pest tests/Unit/AccountSnapshotTimezoneTest.php --compact
vendor/bin/pest tests/Unit/AccountSnapshotConcurrencyTest.php --compact
vendor/bin/pest tests/Unit/AccountLedgerPerformanceTest.php --compact
```

The standalone benchmark refuses implicit `.env`/cached database routing, non-test database names, URLs, and read/write splits. The following reproduces the explicitly approved local credentials and first report destination. Repeat serially with report suffixes `-2.json` and `-3.json`, keeping all reports in ignored `storage/framework/testing/`:

```sh
APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=belbur_aqua_test DB_USERNAME=adrianosoro DB_PASSWORD='' DB_URL='' php tests/Benchmarks/AccountLedgerPerformance.php --months=24,240,1200 --connections=3 --payments=6 --iterations=7 --per-page=50 --include-plans > storage/framework/testing/account-ledger-benchmark-1.json
```

For larger histories, repeat with `--months=120,1200,6000`; for a multi-connection customer, try `--connections=8 --payments=12`. Run serially; use the same server, indexes, page size, and PostgreSQL settings for comparisons. Set an external runtime budget appropriate for seeding these datasets. Each statement has a 120-second timeout; ordinary tests/workers use 20 seconds.

The default datasets have 264 / 2,640 / 13,200 ledger entries (3 bills, 6 payments, 2 adjustments per month) and one allocation per bill. Seeding and cleanup are excluded from timing. A failed assertion/query still runs fixture cleanup. Terminating the entire parent process forcibly can leave UUID-owned fixtures; do not kill it casually or delete other owners' data.

`AccountServiceTest.php` may be run separately by the parent for existing API coverage. **Known assertion update outside this write scope:** `tests/Feature/AccountBatchBalancesTest.php` still asserts exactly four queries. The new dedicated tests assert one; the parent must decide how to update that existing test. No existing test files were edited.

## Coverage

- Exact cents, aggregate values larger than one row's `DECIMAL(12,2)` range, empty/credit accounts, active/disconnected connections, and all bill statuses (including `VOID`).
- Multiple allocations per bill, overallocated payments/bills, zero allocations, unallocated cash, all adjustment types, and anomalous cross-owner allocations. Outstanding follows bill ownership; allocated cash follows payment ownership, preserving existing formulas.
- Generator inputs, ID deduplication, requested order, unknown IDs returning zero, zero SQL for empty batches, and constant one-statement non-empty batches. A 23,001-ID sparse batch checks that the three branches do not exceed PostgreSQL's bound-parameter limit.
- Calendar-day ordering, timestamps, type/ID ties spanning pages, custom page names, first/middle/last/out-of-range pages, and exact lifetime running balances. Full-ledger parity uses a separate PHP oracle with three independent source reads, no SQL union/window.
- Explicit `SET TIME ZONE 'Africa/Nairobi'` with the real UTC application configuration: payment date rollovers near UTC/local midnight, different input offsets representing identical instants, mixed bill/payment/adjustment timestamp ordering, and page sizes 1/4 for every algorithm. Hand-specified dates/references/balances prevent an oracle from blessing the same bug. The test proves the session's local date/offset differs, compares UTC and Nairobi outputs, verifies ledger reads do not change the session timezone, and restores the original setting in `finally`.
- Long history and arbitrary old amount/date/status corrections, deletion/insertion, and backward-moving payments. No cached opening balance can hide corrections.
- Benchmark alternatives are independently checked against the PHP oracle on every page, including nullable historical timestamps and empty accounts.
- A subprocess commits multi-table corrections and backdated entries immediately after the first SELECT completes but **before the service returns**. Under READ COMMITTED, the old multi-statement implementations can mix pre-commit totals/counts with post-commit values. The test checks one statement, exact pre-commit output, a different committed backend, and post-commit visibility on the next call. This deterministic query-boundary regression test does not claim to stress all possible concurrent schedules or preserve a snapshot across separate page requests.

## Measured results

Reports (ignored local artifacts, not committed):

- `storage/framework/testing/account-ledger-benchmark-1.json`
- `storage/framework/testing/account-ledger-benchmark-2.json`
- `storage/framework/testing/account-ledger-benchmark-3.json`

Report creation stamps were `2026-10-11T21:12:29+00:00`, `2026-10-11T21:13:16+00:00`, and `2026-10-11T21:14:58+00:00` (2026-10-12 in the database session timezone). Environment: PHP 8.4.25, PostgreSQL 18.6 Homebrew on Apple arm64, READ COMMITTED, **Australia/Melbourne session timezone**, `work_mem=4MB`, JIT enabled, `max_parallel_workers_per_gather=2`. No manual `ANALYZE`, cache eviction, or new indexes were applied by these runs.

Each cell below is **pooled median / nearest-rank p95 wall time in milliseconds** from 21 timed samples (7 per run). The timings exclude setup, correctness checks, cleanup, and EXPLAIN, but include query logging. With 21 samples the p95 is the second-slowest observation, so tail comparisons are indicative, not a production SLA estimate.

| Months | Ledger rows | Bills | Payments | Adjustments | Allocations |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 24 | 264 | 72 | 144 | 48 | 72 |
| 240 | 2,640 | 720 | 1,440 | 480 | 720 |
| 1,200 | 13,200 | 3,600 | 7,200 | 2,400 | 3,600 |

Each fixture had 3 connections. Source counts are before historical corrections; correction checks also inserted one old credit adjustment and changed an old bill/payment.

### 264 entries

| Position (page / offset) | Legacy count + window | Snapshot window | Count window | Opening + page |
| --- | ---: | ---: | ---: | ---: |
| First (1 / 0) | 2.351 / 3.693 | 2.343 / 3.131 | 1.878 / 2.541 | 1.590 / 2.408 |
| Middle (3 / 100) | 2.337 / 3.733 | 2.367 / 3.164 | 1.855 / 2.026 | 1.800 / 2.512 |
| Last (6 / 250) | 2.455 / 8.465 | 2.315 / 25.031 | 1.804 / 4.782 | 1.794 / 2.705 |
| Out of range (7 / 300) | 2.409 / 2.560 | 2.206 / 2.636 | 1.715 / 2.022 | 1.715 / 1.964 |

### 2,640 entries

| Position (page / offset) | Legacy count + window | Snapshot window | Count window | Opening + page |
| --- | ---: | ---: | ---: | ---: |
| First (1 / 0) | 7.017 / 8.508 | 7.057 / 9.392 | 7.604 / 11.761 | 4.467 / 5.996 |
| Middle (27 / 1,300) | 9.464 / 12.180 | 9.298 / 10.527 | 8.922 / 14.922 | 7.877 / 11.804 |
| Last (53 / 2,600) | 10.405 / 13.030 | 10.304 / 21.404 | 9.002 / 29.589 | 8.738 / 38.223 |
| Out of range (54 / 2,650) | 9.743 / 13.928 | 9.327 / 11.066 | 8.254 / 8.695 | 8.192 / 10.193 |

### 13,200 entries

| Position (page / offset) | Legacy count + window | Snapshot window | Count window | Opening + page |
| --- | ---: | ---: | ---: | ---: |
| First (1 / 0) | 23.752 / 31.179 | 23.391 / 23.980 | 31.448 / 32.290 | 15.207 / 16.342 |
| Middle (132 / 6,550) | 27.232 / 30.440 | 26.808 / 28.081 | 31.855 / 32.313 | 27.120 / 28.474 |
| Last (264 / 13,150) | 29.678 / 36.899 | 29.809 / 35.533 | 31.780 / 34.900 | 30.898 / 34.463 |
| Out of range (265 / 13,200) | 28.937 / 30.084 | 28.427 / 33.305 | 30.933 / 32.108 | 30.836 / 31.402 |

Pooled median **summed SQL time** for the largest history (milliseconds; legacy sums both statements):

| Position | Legacy | Snapshot window | Count window | Opening + page |
| --- | ---: | ---: | ---: | ---: |
| First | 21.850 | 21.270 | 30.210 | 13.980 |
| Middle | 25.050 | 24.520 | 30.530 | 25.800 |
| Last | 27.890 | 27.600 | 30.530 | 29.940 |
| Out of range | 27.420 | 27.050 | 30.240 | 30.060 |

Every measured legacy callback issued 2 queries; every snapshot/count-window/opening callback issued 1, including empty pages. Summary, single balance, and the deduplicated batch (owner plus a nonexistent ID) also consistently issued 1 query. Their largest-dataset median/p95 wall times were respectively **11.736/12.499**, **3.417/3.705**, and **4.560/5.248 ms**; median SQL times were **11.110**, **2.850**, and **3.980 ms**.

### Plan and memory evidence

- At 13,200 entries, snapshot `WindowAgg` produced 50 / 6,600 / 13,200 / 13,200 rows for first / middle / last / out-of-range positions. Its first-page sort still consumed **all 13,200 input entries**; a sort node reporting only 51 emitted rows under LIMIT is not evidence of a 51-row source scan. The lifetime sort used 1,885 KiB in the sampled plans.
- Count-window forced **two full 13,200-row `WindowAgg` stages** and materialized the balances before page extraction. Halving source shared-buffer hits did not offset this work: largest first-page median wall was 34.4% worse than snapshot, middle 18.8% worse, with SQL 42.0% / 24.5% worse.
- Opening + page kept the balance window at 50 page rows (one NULL sentinel for an empty page), but still materialized/scanned all entries for totals. The first page used a 31-KiB top-N sort and skipped the zero-length opening prefix. Deep pages needed a page sort of up to 2,138 KiB and an additional opening-prefix sort of up to 1,313 KiB. For first/middle/last EXPLAINs, alternatives had 2,878 shared-hit blocks versus snapshot/legacy's 5,756; reduced buffer hits alone did not predict end-to-end latency.
- All captured plans showed **zero shared-read and temporary-read/write blocks**: these are warm-cache, no-observed-spill results only. Largest-page client peak-memory deltas were approximately 107.7 KiB for snapshot, 99.8 KiB legacy, 98.0 KiB count-window, and 98.5 KiB opening. Those are PHP measurements, not total database memory bounds.
- **Statistics limitation:** pre-measurement `reltuples` estimates for bills/payments/allocations were 0 and adjustments 2, despite the newly seeded data. Example largest-history estimates were 9 payment rows versus 7,200 actual and 1 adjustment versus 2,400 actual, causing repeated connection scans. Run 3's out-of-range plans changed to accurate 3,600/7,200/2,400-row sequential scans with much lower buffer-hit counts. The cause of that mid-run statistics/plan change was not explicitly observed; do not assume all samples used the same plan.
- Live bills/payments/allocations were entirely the target fixture's data; only 5 other connections and 2 other adjustments were present. This is not a representative multi-customer production distribution. Refresh-statistics and representative-data measurements require a separately scheduled follow-up, not an unapproved schema-wide maintenance command.

### Justified decision

**Retain the single-snapshot lifetime-window implementation. No service changes were made.**

- Count-window improves the tiny history but loses decisively on large first/middle pages; do not promote it globally.
- Opening + page gives a reproducible large first-page win: pooled wall **35.0% faster**, SQL **34.3% faster**, and p95 **31.8% faster**. Across the three runs its largest first-page median was 14.947–15.345 ms versus snapshot's 23.001–23.560 ms.
- That is **not an all-page improvement**: at 13,200 entries opening median wall was 1.2% worse in the middle, 3.7% worse last, and 8.5% worse out of range; median SQL was 5.2%, 8.5%, and 11.1% worse respectively. At 2,640 entries last-page p95 was 38.223 ms versus snapshot's 21.404 ms (78.6% worse), although medians improved. These sparse tail samples are noisy, not grounds to disregard the regression.
- Neither candidate satisfies the proposed combination of repeatable large **first and middle** improvements and acceptable deep-page behavior. A first-page-only strategy may merit its own controlled benchmark after statistics/data-distribution issues are addressed, but these runs do not justify a blanket replacement or an unmeasured hybrid.

## Evidence required before a ledger algorithm change

The JSON report includes fixture/source counts, server/version/isolation/timezone/work_mem/JIT/parallel settings, current indexes, query counts, every sample, median and p95 wall time, summed SQL time, PHP peak-memory delta, bound SQL, and `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)` metrics for **every statement**, including the legacy count. With `--include-plans`, complete plans are also included.

Review:

1. Exact row/reference/order/count/currency/running-balance parity at all positions, including empty pages and after historical corrections. The benchmark fails rather than silently accepting a mismatch.
2. Actual rows/loops and estimates at `WindowAgg`, `Sort`, scans and materialized CTE nodes. Query-count reduction alone does not demonstrate less history work.
3. Shared reads/hits, temporary blocks, sort methods/space, and p95 as histories grow. Node buffer totals overlap; use root metrics rather than summing every node.
4. Both first/middle and deep/last/out-of-range pages, and multiple connection/payment mixes. A faster first page must not conceal a material deep-page regression.
5. At least three serial runs with at least seven timed samples per variant, with rotated order and an untimed warm-up. Warm-cache results are not cold-cache or production latency guarantees. Query logging adds overhead; PHP memory does not measure database memory. Inspect estimate/actual mismatches and repeat on representative database statistics/data distribution before deciding.

A reasonable **proposed**, not pre-established, acceptance bar is a repeatable >=15% median SQL/wall improvement on representative large first/middle pages, with no >10% median/p95 regression on deep/empty pages and no new unbounded spill/memory cost. The parent should set the final operational threshold. If evidence is inconclusive, retain `production_snapshot_window` and attach the reports instead of claiming an optimization.

# statement-reader

A Rust port of `App\Mpesa\StatementReader`. It reads an M-Pesa portal export or a KCB bank statement (CSV)
into the payments the statement shows. It reads only: the PHP app still decides what gets recorded.

It's an experiment in bringing Rust into the app at its safest point. The PHP reader stays the reference,
and the Rust one only takes over after it has agreed with PHP on real statements.

## Build and test

```bash
cargo test
cargo build --release      # → target/release/statement-reader
```

## Use

```bash
statement-reader --max-rows 10000 --timezone Africa/Nairobi statement.csv
```

| Exit | stdout | Meaning |
|---|---|---|
| 0 | `{"columns", "rows", "skipped", "reversals"}` | The same shape as `StatementReader::read()`, with `paid_at` in RFC 3339 |
| 2 | `{"error": "…"}` | A problem with the upload, worded for the person (PHP raises a `ValidationException`) |
| 1 | (message on stderr) | A server problem, such as bad arguments |

## Switching it on in the app

`MPESA_STATEMENT_READER` in `.env` (see `config/mpesa.php`):

- `php` is the default: Rust is not used.
- `compare` runs both readers on every upload and uses PHP's answer. It logs `Statement readers agree.`
  (with both timings) or `Statement readers disagree.` (with the row numbers and fields that differ, never
  the values). If the binary is missing or crashes, the upload carries on with PHP alone.
- `rust` uses only the Rust reader.

`MPESA_STATEMENT_READER_BINARY` overrides where the binary is looked for. By default that is
`target/release/statement-reader` in this directory.

The suggested path is to run `compare` in production for a few billing cycles, then switch to `rust` once
the log shows no disagreements.

## Keeping the two in step

- Every rule in `src/lib.rs` carries the same comment as the matching line in `StatementReader.php`.
- `tests/Unit/StatementReaderParityTest.php` reads every file in `tests/Fixtures/mpesa-statements/` with
  both readers and fails on any difference. When a real statement surprises either reader, add an
  anonymised copy there. The test skips when the binary isn't built; CI builds it first.

## Known gaps

- **Free-form dates.** For dates outside its fixed formats (and without a `/`), PHP falls back to Carbon's
  parser, which accepts almost anything. This port accepts a fixed list instead: ISO 8601 and forms like
  `05 Nov 2026 08:05`. A date only PHP can read shows up as a disagreement in `compare` mode.
- **Invalid UTF-8.** It's read with replacement characters, where PHP keeps the raw bytes. Such a file
  already fails later in PHP when it's stored, so this is unlikely to matter.

<?php

namespace App\Mpesa;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Reads an uploaded Paybill statement into the payments it shows. Which reader is used is chosen by
 * `mpesa.statement.reader`: the PHP one, the Rust one (rust/statement-reader), or both compared.
 */
interface ReadsStatements
{
    /**
     * @return array{columns: array<string, string>, rows: list<array{row: int, receipt: string, paid_at: CarbonImmutable, amount: string, account: string|null, payer: string|null, raw: array<string, string>}>, skipped: array<string, int>, reversals: list<array{row: int, receipt: string, amount: string|null}>}
     *
     * @throws ValidationException when the file is not a statement that can be read
     */
    public function read(string $path, int $maxRows): array;
}

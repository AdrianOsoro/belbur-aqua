<?php

namespace App\Imports\Customers;

use Illuminate\Support\Facades\Log;
use Throwable;

/** The Rust import normalizer, with the PHP one taking over (and a warning logged) if it cannot be run. */
final class RustFirstImportNormalizer implements NormalizesImportRows
{
    public function __construct(private CustomerImportNormalizer $php, private RustImportNormalizer $rust) {}

    public function normalizeAll(array $rows): array
    {
        try {
            return $this->rust->normalizeAll($rows);
        } catch (Throwable $failed) {
            Log::warning('Rust import normalizer failed; the PHP one was used.', ['exception' => $failed->getMessage()]);

            return $this->php->normalizeAll($rows);
        }
    }
}

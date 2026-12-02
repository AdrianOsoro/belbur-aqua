<?php

namespace App\Imports\Customers;

/**
 * Validates and normalizes customer import rows (CustomerImportNormalizer's rules). Which implementation is
 * used is chosen by customer-imports.normalizer: the PHP one, the Rust port (belbur-aqua-rust's
 * customer-import-normalizer, a whole import in one run), or both compared.
 *
 * @phpstan-import-type ImportIssue from CustomerImportNormalizer
 */
interface NormalizesImportRows
{
    /**
     * One result per row, in order.
     *
     * @param  list<array{values: array<string, mixed>, types: array<string, mixed>}>  $rows
     * @return list<array{normalized: array<string, ?string>, issues: list<ImportIssue>}>
     */
    public function normalizeAll(array $rows): array;
}

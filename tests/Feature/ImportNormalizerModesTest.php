<?php

use App\Imports\Customers\ComparingImportNormalizer;
use App\Imports\Customers\CustomerImportNormalizer;
use App\Imports\Customers\NormalizesImportRows;
use App\Imports\Customers\RustFirstImportNormalizer;
use Illuminate\Support\Facades\Log;

/*
 * customer-imports.normalizer: php (default), rust, compare. With CUSTOMER_IMPORT_NORMALIZER_BINARY set to a
 * built customer-import-normalizer (belbur-aqua-rust), the Rust one is really run and must agree with PHP.
 */

$rows = [
    ['values' => ['CustomerID' => '1781431429743.0', 'Name' => '  Wanjiku  ', 'Phone' => '0725 597 104', 'OpeningArrears' => 'KES (1,250)'], 'types' => []],
    ['values' => ['Name' => 'No id', 'ConnectionDate' => '2031-01-01', 'OpeningReading' => '12.345678'], 'types' => ['OpeningReading' => 'number']],
    ['values' => ['CustomerID' => 'C-3', 'Name' => 'Formula', 'Zone' => '=A1'], 'types' => ['Zone' => 'formula']],
];

it('uses the PHP normalizer unless told otherwise', function () {
    expect(app(NormalizesImportRows::class))->toBeInstanceOf(CustomerImportNormalizer::class);
});

describe('with the Rust normalizer', function () use ($rows) {
    beforeEach(function () {
        $binary = getenv('CUSTOMER_IMPORT_NORMALIZER_BINARY');
        if ($binary === false || ! is_executable($binary)) {
            $this->markTestSkipped('CUSTOMER_IMPORT_NORMALIZER_BINARY is not set to a built customer-import-normalizer.');
        }
        config(['customer-imports.rust_normalizer_binary' => $binary]);
    });

    it('gives exactly the PHP answers, from the Rust binary', function () use ($rows) {
        config(['customer-imports.normalizer' => 'rust']);
        Log::spy();
        $rust = app(NormalizesImportRows::class);

        expect($rust)->toBeInstanceOf(RustFirstImportNormalizer::class)
            ->and($rust->normalizeAll($rows))->toBe((new CustomerImportNormalizer)->normalizeAll($rows));
        Log::shouldNotHaveReceived('warning'); // it did not fall back to PHP
    });

    it('compares the two on a real import and logs that they agree', function () use ($rows) {
        config(['customer-imports.normalizer' => 'compare']);
        Log::spy();

        expect(app(NormalizesImportRows::class))->toBeInstanceOf(ComparingImportNormalizer::class)
            ->and(app(NormalizesImportRows::class)->normalizeAll($rows))->toBe((new CustomerImportNormalizer)->normalizeAll($rows));
        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context) => $message === 'Import normalizers agree.' && $context['rows'] === 3)->once();
    });
});

it('falls back to PHP, with a warning, when the Rust normalizer cannot run', function () use ($rows) {
    config(['customer-imports.normalizer' => 'rust', 'customer-imports.rust_normalizer_binary' => '/nonexistent/customer-import-normalizer']);
    Log::spy();

    expect(app(NormalizesImportRows::class)->normalizeAll($rows))->toBe((new CustomerImportNormalizer)->normalizeAll($rows));
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_starts_with($message, 'Rust import normalizer failed'))->once();
});

<?php

/*
 * Writes receipt codes signed by PHP (App\Support\ReceiptSignature, libsodium) with a fixed test key, for the
 * checkers that must accept them: receipt-verify's tests in belbur-aqua-rust, and this app's browser test of the
 * verify page (the same file in both):
 *
 *   php tools/receipt-verify/export-fixtures.php tests/Fixtures/receipt-signatures.json
 *   cp tests/Fixtures/receipt-signatures.json ../belbur-aqua-rust/crates/receipt-verify/tests/fixtures/php-signed.json
 *
 * Ed25519 signatures are deterministic, so the file only changes when the payload format does
 * (ReceiptSignatureTest checks this file is still exactly what PHP makes). The test key is made from a fixed
 * phrase and is published here: it must never sign a real receipt.
 */

use App\Support\ReceiptSignature;

require __DIR__.'/../../vendor/autoload.php';

$target = $argv[1] ?? null;
if ($target === null || ! is_dir(dirname($target))) {
    fwrite(STDERR, "usage: php tools/receipt-verify/export-fixtures.php <output .json>\n");
    exit(1);
}

file_put_contents($target, receipt_signature_fixtures()."\n");
fwrite(STDOUT, 'Wrote '.$target."\n");

function receipt_signature_fixtures(): string
{
    $seed = hash('sha256', 'belbur-aqua receipt-verify TEST key: never for real receipts', true);
    $publicKey = rtrim(strtr(base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed))), '+/', '-_'), '=');
    $verifyUrl = 'https://belbur-aqua.example/verify';
    $receipts = [];
    // An M-Pesa payment like the dev data's; a round cash one; the smallest amount, a leap day and the widest
    // characters a number may have; the largest amount the format allows and the shortest customer number.
    foreach ([
        ['R-01838', '3728.75', '2026-10-10', '13672', 'MPESA'],
        ['R-00001', '1500.00', '2026-12-03', '10234', 'CASH'],
        ['R-123456', '0.50', '2028-02-29', 'CUST/2026_007.a', 'BANK'],
        ['R-99999', '999999999999.99', '2026-01-31', '1', 'OTHER'],
    ] as [$receipt, $amount, $paidOn, $customer, $method]) {
        $payload = ReceiptSignature::payloadFor($receipt, $amount, $paidOn, $customer, $method, ReceiptSignature::keyId($publicKey));
        assert($payload !== null);
        $signature = ReceiptSignature::sign($payload, $seed);
        $receipts[] = [
            'facts' => ['receipt' => $receipt, 'amount' => $amount, 'paid_on' => $paidOn, 'customer' => $customer, 'method' => $method],
            'payload' => $payload,
            'signature' => $signature,
            'link' => $verifyUrl.'#'.$payload.'~'.$signature,
        ];
    }

    return json_encode([
        'about' => 'Receipt codes signed by belbur-aqua (App\\Support\\ReceiptSignature, libsodium) with a published TEST key; written by tools/receipt-verify/export-fixtures.php.',
        'test_seed_base64' => base64_encode($seed),
        'public_key' => $publicKey,
        'receipts' => $receipts,
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}

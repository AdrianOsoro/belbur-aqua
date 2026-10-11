<?php

use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Encryption\Encrypter;

use function Tests\Browser\browserSessionIds;
use function Tests\Browser\validateBrowserManifest;

// Pure manifest/cryptography checks: deliberately no Laravel bootstrap, database or browser.
require dirname(__DIR__, 2).'/vendor/autoload.php';
require __DIR__.'/cleanup.php';

$prefix = 'BROWSER-ABCDEF123456';
$manifest = [
    'version' => 2,
    'database' => 'belbur_aqua_test',
    'prefix' => $prefix,
    'admin' => ['id' => 11, 'email' => strtolower($prefix).'@example.invalid', 'name' => $prefix.' Admin', 'password' => str_repeat('a', 48)],
    'owned' => [
        'customers' => [['id' => 21, 'customer_number' => $prefix.'-OWE', 'name' => $prefix.' Alpha Owing']],
        'connections' => [['id' => 31, 'customer_id' => 21, 'connection_number' => $prefix.'-COWE', 'zone' => $prefix]],
        'service_fees' => [['id' => 41, 'connection_id' => 31, 'created_by' => 11, 'notes' => $prefix.' browser fixture']],
        'account_adjustments' => [['id' => 51, 'customer_id' => 21, 'connection_id' => 31, 'created_by' => 11, 'reference' => $prefix.'-owing', 'reason' => $prefix.' browser fixture', 'type' => 'OPENING_BALANCE', 'amount' => '12500.00']],
    ],
    'paymentReference' => $prefix.'-PAYMENT',
    'sessionCookies' => [],
];
validateBrowserManifest($manifest);

$invalid = [];
$candidate = $manifest;
$candidate['version'] = 1;
$invalid[] = $candidate;
$candidate = $manifest;
$candidate['database'] = 'belbur_aqua';
$invalid[] = $candidate;
$candidate = $manifest;
$candidate['admin']['id'] = 0;
$invalid[] = $candidate;
$candidate = $manifest;
$candidate['owned']['customers'][] = $candidate['owned']['customers'][0];
$invalid[] = $candidate;
$candidate = $manifest;
$candidate['owned']['customers'][0]['customer_number'] = 'BROWSER-000000000000-OWE';
$invalid[] = $candidate;
$candidate = $manifest;
$candidate['owned']['connections'][0]['customer_id'] = 999;
$invalid[] = $candidate;
$candidate = $manifest;
$candidate['owned']['service_fees'][0]['created_by'] = 999;
$invalid[] = $candidate;
$candidate = $manifest;
$candidate['owned']['account_adjustments'][0]['connection_id'] = 999;
$invalid[] = $candidate;
$candidate = $manifest;
$candidate['paymentReference'] = 'BROWSER-000000000000-PAYMENT';
$invalid[] = $candidate;
$candidate = $manifest;
$candidate['sessionCookies'] = [null];
$invalid[] = $candidate;

foreach ($invalid as $candidate) {
    try {
        validateBrowserManifest($candidate);
    } catch (RuntimeException) {
        continue;
    }
    throw new RuntimeException('An invalid cleanup ownership manifest was accepted.');
}

$encrypter = new Encrypter(str_repeat("\0", 32), 'AES-256-CBC');
$name = 'belbur_aqua_browser_test_session';
$id = str_repeat('s', 40);
$cookie = rawurlencode($encrypter->encrypt(CookieValuePrefix::create($name, $encrypter->getKey()).$id, false));
if (browserSessionIds($encrypter, [$cookie, $cookie]) !== [$id]) {
    throw new RuntimeException('Browser session cookie decoding or deduplication failed.');
}
$wrongCookie = $encrypter->encrypt(CookieValuePrefix::create('another_session', $encrypter->getKey()).$id, false);
try {
    browserSessionIds($encrypter, [$wrongCookie]);
    throw new LogicException('A cookie for a different session name was accepted.');
} catch (RuntimeException) {
    // Expected: encryption alone does not establish ownership of the named browser session.
}

echo 'Cleanup manifest and encrypted-session safety checks passed (no Laravel bootstrap or DB access).'.PHP_EOL;

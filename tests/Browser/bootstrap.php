<?php

namespace Tests\Browser;

use RuntimeException;

function testEnvironmentValue(string $name): ?string
{
    $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

    return $value === false || $value === null ? null : (string) $value;
}

function assertSafeTestEnvironment(): void
{
    foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'belbur_aqua_test'] as $name => $expected) {
        if (testEnvironmentValue($name) !== $expected) {
            throw new RuntimeException("Refusing to run tests: {$name} must be {$expected}.");
        }
    }

    if (testEnvironmentValue('DB_URL') !== '') {
        throw new RuntimeException('Refusing to run tests: explicitly set DB_URL to an empty string.');
    }

    foreach (['DB_HOST', 'DB_PORT', 'DB_USERNAME'] as $name) {
        if (trim(testEnvironmentValue($name) ?? '') === '') {
            throw new RuntimeException("Refusing to run tests: {$name} must be explicitly configured.");
        }
    }

    if (! ctype_digit(testEnvironmentValue('DB_PORT')) || (int) testEnvironmentValue('DB_PORT') < 1 || (int) testEnvironmentValue('DB_PORT') > 65535) {
        throw new RuntimeException('Refusing to run tests: DB_PORT must be a valid TCP port.');
    }

    // Cached Laravel configuration can bypass both PHPUnit's defaults and exported credentials.
    $root = dirname(__DIR__, 2);
    $cache = testEnvironmentValue('APP_CONFIG_CACHE') ?: $root.'/bootstrap/cache/config.php';
    if (is_file($cache) || is_file($root.'/bootstrap/cache/config.php')) {
        throw new RuntimeException('Refusing to run tests with cached Laravel configuration. Clear it in a safe development checkout first.');
    }
}

assertSafeTestEnvironment();

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

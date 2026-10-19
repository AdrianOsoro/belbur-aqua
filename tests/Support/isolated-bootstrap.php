<?php

namespace Tests\Support;

use RuntimeException;

// Loaded only by the runner's private php.ini, including in independent PHP workers.
$isolatedRoot = dirname(__DIR__, 2);
$isolatedWorker = dirname($isolatedRoot).'/php-worker';

if (PHP_SAPI !== 'cli'
    || getenv('BELBUR_ISOLATED_ROOT') !== $isolatedRoot
    || getenv('APP_BASE_PATH') !== $isolatedRoot
    || getenv('BELBUR_ISOLATED_PHP') !== $isolatedWorker
    || ! is_executable($isolatedWorker)
    || getenv('APP_ENV') !== 'testing'
    || getenv('DB_CONNECTION') !== 'pgsql'
    || getenv('DB_DATABASE') !== 'belbur_aqua_test'
    || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('DB_USERNAME') !== 'postgres'
    || getenv('DB_PASSWORD') !== ''
    || getenv('DB_URL') !== '') {
    throw new RuntimeException('Refusing an unsafe isolated PHP bootstrap. Use test:isolated.');
}

$isolatedEnv = $isolatedRoot.'/.env';

if (is_link($isolatedEnv)
    || ! is_file($isolatedEnv)
    || filesize($isolatedEnv) !== 0
    || (fileperms($isolatedEnv) & 0777) !== 0600) {
    throw new RuntimeException('Isolated checkout requires its own empty, private, non-symlink .env file.');
}

foreach (['.env.testing', 'site.env', 'bootstrap/cache/config.php'] as $isolatedForbiddenFile) {
    if (file_exists($isolatedRoot.'/'.$isolatedForbiddenFile) || is_link($isolatedRoot.'/'.$isolatedForbiddenFile)) {
        throw new RuntimeException('Isolated checkout unexpectedly contains environment/configuration state.');
    }
}

// proc_open in the existing Tests\Unit concurrency tests deliberately strips its
// environment. A namespace-local constant routes those workers through the same
// clean PHP ini/environment, rather than reloading a system/Herd prepend hook.
// The real global PHP_BINARY is unchanged; no test/application source is rewritten.
define('Tests\\Unit\\PHP_BINARY', $isolatedWorker);

unset($isolatedRoot, $isolatedWorker, $isolatedEnv, $isolatedForbiddenFile);

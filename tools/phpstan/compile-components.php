<?php

/**
 * Compiles every single-file Livewire component (resources/views/**\/⚡*.blade.php) into plain PHP classes in a
 * folder of its own, so PHPStan can check the PHP inside them (phpstan-components.neon). Also writes map.json,
 * which names the source file of each compiled class, for reading the errors.
 *
 *   php tools/phpstan/compile-components.php
 */

use Illuminate\Contracts\Console\Kernel;
use Livewire\Compiler\CacheManager;
use Livewire\Compiler\Compiler;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$output = $root.'/storage/framework/testing/phpstan-components';
if (is_dir($output)) {
    $app['files']->deleteDirectory($output);
}
$cache = new CacheManager($output);
$compiler = new Compiler($cache);

$map = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/resources/views', FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if (! str_starts_with($file->getFilename(), '⚡') || ! str_ends_with($file->getFilename(), '.blade.php')) {
        continue;
    }
    $compiler->compilePath($file->getPathname());
    $map[basename($cache->getClassPath($file->getPathname()))] = substr($file->getPathname(), strlen($root) + 1);
}
ksort($map);
file_put_contents($output.'/map.json', json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
echo count($map)." components compiled into storage/framework/testing/phpstan-components/classes\n";

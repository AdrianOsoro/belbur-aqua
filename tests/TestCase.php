<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Features;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUpTraits()
    {
        if (getenv('BELBUR_ISOLATED_ROOT') === base_path()) {
            // The isolated runner already migrated a new owned cluster. RefreshDatabase
            // must use transactions, not silently wipe that prepared schema a second time.
            $identity = DB::selectOne("SELECT current_database() AS name, current_setting('data_directory') AS directory");
            $directory = realpath(dirname(base_path()).'/pgdata');
            if ($directory === false || ! app()->environment('testing') || $identity->name !== 'belbur_aqua_test'
                || realpath($identity->directory) !== $directory) {
                throw new RuntimeException('No-reset tests require the verified owned PostgreSQL cluster.');
            }
            DB::connection()->beforeExecuting(static function (string $query): void {
                if (preg_match('/\b(?:TRUNCATE|DROP\s+(?:TABLE|SCHEMA|DATABASE))\b/i', $query) === 1) {
                    throw new RuntimeException('Database resets are forbidden in the isolated regression run.');
                }
            });
            RefreshDatabaseState::$migrated = true;
        }

        return parent::setUpTraits();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}

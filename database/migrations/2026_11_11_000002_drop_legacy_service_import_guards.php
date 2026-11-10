<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Removes the staged service-import guards that 2026_10_24 attached to live operational tables.
 *
 * They only constrained customers on migration hold, which no longer exist, yet ran on every
 * connection, meter installation and status-event insert. The retired import's evidence tables
 * and their own immutability triggers are left untouched.
 */
return new class extends Migration
{
    private const GUARDS = [
        'connections' => ['customer_service_import_connections_guard', 'enforce_customer_service_import_connection'],
        'meter_installations' => ['customer_service_import_installations_guard', 'enforce_customer_service_import_installation'],
        'connection_status_events' => ['customer_service_import_status_events_guard', 'enforce_customer_service_import_status_event'],
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::GUARDS as $table => [$trigger, $function]) {
            DB::statement("DROP TRIGGER IF EXISTS {$trigger} ON {$table}");
            DB::statement("DROP FUNCTION IF EXISTS {$function}()");
        }
    }

    public function down(): void
    {
        // Not restored: the staged service import that required these guards has been removed.
    }
};

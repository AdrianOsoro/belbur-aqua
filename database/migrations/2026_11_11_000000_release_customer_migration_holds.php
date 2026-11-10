<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Retires the one-way migration hold.
 *
 * Earlier staged imports created customers with migration_hold=true and a trigger that made the
 * hold impossible to clear, leaving those customers permanently unable to receive a connection,
 * meter, reading, bill or payment. Imports now go through the same domain services as manual
 * customer creation, so imported customers are ordinary customers and no hold is needed.
 *
 * The migration_hold column and its domain guard are kept (no destructive schema change);
 * no code path sets the hold any more.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS customer_migration_hold_no_release ON customers');
            DB::statement('DROP FUNCTION IF EXISTS prevent_customer_migration_hold_release()');
        }

        DB::table('customers')
            ->where('migration_hold', true)
            ->update(['migration_hold' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Restores the guard only; released customers are deliberately not re-held.
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION prevent_customer_migration_hold_release() RETURNS trigger AS $$
                BEGIN
                    IF OLD.migration_hold AND NOT NEW.migration_hold THEN
                        RAISE EXCEPTION 'Migration hold release is unavailable in Stage A.1.' USING ERRCODE = '55000';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;
                DROP TRIGGER IF EXISTS customer_migration_hold_no_release ON customers;
                CREATE TRIGGER customer_migration_hold_no_release BEFORE UPDATE OF migration_hold ON customers
                    FOR EACH ROW EXECUTE FUNCTION prevent_customer_migration_hold_release();
                SQL);
        }
    }
};

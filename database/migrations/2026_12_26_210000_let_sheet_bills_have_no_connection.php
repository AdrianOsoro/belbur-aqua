<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A customer the Google Sheet billed may have no connection in the app (no meter number): the bill is still theirs. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE sheet_bills ALTER COLUMN connection_id DROP NOT NULL');
        DB::statement('CREATE UNIQUE INDEX sheet_bills_no_connection_unique ON sheet_bills (customer_id, billing_period) WHERE connection_id IS NULL');
    }

    public function down(): void
    {
        DB::table('sheet_bills')->whereNull('connection_id')->delete();
        DB::statement('DROP INDEX sheet_bills_no_connection_unique');
        DB::statement('ALTER TABLE sheet_bills ALTER COLUMN connection_id SET NOT NULL');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A connection can now be closed for good (moving out, change of owner).
        DB::statement('ALTER TABLE connection_status_events DROP CONSTRAINT connection_status_events_type_check');
        DB::statement("ALTER TABLE connection_status_events ADD CONSTRAINT connection_status_events_type_check CHECK (event_type IN ('DISCONNECTION', 'RECONNECTION', 'CLOSURE'))");
        DB::statement('ALTER TABLE connection_status_events DROP CONSTRAINT connection_status_events_fee_event_check');
        DB::statement("ALTER TABLE connection_status_events ADD CONSTRAINT connection_status_events_fee_event_check CHECK (event_type = 'RECONNECTION' OR reconnection_fee IS NULL)");

        // What kind of adjustment it is, beyond debit/credit: a refund of credit paid out to the customer
        // (a debit) or debt written off as uncollectable (a credit). Balances treat them like any other
        // debit or credit adjustment.
        Schema::table('account_adjustments', function (Blueprint $table) {
            $table->string('category', 20)->nullable();
        });
        DB::statement("ALTER TABLE account_adjustments ADD CONSTRAINT account_adjustments_category_check CHECK (
            category IS NULL
            OR (category = 'REFUND' AND type = 'DEBIT_ADJUSTMENT')
            OR (category = 'WRITE_OFF' AND type = 'CREDIT_ADJUSTMENT'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE account_adjustments DROP CONSTRAINT IF EXISTS account_adjustments_category_check');
        Schema::table('account_adjustments', fn (Blueprint $table) => $table->dropColumn('category'));
        DB::statement('ALTER TABLE connection_status_events DROP CONSTRAINT connection_status_events_fee_event_check');
        DB::statement("ALTER TABLE connection_status_events ADD CONSTRAINT connection_status_events_fee_event_check CHECK ((event_type = 'DISCONNECTION' AND reconnection_fee IS NULL) OR (event_type = 'RECONNECTION'))");
        DB::statement('ALTER TABLE connection_status_events DROP CONSTRAINT connection_status_events_type_check');
        DB::statement("ALTER TABLE connection_status_events ADD CONSTRAINT connection_status_events_type_check CHECK (event_type IN ('DISCONNECTION', 'RECONNECTION'))");
    }
};

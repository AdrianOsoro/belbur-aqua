<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A payment entered by mistake (duplicate, bounced, wrong customer) is reversed, never deleted:
        // the row stays for the audit trail, its allocations are released to zero, and it no longer
        // counts towards balances or collections. A transfer is a reversal plus a new payment on the
        // right customer, linked both ways.
        Schema::table('payments', function (Blueprint $table) {
            $table->timestampTz('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('reversal_reason')->nullable();
            $table->foreignId('transferred_to_payment_id')->nullable()->unique()->constrained('payments')->restrictOnDelete();
            $table->foreignId('transferred_from_payment_id')->nullable()->unique()->constrained('payments')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_reversal_complete CHECK ((reversed_at IS NULL) = (reversed_by IS NULL) AND (reversed_at IS NULL) = (reversal_reason IS NULL))');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_transfer_is_reversal CHECK (transferred_to_payment_id IS NULL OR reversed_at IS NOT NULL)');
        DB::statement('CREATE INDEX payments_reversed_idx ON payments (customer_id, reversed_at) WHERE reversed_at IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS payments_reversed_idx');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_transfer_is_reversal');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_reversal_complete');
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('transferred_from_payment_id');
            $table->dropConstrainedForeignId('transferred_to_payment_id');
            $table->dropConstrainedForeignId('reversed_by');
            $table->dropColumn(['reversed_at', 'reversal_reason']);
        });
    }
};

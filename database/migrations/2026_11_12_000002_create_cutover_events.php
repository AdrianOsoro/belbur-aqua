<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only go-live record: who verified each opening reading and confirmed each opening balance.
        Schema::create('cutover_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('meter_installation_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('type', 30);
            $table->decimal('previous_value', 14, 4)->nullable();
            $table->decimal('confirmed_value', 14, 4);
            $table->foreignId('account_adjustment_id')->nullable()->constrained()->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['customer_id', 'type']);
        });
        DB::statement("ALTER TABLE cutover_events ADD CONSTRAINT cutover_events_type_check CHECK (type IN ('OPENING_READING', 'OPENING_BALANCE'))");
        // One confirmed opening balance per customer, one verified opening reading per installation.
        DB::statement("CREATE UNIQUE INDEX cutover_events_one_balance ON cutover_events (customer_id) WHERE type = 'OPENING_BALANCE'");
        DB::statement("CREATE UNIQUE INDEX cutover_events_one_reading ON cutover_events (meter_installation_id) WHERE type = 'OPENING_READING'");
    }

    public function down(): void
    {
        Schema::dropIfExists('cutover_events');
    }
};

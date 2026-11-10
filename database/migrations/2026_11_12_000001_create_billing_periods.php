<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per billing month (first day of the month). A month without a row is open.
        Schema::create('billing_periods', function (Blueprint $table) {
            $table->id();
            $table->date('period')->unique();
            $table->string('status', 10)->default('OPEN');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->json('summary')->nullable();
            $table->timestamps();
        });
        DB::statement("ALTER TABLE billing_periods ADD CONSTRAINT billing_periods_status_check CHECK (status IN ('OPEN', 'CLOSED'))");
        DB::statement('ALTER TABLE billing_periods ADD CONSTRAINT billing_periods_first_of_month_check CHECK (EXTRACT(DAY FROM period) = 1)');

        // Append-only history of every close and reopen.
        Schema::create('billing_period_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('billing_period_id')->constrained()->restrictOnDelete();
            $table->string('action', 10);
            $table->text('reason')->nullable();
            $table->json('summary')->nullable();
            $table->foreignId('acted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
        DB::statement("ALTER TABLE billing_period_events ADD CONSTRAINT billing_period_events_action_check CHECK (action IN ('CLOSE', 'REOPEN'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_period_events');
        Schema::dropIfExists('billing_periods');
    }
};

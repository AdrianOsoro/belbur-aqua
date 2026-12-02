<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A meter reading taken on a phone with no signal and sent later (OfflineReadingService). The phone names
        // each one (uuid), so sending it again never saves it twice. Saved readings point at the meter reading
        // made; the rest wait for the office (HELD) with the reason, until saved or discarded there.
        Schema::create('offline_readings', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('connection_id')->constrained()->restrictOnDelete();
            $table->foreignId('meter_installation_id')->constrained()->restrictOnDelete();
            $table->decimal('reading_value', 12, 4);
            // When the agent took it, by the phone's clock; and when it reached the server.
            $table->timestampTz('read_at');
            $table->timestampTz('received_at');
            $table->text('notes')->nullable();
            $table->string('photo_path')->nullable();
            // The agent ticked "I have checked the reading" for a reading far above usual use.
            $table->boolean('confirmed_high_use')->default(false);
            $table->string('status', 12);
            $table->text('held_reason')->nullable();
            $table->foreignId('meter_reading_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'read_at']);
        });
        DB::statement("ALTER TABLE offline_readings ADD CONSTRAINT offline_readings_status_check CHECK (status IN ('SAVED', 'HELD', 'DISCARDED'))");
        DB::statement("ALTER TABLE offline_readings ADD CONSTRAINT offline_readings_saved_has_reading CHECK ((status = 'SAVED') = (meter_reading_id IS NOT NULL))");
        DB::statement("ALTER TABLE offline_readings ADD CONSTRAINT offline_readings_held_has_reason CHECK (status <> 'HELD' OR held_reason IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_readings');
    }
};

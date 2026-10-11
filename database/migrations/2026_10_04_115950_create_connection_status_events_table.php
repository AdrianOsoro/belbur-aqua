<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connection_status_events', function (Blueprint $table) {
            $table->id();

            $table->foreignId('connection_id')
                ->constrained()
                ->restrictOnDelete();

            $table->string('event_type', 20);

            $table->date('effective_date');

            $table->string('reason')
                ->nullable();

            $table->decimal('reconnection_fee', 12, 2)
                ->nullable();

            $table->text('notes')
                ->nullable();

            $table->foreignId('created_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestampsTz();

            $table->index([
                'connection_id',
                'effective_date',
            ]);
        });

        DB::statement("
            ALTER TABLE connection_status_events
            ADD CONSTRAINT connection_status_events_type_check
            CHECK (
                event_type IN (
                    'DISCONNECTION',
                    'RECONNECTION'
                )
            )
        ");

        DB::statement('
            ALTER TABLE connection_status_events
            ADD CONSTRAINT connection_status_events_reconnection_fee_check
            CHECK (
                reconnection_fee IS NULL
                OR reconnection_fee >= 0
            )
        ');

        DB::statement("
            ALTER TABLE connection_status_events
            ADD CONSTRAINT connection_status_events_fee_event_check
            CHECK (
                (event_type = 'DISCONNECTION'
                    AND reconnection_fee IS NULL)
                OR
                (event_type = 'RECONNECTION')
            )
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'connection_status_events'
        );
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'meter_reading_corrections',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('meter_reading_id')
                    ->constrained('meter_readings')
                    ->restrictOnDelete();

                $table->decimal(
                    'previous_value',
                    12,
                    4
                );

                $table->decimal(
                    'corrected_value',
                    12,
                    4
                );

                $table->text('reason');

                $table->foreignId('corrected_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestampsTz();

                $table->index([
                    'meter_reading_id',
                    'created_at',
                ]);
            }
        );

        DB::statement(
            '
            ALTER TABLE meter_reading_corrections
            ADD CONSTRAINT meter_reading_corrections_previous_value_check
            CHECK (previous_value >= 0)
            '
        );

        DB::statement(
            '
            ALTER TABLE meter_reading_corrections
            ADD CONSTRAINT meter_reading_corrections_corrected_value_check
            CHECK (corrected_value >= 0)
            '
        );

        DB::statement(
            '
            ALTER TABLE meter_reading_corrections
            ADD CONSTRAINT meter_reading_corrections_values_different_check
            CHECK (previous_value <> corrected_value)
            '
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'meter_reading_corrections'
        );
    }
};

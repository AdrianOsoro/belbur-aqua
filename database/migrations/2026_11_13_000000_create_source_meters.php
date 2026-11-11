<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The scheme's own meters, read once a month to work out the water balance:
 * how much was pumped, used on site, sent to the community and lost on the way.
 * (Formerly the workbook's Source_Meters, Source_Readings and Water_Balance sheets.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_meters', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name');
            $table->string('description');
            // Reading on the day the meter was first used; the first month's volume is measured from it.
            $table->decimal('opening_reading', 12, 4)->default(0);
            $table->date('installed_on')->nullable();
            $table->unsignedSmallInteger('sort_order');
            $table->timestamps();
        });
        DB::statement("ALTER TABLE source_meters ADD CONSTRAINT source_meters_code_check CHECK (code IN ('EXTRACTION', 'DOMESTIC', 'BULK_SUPPLY'))");
        DB::statement('ALTER TABLE source_meters ADD CONSTRAINT source_meters_opening_reading_check CHECK (opening_reading >= 0)');

        $now = now();
        DB::table('source_meters')->insert([
            ['code' => 'EXTRACTION', 'name' => 'Borehole', 'description' => 'Water pumped from the borehole into storage.', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'DOMESTIC', 'name' => 'Domestic homestead', 'description' => 'Taps off storage used on site, before the bulk supply meter.', 'sort_order' => 2, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'BULK_SUPPLY', 'name' => 'Bulk supply', 'description' => 'Water leaving the tanks towards the community network.', 'sort_order' => 3, 'created_at' => $now, 'updated_at' => $now],
        ]);

        Schema::create('source_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_meter_id')->constrained()->restrictOnDelete();
            $table->date('period');
            $table->decimal('reading_value', 12, 4);
            $table->date('read_on');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->text('notes')->nullable();
            // One level of correction history, kept on the row.
            $table->decimal('original_value', 12, 4)->nullable();
            $table->foreignId('corrected_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('corrected_at')->nullable();
            $table->text('correction_reason')->nullable();
            $table->timestamps();

            $table->unique(['source_meter_id', 'period']);
            $table->index('period');
        });
        DB::statement('ALTER TABLE source_readings ADD CONSTRAINT source_readings_period_check CHECK (EXTRACT(DAY FROM period) = 1)');
        DB::statement('ALTER TABLE source_readings ADD CONSTRAINT source_readings_value_check CHECK (reading_value >= 0)');
        DB::statement('ALTER TABLE source_readings ADD CONSTRAINT source_readings_correction_check CHECK ((corrected_at IS NULL) = (corrected_by IS NULL) AND (corrected_at IS NULL) = (original_value IS NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('source_readings');
        Schema::dropIfExists('source_meters');
    }
};

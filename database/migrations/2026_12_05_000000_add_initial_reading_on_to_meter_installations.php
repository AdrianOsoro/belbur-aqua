<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The date an imported meter's opening reading was read (the import file's OpeningReadingDate), so its first bill
 * is for the round after that reading's: a reading dated 2 November is October's, already billed in the sheet.
 * Null for meters fitted in the app (their starting reading is from the day they were added) and older imports.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meter_installations', function (Blueprint $table) {
            $table->date('initial_reading_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('meter_installations', function (Blueprint $table) {
            $table->dropColumn('initial_reading_on');
        });
    }
};

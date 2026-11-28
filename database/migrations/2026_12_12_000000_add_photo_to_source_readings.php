<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An optional photo of a source meter's dial, kept with its monthly reading (reading-photos disk). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('source_readings', function (Blueprint $table) {
            $table->string('photo_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('source_readings', function (Blueprint $table) {
            $table->dropColumn('photo_path');
        });
    }
};

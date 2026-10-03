<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('meters', function (Blueprint $table) {
            $table->id();
            $table->string('meter_number', 50)->unique();
            $table->string('status', 20)->default('AVAILABLE');
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        
        DB::statement("
            ALTER TABLE meters
            ADD CONSTRAINT meters_status_check
            CHECK (status IN ('AVAILABLE', 'INSTALLED', 'RETIRED', 'FAULTY', 'LOST'))
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('meters');
    }
};

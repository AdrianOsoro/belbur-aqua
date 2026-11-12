<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The running of the scheme: pump hours, electricity and chemicals used and paid for, repairs, tank
        // levels and water quality tests. One row per measurement.
        Schema::create('plant_log_entries', function (Blueprint $table) {
            $table->id();
            $table->date('logged_on');
            $table->string('measure', 30);
            $table->decimal('value', 14, 4);
            $table->foreignId('source_meter_id')->nullable()->constrained()->nullOnDelete();
            $table->string('notes', 500)->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['measure', 'logged_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plant_log_entries');
    }
};

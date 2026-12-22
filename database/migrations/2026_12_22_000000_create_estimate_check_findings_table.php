<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What estimate-checker (belbur-aqua-rust) found when it worked every estimated reading out again on its own
        // (billing:check-estimates, nightly). Replaced as a whole on each run; the data health page shows them
        // (Integrity\EstimateCheckerFindings).
        Schema::create('estimate_check_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meter_reading_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('bill_id')->constrained()->cascadeOnDelete();
            // different: the rules give another value; refused: the rules would not have estimated it.
            $table->string('kind', 20);
            $table->decimal('app_value', 12, 4);
            $table->decimal('checker_value', 12, 4)->nullable();
            $table->string('detail', 2000);
            $table->timestampTz('found_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('estimate_check_findings');
    }
};

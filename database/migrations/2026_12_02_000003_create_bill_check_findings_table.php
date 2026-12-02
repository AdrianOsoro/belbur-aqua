<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What bill-checker (belbur-aqua-rust) found when it worked every bill out again on its own (billing:check,
        // nightly). Replaced as a whole on each run; the data health page shows them (Integrity\BillCheckerFindings).
        Schema::create('bill_check_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained()->cascadeOnDelete();
            $table->string('check', 30);
            $table->string('expected', 100)->nullable();
            $table->string('actual', 100)->nullable();
            $table->timestampTz('found_at');

            $table->unique(['bill_id', 'check']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_check_findings');
    }
};

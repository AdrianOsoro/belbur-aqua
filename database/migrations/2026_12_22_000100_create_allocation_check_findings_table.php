<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What allocation-checker (belbur-aqua-rust) found when it replayed every customer's payments and how they
        // were spread over the charges (billing:check-allocations, nightly). Replaced as a whole on each run; the
        // data health page shows them (Integrity\AllocationCheckerFindings).
        Schema::create('allocation_check_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 30);
            $table->foreignId('payment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('payment_allocation_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('charge_type', 30)->nullable();
            $table->unsignedBigInteger('charge_id')->nullable();
            $table->timestampTz('happened_at')->nullable();
            $table->string('detail', 2000);
            $table->timestampTz('found_at');
            $table->index('customer_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('allocation_check_findings');
    }
};

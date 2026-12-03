<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The last review of each billing month's bills by bill-review (belbur-aqua-rust, billing:review-bills):
        // when it ran and how many bills it looked at, so "nothing worth checking" is told apart from "not checked".
        Schema::create('bill_reviews', function (Blueprint $table) {
            $table->date('billing_period')->primary();
            $table->integer('bills_reviewed');
            $table->integer('flagged');
            $table->timestampTz('reviewed_at');
        });

        // The bills worth checking first, riskiest first (rank 1), with the reasons. Replaced for the month as a
        // whole on each review. The bill's water and total as reviewed: a bill corrected since no longer matches,
        // and its finding is not shown (it spoke of figures the bill no longer has).
        Schema::create('bill_review_findings', function (Blueprint $table) {
            $table->id();
            $table->date('billing_period');
            $table->foreignId('bill_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('connection_id')->constrained()->cascadeOnDelete();
            $table->integer('rank');
            $table->decimal('at_stake', 12, 2);
            $table->decimal('consumption', 12, 4);
            $table->decimal('total_charges', 12, 2);
            $table->jsonb('reasons');
            $table->index(['billing_period', 'rank']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_review_findings');
        Schema::dropIfExists('bill_reviews');
    }
};

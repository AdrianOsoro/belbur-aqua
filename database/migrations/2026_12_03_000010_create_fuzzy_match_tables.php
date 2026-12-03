<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What fuzzy-match (belbur-aqua-rust) found, replaced as a whole on each run (mpesa:find-likely-matches).
        // The customers an unmatched M-Pesa payment most likely belongs to, at most three, with the reasons: shown
        // on the M-Pesa page as suggestions only (staff assign; nothing is assigned from here).
        Schema::create('payment_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mpesa_transaction_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('rank');
            $table->string('confidence', 12);
            // For ordering only; staff see the confidence word and the reasons.
            $table->decimal('score', 3, 2);
            $table->jsonb('reasons');
            $table->timestampTz('found_at');

            $table->unique(['mpesa_transaction_id', 'customer_id']);
            $table->unique(['mpesa_transaction_id', 'rank']);
            $table->index('customer_id');
        });
        // Payments for which more than three customers fit about as well (20 John Kamaus who each pay KES 1,000): none
        // is suggested, and the page says how many fit so staff search instead.
        Schema::create('payment_many_fits', function (Blueprint $table) {
            $table->foreignId('mpesa_transaction_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('customers');
            $table->timestampTz('found_at');
        });
        // Pairs of customer records that are probably one person, for the data health page
        // (App\Health\Checks\Issues\LikelyDuplicateCustomers). Each pair once, lower id first.
        Schema::create('likely_duplicate_customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('other_customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('confidence', 12);
            $table->jsonb('reasons');
            $table->timestampTz('found_at');

            $table->unique(['customer_id', 'other_customer_id']);
            $table->index('other_customer_id');
        });
        DB::statement("ALTER TABLE payment_suggestions ADD CONSTRAINT payment_suggestions_confidence_check CHECK (confidence IN ('very likely', 'likely', 'possible'))");
        DB::statement('ALTER TABLE payment_suggestions ADD CONSTRAINT payment_suggestions_score_check CHECK (score >= 0 AND score <= 1)');
        DB::statement('ALTER TABLE payment_many_fits ADD CONSTRAINT payment_many_fits_customers_check CHECK (customers > 3)');
        DB::statement("ALTER TABLE likely_duplicate_customers ADD CONSTRAINT likely_duplicate_customers_confidence_check CHECK (confidence IN ('very likely', 'likely', 'possible'))");
        DB::statement('ALTER TABLE likely_duplicate_customers ADD CONSTRAINT likely_duplicate_customers_order_check CHECK (customer_id < other_customer_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('likely_duplicate_customers');
        Schema::dropIfExists('payment_many_fits');
        Schema::dropIfExists('payment_suggestions');
    }
};

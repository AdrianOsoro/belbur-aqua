<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The billing engine, part 3 (owner's choices, 3 Dec 2026): an early payment discount. A tariff may give a
        // percentage of the water charge back when a bill is paid in full within so many days of being issued.
        // Fixed when the tariff is created, like its other rules.
        Schema::table('tariff_schedules', function ($table) {
            $table->decimal('early_discount_percent', 7, 4)->nullable();
            $table->unsignedSmallInteger('early_discount_days')->nullable();
        });
        DB::statement('ALTER TABLE tariff_schedules ADD CONSTRAINT tariff_schedules_early_discount_check CHECK (
            (early_discount_percent IS NULL AND early_discount_days IS NULL)
            OR (early_discount_percent > 0 AND early_discount_percent <= 100 AND early_discount_days IS NOT NULL AND early_discount_days <= 365))');

        // A bill keeps the discount it offers and by when (what it prints): "Pay in full by 10 Dec 2026 and get
        // KES 41.50 off".
        Schema::table('bills', function ($table) {
            $table->decimal('early_discount_amount', 12, 2)->nullable();
            $table->date('early_discount_by')->nullable();
        });
        DB::statement('ALTER TABLE bills ADD CONSTRAINT bills_early_discount_check CHECK (
            (early_discount_amount IS NULL AND early_discount_by IS NULL) OR (early_discount_amount >= 0 AND early_discount_by IS NOT NULL))');

        // The discount itself is a credit on the account (category EARLY_DISCOUNT) for the bill it was earned on and
        // the payment that completed it; taken back by a debit (EARLY_DISCOUNT_BACK) when that payment is reversed.
        Schema::table('account_adjustments', function ($table) {
            $table->foreignId('bill_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('earned_by_payment_id')->nullable()->constrained('payments')->restrictOnDelete();
        });
        // The two new categories, each of one type (a discount is a credit, its taking back a debit).
        DB::statement('ALTER TABLE account_adjustments DROP CONSTRAINT account_adjustments_category_check');
        DB::statement("ALTER TABLE account_adjustments ADD CONSTRAINT account_adjustments_category_check CHECK (
            category IS NULL
            OR (category = 'REFUND' AND type = 'DEBIT_ADJUSTMENT')
            OR (category = 'WRITE_OFF' AND type = 'CREDIT_ADJUSTMENT')
            OR (category = 'EARLY_DISCOUNT' AND type = 'CREDIT_ADJUSTMENT')
            OR (category = 'EARLY_DISCOUNT_BACK' AND type = 'DEBIT_ADJUSTMENT'))");
        DB::statement("ALTER TABLE account_adjustments ADD CONSTRAINT account_adjustments_early_discount_check CHECK (
            (category IN ('EARLY_DISCOUNT', 'EARLY_DISCOUNT_BACK')) = (bill_id IS NOT NULL))");
        DB::statement('CREATE INDEX account_adjustments_bill_id_index ON account_adjustments (bill_id) WHERE bill_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS account_adjustments_bill_id_index');
        DB::statement('ALTER TABLE account_adjustments DROP CONSTRAINT account_adjustments_early_discount_check');
        DB::table('account_adjustments')->whereIn('category', ['EARLY_DISCOUNT', 'EARLY_DISCOUNT_BACK'])->delete();
        DB::statement('ALTER TABLE account_adjustments DROP CONSTRAINT account_adjustments_category_check');
        DB::statement("ALTER TABLE account_adjustments ADD CONSTRAINT account_adjustments_category_check CHECK (
            category IS NULL
            OR (category = 'REFUND' AND type = 'DEBIT_ADJUSTMENT')
            OR (category = 'WRITE_OFF' AND type = 'CREDIT_ADJUSTMENT'))");
        Schema::table('account_adjustments', function ($table) {
            $table->dropConstrainedForeignId('earned_by_payment_id');
            $table->dropConstrainedForeignId('bill_id');
        });
        DB::statement('ALTER TABLE bills DROP CONSTRAINT bills_early_discount_check');
        Schema::table('bills', function ($table) {
            $table->dropColumn(['early_discount_amount', 'early_discount_by']);
        });
        DB::statement('ALTER TABLE tariff_schedules DROP CONSTRAINT tariff_schedules_early_discount_check');
        Schema::table('tariff_schedules', function ($table) {
            $table->dropColumn(['early_discount_percent', 'early_discount_days']);
        });
    }
};

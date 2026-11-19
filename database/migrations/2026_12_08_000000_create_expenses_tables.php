<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money going out (administrators' request, 19 Nov 2026): what was spent, on what, how it was paid and to whom,
 * so the Money flow page can set it against the money coming in. Categories start with the plant log's running
 * costs and administrators add their own. An expense is recorded by one administrator (no second approval) and is
 * cancelled with a reason rather than deleted, so the record of what was spent stays.
 *
 * A cost logged in the plant log (electricity, fuel, chemicals, repairs) is also recorded here, linked to its
 * entry, so it is typed once and counted once; existing plant-log costs are brought across below.
 */
return new class extends Migration
{
    /** The plant log's cost measures and the expense category each one goes to. */
    private const PLANT_CATEGORIES = [
        'POWER_COST' => 'Electricity',
        'FUEL_COST' => 'Generator fuel',
        'CHEMICAL_COST' => 'Chlorine and chemicals',
        'REPAIR_COST' => 'Repairs and parts',
    ];

    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            // The plant log cost measure that records into this category; its costs count as running costs.
            $table->string('plant_measure', 30)->nullable()->unique();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestampsTz();
        });
        DB::statement('CREATE UNIQUE INDEX expense_categories_name_unique ON expense_categories (lower(name))');

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->date('spent_on');
            $table->foreignId('expense_category_id')->constrained();
            $table->decimal('amount', 14, 2);
            // How it was paid; null for a cost brought from the plant log, which does not ask.
            $table->string('paid_by', 10)->nullable();
            $table->string('payee', 120)->nullable();
            $table->string('reference', 60)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('plant_log_entry_id')->nullable()->unique()->constrained();
            $table->foreignId('recorded_by')->constrained('users');
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users');
            $table->string('cancel_reason', 500)->nullable();
            $table->timestampsTz();
            $table->index('spent_on');
            $table->index('expense_category_id');
        });
        DB::statement('ALTER TABLE expenses ADD CONSTRAINT expenses_amount_check CHECK (amount > 0)');
        DB::statement("ALTER TABLE expenses ADD CONSTRAINT expenses_paid_by_check CHECK (paid_by IS NULL OR paid_by IN ('CASH', 'MPESA', 'BANK', 'OTHER'))");
        DB::statement('ALTER TABLE expenses ADD CONSTRAINT expenses_cancel_check CHECK ((cancelled_at IS NULL) = (cancelled_by IS NULL) AND (cancelled_at IS NULL) = (cancel_reason IS NULL))');

        $now = now();
        foreach (self::PLANT_CATEGORIES as $measure => $name) {
            $categoryId = DB::table('expense_categories')->insertGetId(['name' => $name, 'plant_measure' => $measure, 'active' => true, 'created_at' => $now, 'updated_at' => $now]);
            // Plant-log costs already recorded become expenses (a zero cost is not an expense).
            DB::statement(
                'INSERT INTO expenses (spent_on, expense_category_id, amount, notes, plant_log_entry_id, recorded_by, created_at, updated_at)
                 SELECT logged_on, ?, ROUND(value, 2), notes, id, recorded_by, created_at, created_at FROM plant_log_entries WHERE measure = ? AND ROUND(value, 2) > 0',
                [$categoryId, $measure]
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
    }
};

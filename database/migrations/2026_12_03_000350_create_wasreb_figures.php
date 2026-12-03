<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Figures the WASREB report needs that the app does not hold (the service area's population, the number of
        // staff, the water-quality tests planned), entered by an administrator for a financial year: one value per
        // figure and year, with who last recorded it. Every change is in the activity log (WasrebFigure logs it).
        Schema::create('wasreb_figures', function (Blueprint $table) {
            $table->id();
            // The year the financial year starts in: 2026 is 1 July 2026 to 30 June 2027.
            $table->unsignedSmallInteger('financial_year');
            $table->string('figure', 40);
            $table->decimal('value', 14, 2);
            $table->string('note', 500)->nullable();
            $table->foreignId('recorded_by')->constrained('users');
            $table->timestamps();

            $table->unique(['financial_year', 'figure']);
        });
        DB::statement('ALTER TABLE wasreb_figures ADD CONSTRAINT wasreb_figures_value_check CHECK (value >= 0)');
        DB::statement('ALTER TABLE wasreb_figures ADD CONSTRAINT wasreb_figures_year_check CHECK (financial_year BETWEEN 2000 AND 2100)');

        // How an expense category counts in WASREB's O&M cost: null is a running cost (the default, as every
        // category so far is one), STAFF is personnel expenditure (also part of O&M), NOT_OM is spending that is
        // not operations and maintenance (buying assets, loan repayments) and is left out.
        Schema::table('expense_categories', function (Blueprint $table) {
            $table->string('wasreb_class', 10)->nullable();
        });
        DB::statement("ALTER TABLE expense_categories ADD CONSTRAINT expense_categories_wasreb_class_check CHECK (wasreb_class IN ('STAFF', 'NOT_OM'))");
    }

    public function down(): void
    {
        Schema::table('expense_categories', function (Blueprint $table) {
            $table->dropColumn('wasreb_class');
        });
        Schema::dropIfExists('wasreb_figures');
    }
};

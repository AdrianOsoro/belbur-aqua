<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// How many months a bill covers: more than one when a month's reading was missed (owner's decision,
// 13 Nov 2026: the rate band comes from the monthly average, and a standing fee is charged per month).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->unsignedSmallInteger('months_covered')->default(1);
        });
        DB::statement('ALTER TABLE bills ADD CONSTRAINT bills_months_covered_check CHECK (months_covered >= 1)');
    }

    public function down(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->dropColumn('months_covered');
        });
    }
};

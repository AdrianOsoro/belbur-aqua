<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// "M-Pesa reversed this receipt" was kept only in the row's note, which a move, a repeat notification or a
// correction overwrote: the reversed receipt could then be recorded again. Kept as data now.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table) {
            $table->timestamp('mpesa_reversed_at')->nullable();
        });
        DB::table('mpesa_transactions')->where('note', 'like', 'M-Pesa reversed this receipt%')->update(['mpesa_reversed_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table) {
            $table->dropColumn('mpesa_reversed_at');
        });
    }
};

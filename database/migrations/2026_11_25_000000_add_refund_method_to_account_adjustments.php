<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// How a refund was paid out (MPESA, BANK, CASH). A cash refund leaves the cash drawer, so cash-up and the
// "cash not yet banked" figure must take it off; the method used to be kept only inside the reason text.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_adjustments', function (Blueprint $table) {
            $table->string('refund_method', 10)->nullable();
        });
        foreach (['cash' => 'CASH', 'm-pesa' => 'MPESA', 'bank transfer' => 'BANK'] as $words => $method) {
            DB::table('account_adjustments')->where('category', 'REFUND')->whereRaw('LOWER(reason) LIKE ?', ['credit refunded by '.$words.':%'])
                ->update(['refund_method' => $method]);
        }
    }

    public function down(): void
    {
        Schema::table('account_adjustments', function (Blueprint $table) {
            $table->dropColumn('refund_method');
        });
    }
};

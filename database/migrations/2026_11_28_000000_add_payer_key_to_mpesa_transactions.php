<?php

use App\Mpesa\AccountMatcher;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who paid, reduced to what stays the same from one payment to the next (the phone, often masked, and the
 * name): a payer who has only ever paid for one customer is matched to them automatically.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table) {
            $table->string('payer_key', 160)->nullable()->index();
        });
        foreach (DB::table('mpesa_transactions')->whereNotNull('payer')->select('id', 'payer')->orderBy('id')->cursor() as $row) {
            if (($key = AccountMatcher::payerKey($row->payer)) !== null) {
                DB::table('mpesa_transactions')->where('id', $row->id)->update(['payer_key' => $key]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table) {
            $table->dropColumn('payer_key');
        });
    }
};

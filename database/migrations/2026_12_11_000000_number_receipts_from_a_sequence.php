<?php

use App\Support\ReceiptNumber;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Receipts become R-01042 instead of PAY- and a UUID (ReceiptNumber). Payments recorded before are renumbered
 * in the order they were recorded; no receipt had gone to a customer before go-live.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SEQUENCE IF NOT EXISTS '.ReceiptNumber::SEQUENCE.' START WITH 1 MINVALUE 1');
        DB::table('payments')->where('payment_number', 'not like', 'R-%')->orderBy('id')->select('id')->lazyById()
            ->each(fn (object $payment) => DB::table('payments')->where('id', $payment->id)->update(['payment_number' => ReceiptNumber::next()]));
    }

    public function down(): void
    {
        DB::statement('DROP SEQUENCE IF EXISTS '.ReceiptNumber::SEQUENCE);
    }
};

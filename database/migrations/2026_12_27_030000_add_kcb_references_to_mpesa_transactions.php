<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KCB's own reference for a payment (its notifications and its statement carry it), and the M-Pesa code found later
 * on a statement for one KCB reported without it (App\Kcb\SamePayment). Empty on every payment so far.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table) {
            $table->string('bank_reference', 40)->nullable()->index();
            $table->string('statement_code', 20)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table) {
            $table->dropColumn(['bank_reference', 'statement_code']);
        });
    }
};

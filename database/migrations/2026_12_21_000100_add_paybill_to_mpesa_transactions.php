<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which Paybill the money was paid to, now that customers may be offered two (KCB's and Belbur's own). Empty on
     * payments from before this: not guessed, and filled in when a statement or notification next shows the receipt.
     */
    public function up(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table) {
            $table->string('paybill', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table) {
            $table->dropColumn('paybill');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tamper-evident money records (ledger-seal, belbur-aqua-rust; owner's choice 3 Dec 2026): each night's
        // seal of the bills, payments and adjustments that changed, its chained fingerprint (texted to staff
        // phones), and what was found changed outside the app. Kept for good: the chain needs every night.
        Schema::create('ledger_seal_days', function (Blueprint $table) {
            $table->id();
            $table->date('sealed_on')->unique();
            $table->char('root', 64);
            $table->string('fingerprint', 9);
            $table->jsonb('changes');
            $table->jsonb('findings');
            $table->unsignedInteger('records');
            $table->boolean('chain_ok');
            $table->date('broken_on')->nullable();
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_seal_days');
    }
};

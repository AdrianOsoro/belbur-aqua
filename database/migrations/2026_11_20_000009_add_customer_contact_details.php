<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who the customer is beyond a name and one phone: for tracing arrears, agreements and handovers.
        Schema::table('customers', function (Blueprint $table) {
            $table->string('kind', 12)->default('PERSON'); // PERSON | BUSINESS | INSTITUTION
            $table->string('id_number', 30)->nullable();   // national ID, passport or business registration
            $table->string('kra_pin', 20)->nullable();
            $table->string('alt_phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            // The property owner when the customer is a tenant: who to call about arrears or a handover.
            $table->string('landlord_name', 150)->nullable();
            $table->string('landlord_phone', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn(['kind', 'id_number', 'kra_pin', 'alt_phone', 'email', 'landlord_name', 'landlord_phone']));
    }
};
